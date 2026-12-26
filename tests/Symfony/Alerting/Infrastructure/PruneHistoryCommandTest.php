<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Alerting\Infrastructure\PruneHistoryCommand;

use Kadupul\Alerting\Application\HistoryPruneReport;
use Kadupul\Alerting\Application\Port\IncidentHistory;
use Kadupul\Alerting\Application\PruneHistory;
use Kadupul\Alerting\Domain\HistoryRetention;
use Kadupul\Alerting\Infrastructure\Symfony\PruneHistoryCommand;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Kernel;
use Kadupul\Tests\Alerting\Fakes\MockClockAdapter;
use Kadupul\Tests\Alerting\Fakes\RecordingLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

test('the compiled application registers the command and its dependencies', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $application = new Application($kernel);
        $command = $application->find('kadupul:alerting:prune');
        expect($command->getName())->toBe('kadupul:alerting:prune')
            ->and($command->getDefinition()->getOption('execute')->getDefault())->toBeFalse()
            ->and((new CommandTester($command))->execute([]))->toBe(2);
    } finally {
        $kernel->shutdown();
    }
});

test('invalid input never reaches the database', function (array $options): void {
    $history = $this->createMock(IncidentHistory::class);
    $history->expects($this->never())->method('prune');
    $audit = $this->createMock(AuditTrail::class);
    $audit->expects($this->never())->method('record');
    $command = command($history, $audit);
    expect($command->execute($options))->toBe(2);
})->with('invalid options');

dataset('invalid options', function (): iterable {
    yield 'missing' => [[]];
    foreach (['', '2026-02-30', '2026-1-01', 'tomorrow', '2027-01-01', '1969-12-31', "2020-01-01\0"] as $date) {
        yield 'date ' . bin2hex($date) => [['--before' => $date]];
    }
    foreach (['-1', '1.0', '1e2', ' 1', '01', '4294967296', '99999999999999999999', ['1']] as $id) {
        yield [['--before' => '2020-01-01', '--after-id' => $id]];
    }
    foreach (['0', '501', '-1', '2.5', '1e2', ['1']] as $limit) {
        yield [['--before' => '2020-01-01', '--limit' => $limit]];
    }
});

test('preview uses utc and reports the continuation without auditing a write', function (): void {
    $history = $this->createMock(IncidentHistory::class);
    $history->expects($this->once())->method('prune')->with(new HistoryRetention(1_577_836_800, 17, 50), false)
        ->willReturn(new HistoryPruneReport(50, 3, 6, 90));
    $audit = $this->createMock(AuditTrail::class);
    $audit->expects($this->never())->method('record');
    $command = command($history, $audit);

    expect($command->execute(['--before' => '2020-01-01', '--after-id' => '17', '--limit' => '50']))->toBe(0)
        ->and($command->getDisplay())->toContain('Would delete: 3 incidents, 6 notifications; 50 incidents examined')
        ->and($command->getDisplay())->toContain('--after-id=90');
});

test('execution is explicit and audited as a trusted cli actor', function (): void {
    $history = $this->createMock(IncidentHistory::class);
    $history->expects($this->once())->method('prune')->with(new HistoryRetention(1_577_836_800), true)
        ->willReturn(new HistoryPruneReport(0, 0, 0, 0));
    $audit = $this->createMock(AuditTrail::class);
    $audit->expects($this->once())->method('record')->with($this->callback(static fn(AuditEvent $event): bool => $event->actorId === null
        && $event->action === 'alerting.history.prune' && $event->outcome === AuditEvent::SUCCEEDED && $event->targetId === '1577836800:0:100'));
    $command = command($history, $audit);

    expect($command->execute(['--before' => '2020-01-01', '--execute' => true]))->toBe(0)
        ->and($command->getDisplay())->toContain('Deleted: 0 incidents, 0 notifications')
        ->and($command->getDisplay())->toContain('End of sweep');
});

test('an unconfirmed write is audited failed and does not expose driver text', function (): void {
    $history = $this->createMock(IncidentHistory::class);
    $history->method('prune')->willThrowException(new \RuntimeException('sensitive driver text'));
    $audit = $this->createMock(AuditTrail::class);
    $audit->expects($this->once())->method('record')->with($this->callback(static fn(AuditEvent $event): bool => $event->outcome === AuditEvent::FAILED));
    $logger = new RecordingLogger();
    $command = command($history, $audit, $logger);

    expect($command->execute(['--before' => '2020-01-01', '--execute' => true]))->toBe(1)
        ->and($command->getDisplay())->not->toContain('Deleted:')
        ->and($command->getDisplay() . json_encode($logger->records))->not->toContain('sensitive driver text')
        ->and($logger->records[0]['level'])->toBe('error');
});

test('an audit failure does not turn a committed deletion into failure', function (): void {
    $history = $this->createStub(IncidentHistory::class);
    $history->method('prune')->willReturn(new HistoryPruneReport(1, 1, 2, 7));
    $audit = $this->createStub(AuditTrail::class);
    $audit->method('record')->willThrowException(new \RuntimeException('audit unavailable'));
    $logger = new RecordingLogger();
    $command = command($history, $audit, $logger);

    expect($command->execute(['--before' => '2020-01-01', '--execute' => true]))->toBe(0)
        ->and($command->getDisplay())->toContain('Deleted: 1 incidents, 2 notifications')
        ->and($logger->records[0]['level'])->toBe('warning');
});

function command(IncidentHistory $history, AuditTrail $audit, ?RecordingLogger $logger = null): CommandTester
{
    $logger ??= new RecordingLogger();

    return new CommandTester(new PruneHistoryCommand(
        new PruneHistory($history, $audit, $logger),
        new MockClockAdapter(new MockClock('2026-11-13 12:00:00 America/Los_Angeles')),
        $logger,
    ));
}
