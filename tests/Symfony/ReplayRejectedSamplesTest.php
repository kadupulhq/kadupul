<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Command\ReplayRejectedSamples;
use Kadupul\Graphing\Application\Port\RejectedSampleReplayResult;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryRejectedSampleReplayer;
use PHPUnit\Framework\TestCase;

abstract class ReplayRejectedSamplesFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected \Doctrine\DBAL\Connection $db;

    /** @var list<AuditEvent> */
    protected array $events = [];

    protected function setUp(): void
    {
        $this->db = $this->operatorDatabase(8, 3);
    }

    protected function useCase(InMemoryRejectedSampleReplayer $replayer, bool $remoteCollector = false): ReplayRejectedSamples
    {
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->events[] = $event;
        });
        $topology = $this->createStub(CollectorTopology::class);
        $topology->method('isRemoteCollector')->willReturn($remoteCollector);

        return new ReplayRejectedSamples(new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $topology, $trail), $replayer);
    }

    /** @return iterable<string, array{RejectedSampleReplayResult}> */
    public static function refusals(): iterable
    {
        yield 'an online remote collector' => [new RejectedSampleReplayResult(RejectedSampleReplayResult::REMOTE_COLLECTOR)];
        yield 'a volatile queue' => [new RejectedSampleReplayResult(RejectedSampleReplayResult::UNSAFE_QUEUE, 0, 'The poller_output queue must use InnoDB.')];
        yield 'a failed move' => [new RejectedSampleReplayResult(RejectedSampleReplayResult::FAILED)];
    }

    /** @return iterable<string, array{bool}> */
    public static function modes(): iterable
    {
        yield 'a run' => [false];
        yield 'a dry run' => [true];
    }
}

pest()->extend(ReplayRejectedSamplesFixture::class);

dataset('refusals', ReplayRejectedSamplesFixture::refusals(...));

dataset('modes', ReplayRejectedSamplesFixture::modes(...));

test('it replays one data source and audits it', function (): void {
    $replayer = new InMemoryRejectedSampleReplayer();
    $result = ($this->useCase($replayer))(null, 7, false);

    expect($result->succeeded())->toBeTrue();
    expect([$result->samples, $result->localDataId, $result->dryRun, $result->database])->toBe([5, 7, false, OperatorDatabase::Local]);
    expect($replayer->calls)->toBe([[7, false]]);
    expect($this->events)->toHaveCount(1);
    expect([$this->events[0]->action, $this->events[0]->targetType, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['rejected-samples.replay', 'rejected-samples', 'local:7', AuditEvent::SUCCEEDED]);
});

test('it replays every data source', function (): void {
    $replayer = new InMemoryRejectedSampleReplayer();
    ($this->useCase($replayer))(null, null, false);

    expect($replayer->calls)->toBe([[null, false]]);
    expect($this->events[0]->targetId)->toBe('local:all');
});

test('a dry run moves nothing and records nothing', function (): void {
    $replayer = new InMemoryRejectedSampleReplayer();
    $result = ($this->useCase($replayer))(null, null, true);

    expect($result->dryRun)->toBeTrue();
    expect($replayer->calls)->toBe([[null, true]]);
    expect($this->events)->toBe([]);
});

test('a remote collector replays its own queue as the original never left its database', function (): void {
    $result = ($this->useCase(new InMemoryRejectedSampleReplayer(), true))(null, null, false);

    expect($result->database)->toBe(OperatorDatabase::Local);
    expect($this->events[0]->targetId)->toBe('local:all');
});

test('a run that moves nothing is reported and audited as failed', function (RejectedSampleReplayResult $answer): void {
    $result = ($this->useCase(new InMemoryRejectedSampleReplayer($answer)))(null, null, false);

    expect($result->succeeded())->toBeFalse();
    expect([$result->status, $result->reason])->toBe([$answer->status, $answer->reason]);
    expect(array_map(static fn(AuditEvent $event): string => $event->outcome, $this->events))->toBe([AuditEvent::FAILED]);
})->with('refusals');

test('an unknown outcome is a failure not an exception', function (): void {
    $result = ($this->useCase(new InMemoryRejectedSampleReplayer(fails: true)))(null, 7, false);

    expect($result->status)->toBe(RejectedSampleReplayResult::FAILED);
    expect([$this->events[0]->outcome, $this->events[0]->targetId])->toBe([AuditEvent::FAILED, 'local:7']);
});

test('what the run prints reaches the caller', function (): void {
    $seen = [];
    $replayer = new InMemoryRejectedSampleReplayer(printed: [['out', "line\n"], ['err', 'warning']]);
    ($this->useCase($replayer))(null, null, true, static function (string $stream, string $text) use (&$seen): void {
        $seen[] = [$stream, $text];
    });

    expect($seen)->toBe([['out', "line\n"], ['err', 'warning']]);
});

test('an operator without the devices realm is refused before anything is read', function (bool $dryRun): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $this->db->executeStatement('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (1, 5)');
    $replayer = new InMemoryRejectedSampleReplayer();

    try {
        ($this->useCase($replayer))(null, null, $dryRun);
        self::fail('The operator without the devices realm was admitted.');
    } catch (GraphManagementDenied) {
        expect($replayer->calls)->toBe([]);
        expect(array_map(static fn(AuditEvent $event): string => $event->decision, $this->events))->toBe([AuditEvent::DENIED]);
        // A refused dry run is recorded under the dry-run action so a query for refusals can tell them apart.
        expect($this->events[0]->action)->toBe($dryRun ? 'rejected-samples.replay.dry-run' : 'rejected-samples.replay');
    }
})->with('modes');

test('an empty operator name is refused and an unknown one too', function (): void {
    foreach (['', 'nobody'] as $operator) {
        $replayer = new InMemoryRejectedSampleReplayer();
        try {
            ($this->useCase($replayer))($operator, null, false);
            self::fail('Operator "' . $operator . '" was admitted.');
        } catch (GraphManagementDenied) {
            expect($replayer->calls)->toBe([]);
        }
    }
});
