<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataSourceDebugDomain;

use Kadupul\Graphing\Application\Command\RepairDataSource;
use Kadupul\Graphing\Application\Port\DataSourceDebugStore;
use Kadupul\Graphing\Application\Port\DataSourceRepairer;
use Kadupul\Graphing\Application\Port\ManagedObjectScope;
use Kadupul\Graphing\Application\Query\DataSourceDebugAccessDenied;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugCheck;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugFilters;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugPage;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugReport;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugStatus;
use Kadupul\Graphing\Domain\ManagedObjectKind;
use Kadupul\Graphing\Domain\ManagedObjects;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataSourceRepairer;
use Kadupul\Graphing\Infrastructure\Persistence\ManagementGraphScope;
use Kadupul\Graphing\Infrastructure\Symfony\Security\ManagedObjectVoter;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\SessionIdentity;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

// The Troubleshooter's filters, states and report rows, the managed object voter and the repair handoff.

test('filters default validate and round trip', function (): void {
    $defaults = DebugFilters::fromQuery([], 30);
    expect($defaults->query())->toBe(['rfilter' => '', 'rows' => '-1', 'page' => '1', 'sort_column' => 'name_cache', 'sort_direction' => 'ASC', 'site_id' => '-1', 'host_id' => '-1', 'template_id' => '-1', 'status' => '-1', 'profile' => '-1', 'debug' => '-1', 'refresh' => '60'])
        ->and($defaults->rows)->toBe(30);
    $query = ['rfilter' => 'eth[0-9]', 'rows' => '50', 'page' => '3', 'sort_column' => 'started', 'sort_direction' => 'DESC', 'site_id' => '0', 'host_id' => '7', 'template_id' => '9', 'status' => '2', 'profile' => '4', 'debug' => '1', 'refresh' => '300'];
    $filters = DebugFilters::fromQuery($query, 30);
    expect($filters->query())->toBe($query)
        ->and([$filters->rows, $filters->hostId, $filters->search])->toBe([50, 7, 'eth[0-9]'])
        ->and(DebugFilters::fromQuery($filters->query(), 30)->query())->toBe($filters->query());
});

dataset('malformed filters', function (): iterable {
    yield 'array value' => [['host_id' => ['1']]];
    yield 'unknown key' => [['action' => 'purge']];
    yield 'zero rows' => [['rows' => '0']];
    yield 'leading zero' => [['host_id' => '07']];
    yield 'below the sentinel' => [['site_id' => '-2']];
    yield 'unsortable column' => [['sort_column' => 'info']];
    yield 'bad direction' => [['sort_direction' => 'sideways']];
    yield 'unknown status' => [['status' => '3']];
    yield 'unknown refresh' => [['refresh' => '5']];
    yield 'unlisted refresh' => [['refresh' => '45']];
    yield 'invalid pattern' => [['rfilter' => '(']];
    yield 'long pattern' => [['rfilter' => str_repeat('a', 101)]];
    yield 'page zero' => [['page' => '0']];
});

test('malformed filters are refused', function (array $query): void {
    $this->expectException(\InvalidArgumentException::class);
    DebugFilters::fromQuery($query, 30);
})->with('malformed filters');

test('check states follow the legacy icons', function (): void {
    expect(array_map(DebugCheck::state(...), ['', false, null, '-', 1, 'on', 0, 'off', '1', 'unknown']))->toBe(['running', 'running', 'running', 'na', 'pass', 'pass', 'fail', 'fail', 'warn', 'warn']);
    $complete = new DebugCheck(7, 'Traffic', true, 'admin', 1, true, ['rrd_writable' => '', 'rrd_exists' => 1, 'active' => 'on', 'rrd_match' => 0, 'valid_data' => 1, 'rra_timestamp2' => 5], ['Mismatch']);
    expect($complete->states())->toBe(['status' => 'fail', 'writable' => 'running', 'exists' => 'pass', 'active' => 'pass', 'rrd_match' => 'fail', 'valid_data' => 'pass', 'rrd_updated' => 'warn']);
    $running = new DebugCheck(8, 'Load', true, null, 1, false, [], []);
    expect(array_values(array_unique($running->states())))->toBe(['running']);
    $passed = new DebugCheck(9, 'Load', true, null, 1, true, ['rrd_writable' => 1, 'rra_timestamp2' => 9], []);
    expect([$passed->states()['status'], $passed->states()['rrd_updated']])->toBe(['pass', 'pass']);
});

test('statuses match the legacy process status', function (): void {
    expect(DebugStatus::of(null, null))->toBe(DebugStatus::NotStarted)
        ->and(DebugStatus::of(false, null))->toBe(DebugStatus::Waiting)
        ->and(DebugStatus::of(false, ''))->toBe(DebugStatus::Analysis)
        ->and(DebugStatus::of(true, ''))->toBe(DebugStatus::Complete)
        ->and(DebugStatus::Waiting->refreshes())->toBeTrue()
        ->and(DebugStatus::Analysis->refreshes())->toBeTrue()
        ->and(DebugStatus::Complete->refreshes())->toBeFalse()
        ->and(DebugStatus::NotStarted->refreshes())->toBeFalse();
});

test('report rows mirror the legacy view', function (): void {
    $info = ['owner' => 'cacti', 'runas_website' => 'www-data', 'runas_poller' => 'cacti', 'rrd_folder_writable' => 1, 'rrd_writable' => 1, 'rrd_exists' => 1, 'active' => 'on',
        'last_result' => ['in' => 5, 'out' => 'U'], 'valid_data' => 0, 'rra_timestamp' => 10, 'rra_timestamp2' => 20, 'convert_name' => 1, 'rrd_match' => 0,
        'rrd_match_array' => ['ds' => ['traffic_in' => ['type' => 'COUNTER']]]];
    $complete = new DebugReport(7, 'Traffic', '/var/rra/t.rrd', DebugStatus::Complete, $info, ['Bad data'], [], [], false);
    $rows = $complete->rows();
    expect($rows)->toHaveCount(14)
        ->and($rows[3])->toBe(['Is RRA Folder writable by poller?', '/var/rra', 'pass'])
        ->and($rows[5])->toBe(['Does the RRDfile Exist?', 'Yes', 'pass'])
        ->and($rows[7])->toBe(['Did the poller receive valid data?', "in = 5\nout = U", 'fail'])
        ->and($rows[8])->toBe(['Was the RRDfile updated?', '', 'pass'])
        ->and($rows[13])->toBe(['Issues', 'Bad data', 'fail']);

    $analysing = new DebugReport(7, 'Traffic', null, DebugStatus::Analysis, $info, [], [], [], false);
    expect($analysing->issueText())->toBe(['Issues found!  Waiting on RRDfile update'])
        ->and($analysing->rows()[13][2])->toBe('warn');
    $initial = new DebugReport(7, 'Traffic', null, DebugStatus::Analysis, ['rrd_match' => 1, 'rrd_match_array' => ['ds' => []]], [], [], [], false);
    expect($initial->issueText())->toBe(['No Initial found!  Waiting on RRDfile update']);
    $waiting = new DebugReport(7, 'Traffic', null, DebugStatus::Waiting, ['last_result' => '-', 'active' => ''], [], [], [], false);
    expect($waiting->issueText())->toBe(['Waiting on analysis and RRDfile update'])
        ->and([$waiting->rows()[3][1], $waiting->rows()[3][2], $waiting->rows()[5][1], $waiting->rows()[6][1], $waiting->rows()[7][2], $waiting->rows()[13][2]])->toBe(['', 'none', '', 'Not Checked Yet', 'na', 'running']);
    $passed = new DebugReport(7, 'Traffic', null, DebugStatus::Complete, [], [], [], [], false);
    expect($passed->rows()[13][2])->toBe('pass');
});

test('pages know their neighbours', function (): void {
    $filters = DebugFilters::fromQuery(['rows' => '10', 'page' => '2'], 30);
    $page = new DebugPage([], 25, $filters, [], [], [], [], null);
    expect($page->hasPrevious())->toBeTrue()
        ->and($page->hasNext())->toBeTrue();
    $last = new DebugPage([], 20, $filters, [], [], [], [], null);
    expect($last->hasNext())->toBeFalse()
        ->and((new DebugPage([], 5, DebugFilters::fromQuery([], 30), [], [], [], [], null))->hasPrevious())->toBeFalse();
});

test('selections are validated deduplicated and sorted', function (): void {
    expect(ManagedObjects::of(ManagedObjectKind::DataSource, [9, 3, 7, 3])->ids)->toBe([3, 7, 9])
        ->and(ManagedObjects::one(ManagedObjectKind::Graph, 5)->ids)->toBe([5]);
    foreach ([[], [0], [-1], ['3'], [16777216], [1 => 3], array_fill(0, ManagedObjects::MAX_COUNT + 1, 1)] as $ids) {
        expect(fn() => ManagedObjects::of(ManagedObjectKind::Graph, $ids))->toThrow(\InvalidArgumentException::class, message: 'Accepted ' . json_encode($ids));
    }
    foreach (ManagedObjectKind::cases() as $kind) {
        expect(ManagedObjectKind::fromSecurityAttribute($kind->securityAttribute()))->toBe($kind);
    }
    expect(ManagedObjectKind::fromSecurityAttribute('KADUPUL_REALM_15'))->toBeNull()
        ->and(array_map(static fn(ManagedObjectKind $kind): string => $kind->table(), ManagedObjectKind::cases()))->toBe(['graph_local', 'data_local', 'data_local', 'host']);
});

test('scope predicates keep the legacy rule per kind', function (): void {
    $scope = ['graphs' => 'SELECT 1', 'devices' => 'SELECT 2'];
    expect(ManagementGraphScope::predicate(ManagedObjectKind::Graph, 'g', $scope))->toBe('(g.id IN (SELECT 1) AND (g.host_id = 0 OR g.host_id IN (SELECT 2)))')
        ->and(ManagementGraphScope::predicate(ManagedObjectKind::DataSource, 'dl', $scope))->toBe('(dl.host_id = 0 OR dl.host_id IN (SELECT 2))')
        ->and(ManagementGraphScope::predicate(ManagedObjectKind::DebugDataSource, 'dl', $scope))->toBe('(dl.host_id > 0 AND dl.host_id IN (SELECT 2))')
        ->and(ManagementGraphScope::predicate(ManagedObjectKind::Device, 'h', $scope))->toBe('(h.id IN (SELECT 2))');
    $this->expectException(\InvalidArgumentException::class);
    ManagementGraphScope::predicate(ManagedObjectKind::Device, 'h; DROP', $scope);
});

test('the voter grants only a wholly permitted selection', function (): void {
    $failure = false;
    $scope = $this->createMock(ManagedObjectScope::class);
    $scope->method('permitted')->willReturnCallback(function (int $actor, ManagedObjects $objects) use (&$failure): array {
        if ($failure) {
            throw new \RuntimeException('database unavailable');
        }
        return $actor === 42 ? array_values(array_intersect($objects->ids, [1, 2])) : [];
    });
    $voter = new ManagedObjectVoter($scope);
    $token = new UsernamePasswordToken(new SessionIdentity(new Actor(42, 'operator')), 'native_session');
    $attribute = ManagedObjectKind::DataSource->securityAttribute();
    expect($voter->vote($token, ManagedObjects::of(ManagedObjectKind::DataSource, [1, 2]), [$attribute]))->toBe(VoterInterface::ACCESS_GRANTED)
        ->and($voter->vote($token, ManagedObjects::of(ManagedObjectKind::DataSource, [1, 3]), [$attribute]))->toBe(VoterInterface::ACCESS_DENIED)
        ->and($voter->vote($token, ManagedObjects::of(ManagedObjectKind::Graph, [1]), [$attribute]))->toBe(VoterInterface::ACCESS_ABSTAIN)
        ->and($voter->vote($token, [1], [$attribute]))->toBe(VoterInterface::ACCESS_ABSTAIN)
        ->and($voter->supportsAttribute($attribute))->toBeTrue()
        ->and($voter->supportsAttribute('KADUPUL_REALM_15'))->toBeFalse();
    // An account that is not a console actor never reaches the scope.
    $foreign = new UsernamePasswordToken(new InMemoryUser('operator', null), 'native_session');
    expect($voter->vote($foreign, ManagedObjects::of(ManagedObjectKind::DataSource, [1]), [$attribute]))->toBe(VoterInterface::ACCESS_DENIED);
    $failure = true;
    expect($voter->vote($token, ManagedObjects::of(ManagedObjectKind::DataSource, [1]), [$attribute]))->toBe(VoterInterface::ACCESS_DENIED);
});

test('repair hands the worker to the stores audited write', function (): void {
    $store = $this->createMock(DataSourceDebugStore::class);
    $store->method('repair')->willReturnCallback(static fn(int $actor, int $id, \Closure $apply): bool => $actor === 42 && $id === 7 ? $apply($id) : throw new DataSourceDebugAccessDenied());
    $repairer = $this->createMock(DataSourceRepairer::class);
    $repairer->expects($this->once())->method('repair')->with(7)->willReturn(true);
    $repair = new RepairDataSource($store, $repairer);
    expect($repair(new Actor(42, 'operator'), 7))->toBeTrue();
    $this->expectException(DataSourceDebugAccessDenied::class);
    $repair(new Actor(42, 'operator'), 8);
});

test('the repair worker outcome must be reported', function (): void {
    $results = [
        ['ok' => true, 'result' => ['status' => 'ok', 'repaired' => true]],
        ['ok' => true, 'result' => ['status' => 'ok', 'repaired' => false]],
    ];
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturnCallback(function (string $script, string $marker, array $command, ?float $timeout) use (&$results): array {
        expect([$script, $marker, $command, $timeout])->toBe(['legacy-data-source-repair.php', LegacyDataSourceRepairer::MARKER, ['data_source' => 7], 30.0]);
        return array_shift($results) ?? ['ok' => false, 'result' => null];
    });
    $repairer = new LegacyDataSourceRepairer($worker);
    expect($repairer->repair(7))->toBeTrue()
        ->and($repairer->repair(7))->toBeFalse();
    $this->expectException(\RuntimeException::class);
    $repairer->repair(7);
});
