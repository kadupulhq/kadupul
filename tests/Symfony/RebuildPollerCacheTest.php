<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Command\PollerCacheRebuild;
use Kadupul\Graphing\Application\Command\RebuildPollerCache;
use Kadupul\Graphing\Application\Port\PollerCacheOutcome;
use Kadupul\Graphing\Application\Port\PollerCacheRequest;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryPollerCache;
use PHPUnit\Framework\TestCase;

/** The rebuild_poller_cache.php use case: realm 15, audit, outcomes and the setting read. */
abstract class RebuildPollerCacheFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected \Doctrine\DBAL\Connection $db;

    /** @var list<AuditEvent> */
    protected array $events = [];

    protected function setUp(): void
    {
        $this->db = $this->operatorDatabase(8, 15);
    }

    protected function useCase(InMemoryPollerCache $cache, bool $remote = false): RebuildPollerCache
    {
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->events[] = $event;
        });
        $topology = $this->createStub(CollectorTopology::class);
        $topology->method('isRemoteCollector')->willReturn($remote);
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $topology, $trail);

        return new RebuildPollerCache($access, $cache, $cache);
    }
}

pest()->extend(RebuildPollerCacheFixture::class);

test('it runs the request and audits the device', function (): void {
    $cache = new InMemoryPollerCache();
    $request = new PollerCacheRequest(hostId: '007', threads: 2);
    $result = ($this->useCase($cache))($request);

    expect($result->succeeded())->toBeTrue();
    expect([$result->status, $result->hosts, $result->database])->toBe([PollerCacheOutcome::REBUILT, 2, OperatorDatabase::Local]);
    expect($cache->requests)->toBe([$request]);
    expect($this->events)->toHaveCount(1);
    expect([$this->events[0]->action, $this->events[0]->targetType, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['poller-cache.rebuild', 'poller-cache', 'local:7', AuditEvent::SUCCEEDED]);
});

test('every device is audited as all and a remote collector works on the main database', function (): void {
    $cache = new InMemoryPollerCache();
    $result = ($this->useCase($cache, true))(new PollerCacheRequest());

    expect($result->database)->toBe(OperatorDatabase::Main);
    expect($this->events[0]->targetId)->toBe('main:all');
});

test('the progress closure reaches the rebuilder', function (): void {
    $seen = [];
    $cache = new InMemoryPollerCache(printed: [['out', "WARNING\n"], ['err', 'oops']]);
    ($this->useCase($cache))(new PollerCacheRequest(), static function (string $type, string $text) use (&$seen): void {
        $seen[] = [$type, $text];
    });

    expect($seen)->toBe([['out', "WARNING\n"], ['err', 'oops']]);
});

test('a failed worker is reported not thrown and audited as failed', function (): void {
    $result = ($this->useCase(new InMemoryPollerCache(outcome: null)))(new PollerCacheRequest());

    expect($result->status)->toBe(PollerCacheRebuild::FAILED);
    expect($result->succeeded())->toBeFalse();
    expect($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

test('an interrupted run fails and an already running one succeeds', function (): void {
    $interrupted = ($this->useCase(new InMemoryPollerCache(new PollerCacheOutcome(PollerCacheOutcome::INTERRUPTED))))(new PollerCacheRequest());
    $running = ($this->useCase(new InMemoryPollerCache(new PollerCacheOutcome(PollerCacheOutcome::ALREADY_RUNNING))))(new PollerCacheRequest());

    expect($interrupted->succeeded())->toBeFalse();
    expect($running->succeeded())->toBeTrue();
    expect(array_map(static fn(AuditEvent $event): string => $event->outcome, $this->events))->toBe([AuditEvent::FAILED, AuditEvent::SUCCEEDED]);
});

test('devices alone are not enough because the web page is utilities php', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 15');
    $this->db->executeStatement('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (1, 3)');
    $cache = new InMemoryPollerCache();

    foreach ([fn() => ($this->useCase($cache))(new PollerCacheRequest()), fn() => $this->useCase($cache)->concurrentProcesses()] as $attempt) {
        try {
            $attempt();
            self::fail('The operator without the Utilities realm was admitted.');
        } catch (GraphManagementDenied) {
            expect(true)->toBeTrue();
        }
    }
    expect($cache->requests)->toBe([]);
    expect($cache->settingReads)->toBe(0, 'the setting is not read for a refused operator');
    expect(array_map(static fn(AuditEvent $event): string => $event->decision, $this->events))->toBe([AuditEvent::DENIED, AuditEvent::DENIED]);
});

test('the setting is read for an authorized operator and signals are passed on', function (): void {
    $cache = new InMemoryPollerCache(running: true);
    $useCase = $this->useCase($cache);

    expect($useCase->concurrentProcesses())->toBe('4');
    expect($useCase->interrupt(15))->toBeTrue();
    expect($cache->signals)->toBe([15]);
});

test('an outcome the worker may not report is refused', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    new PollerCacheOutcome('done');
});
