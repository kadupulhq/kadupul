<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\EmptyPollerOutput;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Port\PollerOutputDrainResult;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryPollerOutputDrain;
use PHPUnit\Framework\TestCase;

abstract class EmptyPollerOutputFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected \Doctrine\DBAL\Connection $db;

    /** @var list<AuditEvent> */
    protected array $events = [];

    protected function setUp(): void
    {
        $this->db = $this->operatorDatabase(8, 3);
    }

    protected function useCase(InMemoryPollerOutputDrain $drain, bool $remoteCollector = false): EmptyPollerOutput
    {
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->events[] = $event;
        });
        $topology = $this->createStub(CollectorTopology::class);
        $topology->method('isRemoteCollector')->willReturn($remoteCollector);

        return new EmptyPollerOutput(new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $topology, $trail), $drain);
    }

    /** @return iterable<string, array{string}> */
    public static function refusals(): iterable
    {
        yield 'rrdtool could not start' => [PollerOutputDrainResult::RRD_UNAVAILABLE];
        yield 'the queue could not be counted' => [PollerOutputDrainResult::COUNT_UNAVAILABLE];
        yield 'a pass made no progress' => [PollerOutputDrainResult::NO_PROGRESS];
        yield 'the worker failed' => [PollerOutputDrainResult::FAILED];
    }
}

pest()->extend(EmptyPollerOutputFixture::class);

dataset('refusals', EmptyPollerOutputFixture::refusals(...));

test('it empties the queue and audits the success', function (): void {
    $drain = new InMemoryPollerOutputDrain();
    $result = ($this->useCase($drain))(null);

    expect($result->succeeded())->toBeTrue();
    expect([$result->updates, $result->status, $result->database])->toBe([3, PollerOutputDrainResult::OK, OperatorDatabase::Local]);
    expect($drain->drained)->toBe(1);
    expect($this->events)->toHaveCount(1);
    expect([$this->events[0]->action, $this->events[0]->targetType, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['poller-output.empty', 'poller-output', 'local:queue', AuditEvent::SUCCEEDED]);
});

test('a remote collector drains its own queue as the original never left its database', function (): void {
    $drain = new InMemoryPollerOutputDrain();
    $result = ($this->useCase($drain, true))(null);

    expect($result->database)->toBe(OperatorDatabase::Local);
    expect($this->events[0]->targetId)->toBe('local:queue');
});

test('a pass that does not empty the queue is reported and audited as failed', function (string $status): void {
    $result = ($this->useCase(new InMemoryPollerOutputDrain(new PollerOutputDrainResult($status))))(null);

    expect($result->succeeded())->toBeFalse();
    expect($result->status)->toBe($status);
    expect(array_map(static fn(AuditEvent $event): string => $event->outcome, $this->events))->toBe([AuditEvent::FAILED]);
})->with('refusals');

test('an unknown outcome is a failure not an exception', function (): void {
    $result = ($this->useCase(new InMemoryPollerOutputDrain(fails: true)))(null);

    expect($result->status)->toBe(PollerOutputDrainResult::FAILED);
    expect([$this->events[0]->outcome, $this->events[0]->targetId])->toBe([AuditEvent::FAILED, 'local:queue']);
});

test('what the pass prints reaches the caller', function (): void {
    $seen = [];
    $drain = new InMemoryPollerOutputDrain(printed: [['out', "OK u:0.01\n"], ['err', 'warning']]);
    ($this->useCase($drain))(null, static function (string $stream, string $text) use (&$seen): void {
        $seen[] = [$stream, $text];
    });

    expect($seen)->toBe([['out', "OK u:0.01\n"], ['err', 'warning']]);
});

test('an operator without the devices realm is refused before the queue is touched', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $this->db->executeStatement('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (1, 5)');
    $drain = new InMemoryPollerOutputDrain();

    try {
        ($this->useCase($drain))(null);
        self::fail('The operator without the devices realm was admitted.');
    } catch (GraphManagementDenied) {
        expect($drain->drained)->toBe(0);
        expect(array_map(static fn(AuditEvent $event): string => $event->decision, $this->events))->toBe([AuditEvent::DENIED]);
    }
});

test('an empty operator name is refused and an unknown one too', function (): void {
    foreach (['', 'nobody'] as $operator) {
        $drain = new InMemoryPollerOutputDrain();
        try {
            ($this->useCase($drain))($operator);
            self::fail('Operator "' . $operator . '" was admitted.');
        } catch (GraphManagementDenied) {
            expect($drain->drained)->toBe(0);
        }
    }
});
