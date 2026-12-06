<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Alerting\Infrastructure;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class PruneHistoryCommandTest extends TestCase
{
    public function testTheCompiledApplicationRegistersTheCommandAndItsDependencies(): void
    {
        $kernel = new Kernel('test', true);
        try {
            $application = new Application($kernel);
            $command = $application->find('kadupul:alerting:prune');
            $this->assertSame('kadupul:alerting:prune', $command->getName());
            $this->assertFalse($command->getDefinition()->getOption('execute')->getDefault());
            $this->assertSame(2, (new CommandTester($command))->execute([]));
        } finally {
            $kernel->shutdown();
        }
    }

    #[DataProvider('invalidOptions')]
    public function testInvalidInputNeverReachesTheDatabase(array $options): void
    {
        $history = $this->createMock(IncidentHistory::class);
        $history->expects($this->never())->method('prune');
        $audit = $this->createMock(AuditTrail::class);
        $audit->expects($this->never())->method('record');
        $command = $this->command($history, $audit);
        $this->assertSame(2, $command->execute($options));
    }

    public static function invalidOptions(): iterable
    {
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
    }

    public function testPreviewUsesUtcAndReportsTheContinuationWithoutAuditingAWrite(): void
    {
        $history = $this->createMock(IncidentHistory::class);
        $history->expects($this->once())->method('prune')->with(new HistoryRetention(1_577_836_800, 17, 50), false)
            ->willReturn(new HistoryPruneReport(50, 3, 6, 90));
        $audit = $this->createMock(AuditTrail::class);
        $audit->expects($this->never())->method('record');
        $command = $this->command($history, $audit);

        $this->assertSame(0, $command->execute(['--before' => '2020-01-01', '--after-id' => '17', '--limit' => '50']));
        $this->assertStringContainsString('Would delete: 3 incidents, 6 notifications; 50 incidents examined', $command->getDisplay());
        $this->assertStringContainsString('--after-id=90', $command->getDisplay());
    }

    public function testExecutionIsExplicitAndAuditedAsATrustedCliActor(): void
    {
        $history = $this->createMock(IncidentHistory::class);
        $history->expects($this->once())->method('prune')->with(new HistoryRetention(1_577_836_800), true)
            ->willReturn(new HistoryPruneReport(0, 0, 0, 0));
        $audit = $this->createMock(AuditTrail::class);
        $audit->expects($this->once())->method('record')->with($this->callback(static fn(AuditEvent $event): bool => $event->actorId === null
            && $event->action === 'alerting.history.prune' && $event->outcome === AuditEvent::SUCCEEDED && $event->targetId === '1577836800:0:100'));
        $command = $this->command($history, $audit);

        $this->assertSame(0, $command->execute(['--before' => '2020-01-01', '--execute' => true]));
        $this->assertStringContainsString('Deleted: 0 incidents, 0 notifications', $command->getDisplay());
        $this->assertStringContainsString('End of sweep', $command->getDisplay());
    }

    public function testAnUnconfirmedWriteIsAuditedFailedAndDoesNotExposeDriverText(): void
    {
        $history = $this->createMock(IncidentHistory::class);
        $history->method('prune')->willThrowException(new \RuntimeException('sensitive driver text'));
        $audit = $this->createMock(AuditTrail::class);
        $audit->expects($this->once())->method('record')->with($this->callback(static fn(AuditEvent $event): bool => $event->outcome === AuditEvent::FAILED));
        $logger = new RecordingLogger();
        $command = $this->command($history, $audit, $logger);

        $this->assertSame(1, $command->execute(['--before' => '2020-01-01', '--execute' => true]));
        $this->assertStringNotContainsString('Deleted:', $command->getDisplay());
        $this->assertStringNotContainsString('sensitive driver text', $command->getDisplay() . json_encode($logger->records));
        $this->assertSame('error', $logger->records[0]['level']);
    }

    public function testAnAuditFailureDoesNotTurnACommittedDeletionIntoFailure(): void
    {
        $history = $this->createStub(IncidentHistory::class);
        $history->method('prune')->willReturn(new HistoryPruneReport(1, 1, 2, 7));
        $audit = $this->createStub(AuditTrail::class);
        $audit->method('record')->willThrowException(new \RuntimeException('audit unavailable'));
        $logger = new RecordingLogger();
        $command = $this->command($history, $audit, $logger);

        $this->assertSame(0, $command->execute(['--before' => '2020-01-01', '--execute' => true]));
        $this->assertStringContainsString('Deleted: 1 incidents, 2 notifications', $command->getDisplay());
        $this->assertSame('warning', $logger->records[0]['level']);
    }

    private function command(IncidentHistory $history, AuditTrail $audit, ?RecordingLogger $logger = null): CommandTester
    {
        $logger ??= new RecordingLogger();

        return new CommandTester(new PruneHistoryCommand(
            new PruneHistory($history, $audit, $logger),
            new MockClockAdapter(new MockClock('2026-11-13 12:00:00 America/Los_Angeles')),
            $logger,
        ));
    }
}
