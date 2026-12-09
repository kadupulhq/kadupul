<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/** The Troubleshooter's filters, states and report rows, the managed object voter and the repair handoff. */
final class DataSourceDebugDomainTest extends TestCase
{
    public function testFiltersDefaultValidateAndRoundTrip(): void
    {
        $defaults = DebugFilters::fromQuery([], 30);
        self::assertSame(['rfilter' => '', 'rows' => '-1', 'page' => '1', 'sort_column' => 'name_cache', 'sort_direction' => 'ASC', 'site_id' => '-1', 'host_id' => '-1', 'template_id' => '-1', 'status' => '-1', 'profile' => '-1', 'debug' => '-1', 'refresh' => '60'], $defaults->query());
        self::assertSame(30, $defaults->rows);
        $query = ['rfilter' => 'eth[0-9]', 'rows' => '50', 'page' => '3', 'sort_column' => 'started', 'sort_direction' => 'DESC', 'site_id' => '0', 'host_id' => '7', 'template_id' => '9', 'status' => '2', 'profile' => '4', 'debug' => '1', 'refresh' => '300'];
        $filters = DebugFilters::fromQuery($query, 30);
        self::assertSame($query, $filters->query());
        self::assertSame([50, 7, 'eth[0-9]'], [$filters->rows, $filters->hostId, $filters->search]);
        self::assertSame($filters->query(), DebugFilters::fromQuery($filters->query(), 30)->query());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedFilters(): iterable
    {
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
    }

    /** @param array<string, mixed> $query */
    #[DataProvider('malformedFilters')]
    public function testMalformedFiltersAreRefused(array $query): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DebugFilters::fromQuery($query, 30);
    }

    public function testCheckStatesFollowTheLegacyIcons(): void
    {
        self::assertSame(['running', 'running', 'running', 'na', 'pass', 'pass', 'fail', 'fail', 'warn', 'warn'], array_map(DebugCheck::state(...), ['', false, null, '-', 1, 'on', 0, 'off', '1', 'unknown']));
        $complete = new DebugCheck(7, 'Traffic', true, 'admin', 1, true, ['rrd_writable' => '', 'rrd_exists' => 1, 'active' => 'on', 'rrd_match' => 0, 'valid_data' => 1, 'rra_timestamp2' => 5], ['Mismatch']);
        self::assertSame(['status' => 'fail', 'writable' => 'running', 'exists' => 'pass', 'active' => 'pass', 'rrd_match' => 'fail', 'valid_data' => 'pass', 'rrd_updated' => 'warn'], $complete->states());
        $running = new DebugCheck(8, 'Load', true, null, 1, false, [], []);
        self::assertSame(['running'], array_values(array_unique($running->states())));
        $passed = new DebugCheck(9, 'Load', true, null, 1, true, ['rrd_writable' => 1, 'rra_timestamp2' => 9], []);
        self::assertSame(['pass', 'pass'], [$passed->states()['status'], $passed->states()['rrd_updated']]);
    }

    public function testStatusesMatchTheLegacyProcessStatus(): void
    {
        self::assertSame(DebugStatus::NotStarted, DebugStatus::of(null, null));
        self::assertSame(DebugStatus::Waiting, DebugStatus::of(false, null));
        self::assertSame(DebugStatus::Analysis, DebugStatus::of(false, ''));
        self::assertSame(DebugStatus::Complete, DebugStatus::of(true, ''));
        self::assertTrue(DebugStatus::Waiting->refreshes());
        self::assertTrue(DebugStatus::Analysis->refreshes());
        self::assertFalse(DebugStatus::Complete->refreshes());
        self::assertFalse(DebugStatus::NotStarted->refreshes());
    }

    public function testReportRowsMirrorTheLegacyView(): void
    {
        $info = ['owner' => 'cacti', 'runas_website' => 'www-data', 'runas_poller' => 'cacti', 'rrd_folder_writable' => 1, 'rrd_writable' => 1, 'rrd_exists' => 1, 'active' => 'on',
            'last_result' => ['in' => 5, 'out' => 'U'], 'valid_data' => 0, 'rra_timestamp' => 10, 'rra_timestamp2' => 20, 'convert_name' => 1, 'rrd_match' => 0,
            'rrd_match_array' => ['ds' => ['traffic_in' => ['type' => 'COUNTER']]]];
        $complete = new DebugReport(7, 'Traffic', '/var/rra/t.rrd', DebugStatus::Complete, $info, ['Bad data'], [], [], false);
        $rows = $complete->rows();
        self::assertCount(14, $rows);
        self::assertSame(['Is RRA Folder writable by poller?', '/var/rra', 'pass'], $rows[3]);
        self::assertSame(['Does the RRDfile Exist?', 'Yes', 'pass'], $rows[5]);
        self::assertSame(['Did the poller receive valid data?', "in = 5\nout = U", 'fail'], $rows[7]);
        self::assertSame(['Was the RRDfile updated?', '', 'pass'], $rows[8]);
        self::assertSame(['Issues', 'Bad data', 'fail'], $rows[13]);

        $analysing = new DebugReport(7, 'Traffic', null, DebugStatus::Analysis, $info, [], [], [], false);
        self::assertSame(['Issues found!  Waiting on RRDfile update'], $analysing->issueText());
        self::assertSame('warn', $analysing->rows()[13][2]);
        $initial = new DebugReport(7, 'Traffic', null, DebugStatus::Analysis, ['rrd_match' => 1, 'rrd_match_array' => ['ds' => []]], [], [], [], false);
        self::assertSame(['No Initial found!  Waiting on RRDfile update'], $initial->issueText());
        $waiting = new DebugReport(7, 'Traffic', null, DebugStatus::Waiting, ['last_result' => '-', 'active' => ''], [], [], [], false);
        self::assertSame(['Waiting on analysis and RRDfile update'], $waiting->issueText());
        self::assertSame(['', 'none', '', 'Not Checked Yet', 'na', 'running'], [$waiting->rows()[3][1], $waiting->rows()[3][2], $waiting->rows()[5][1], $waiting->rows()[6][1], $waiting->rows()[7][2], $waiting->rows()[13][2]]);
        $passed = new DebugReport(7, 'Traffic', null, DebugStatus::Complete, [], [], [], [], false);
        self::assertSame('pass', $passed->rows()[13][2]);
    }

    public function testPagesKnowTheirNeighbours(): void
    {
        $filters = DebugFilters::fromQuery(['rows' => '10', 'page' => '2'], 30);
        $page = new DebugPage([], 25, $filters, [], [], [], [], null);
        self::assertTrue($page->hasPrevious());
        self::assertTrue($page->hasNext());
        $last = new DebugPage([], 20, $filters, [], [], [], [], null);
        self::assertFalse($last->hasNext());
        self::assertFalse((new DebugPage([], 5, DebugFilters::fromQuery([], 30), [], [], [], [], null))->hasPrevious());
    }

    public function testSelectionsAreValidatedDeduplicatedAndSorted(): void
    {
        self::assertSame([3, 7, 9], ManagedObjects::of(ManagedObjectKind::DataSource, [9, 3, 7, 3])->ids);
        self::assertSame([5], ManagedObjects::one(ManagedObjectKind::Graph, 5)->ids);
        foreach ([[], [0], [-1], ['3'], [16777216], [1 => 3], array_fill(0, ManagedObjects::MAX_COUNT + 1, 1)] as $ids) {
            try {
                ManagedObjects::of(ManagedObjectKind::Graph, $ids);
                self::fail('Accepted ' . json_encode($ids));
            } catch (\InvalidArgumentException) {
            }
        }
        foreach (ManagedObjectKind::cases() as $kind) {
            self::assertSame($kind, ManagedObjectKind::fromSecurityAttribute($kind->securityAttribute()));
        }
        self::assertNull(ManagedObjectKind::fromSecurityAttribute('KADUPUL_REALM_15'));
        self::assertSame(['graph_local', 'data_local', 'data_local', 'host'], array_map(static fn(ManagedObjectKind $kind): string => $kind->table(), ManagedObjectKind::cases()));
    }

    public function testScopePredicatesKeepTheLegacyRulePerKind(): void
    {
        $scope = ['graphs' => 'SELECT 1', 'devices' => 'SELECT 2'];
        self::assertSame('(g.id IN (SELECT 1) AND (g.host_id = 0 OR g.host_id IN (SELECT 2)))', ManagementGraphScope::predicate(ManagedObjectKind::Graph, 'g', $scope));
        self::assertSame('(dl.host_id = 0 OR dl.host_id IN (SELECT 2))', ManagementGraphScope::predicate(ManagedObjectKind::DataSource, 'dl', $scope));
        self::assertSame('(dl.host_id > 0 AND dl.host_id IN (SELECT 2))', ManagementGraphScope::predicate(ManagedObjectKind::DebugDataSource, 'dl', $scope));
        self::assertSame('(h.id IN (SELECT 2))', ManagementGraphScope::predicate(ManagedObjectKind::Device, 'h', $scope));
        $this->expectException(\InvalidArgumentException::class);
        ManagementGraphScope::predicate(ManagedObjectKind::Device, 'h; DROP', $scope);
    }

    public function testTheVoterGrantsOnlyAWhollyPermittedSelection(): void
    {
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
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, ManagedObjects::of(ManagedObjectKind::DataSource, [1, 2]), [$attribute]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, ManagedObjects::of(ManagedObjectKind::DataSource, [1, 3]), [$attribute]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, ManagedObjects::of(ManagedObjectKind::Graph, [1]), [$attribute]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, [1], [$attribute]));
        self::assertTrue($voter->supportsAttribute($attribute));
        self::assertFalse($voter->supportsAttribute('KADUPUL_REALM_15'));
        // An account that is not a console actor never reaches the scope.
        $foreign = new UsernamePasswordToken(new InMemoryUser('operator', null), 'native_session');
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($foreign, ManagedObjects::of(ManagedObjectKind::DataSource, [1]), [$attribute]));
        $failure = true;
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, ManagedObjects::of(ManagedObjectKind::DataSource, [1]), [$attribute]));
    }

    public function testRepairHandsTheWorkerToTheStoresAuditedWrite(): void
    {
        $store = $this->createMock(DataSourceDebugStore::class);
        $store->method('repair')->willReturnCallback(static fn(int $actor, int $id, \Closure $apply): bool => $actor === 42 && $id === 7 ? $apply($id) : throw new DataSourceDebugAccessDenied());
        $repairer = $this->createMock(DataSourceRepairer::class);
        $repairer->expects(self::once())->method('repair')->with(7)->willReturn(true);
        $repair = new RepairDataSource($store, $repairer);
        self::assertTrue($repair(new Actor(42, 'operator'), 7));
        $this->expectException(DataSourceDebugAccessDenied::class);
        $repair(new Actor(42, 'operator'), 8);
    }

    public function testTheRepairWorkerOutcomeMustBeReported(): void
    {
        $results = [
            ['ok' => true, 'result' => ['status' => 'ok', 'repaired' => true]],
            ['ok' => true, 'result' => ['status' => 'ok', 'repaired' => false]],
        ];
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->method('run')->willReturnCallback(function (string $script, string $marker, array $command, ?float $timeout) use (&$results): array {
            self::assertSame(['legacy-data-source-repair.php', LegacyDataSourceRepairer::MARKER, ['data_source' => 7], 30.0], [$script, $marker, $command, $timeout]);
            return array_shift($results) ?? ['ok' => false, 'result' => null];
        });
        $repairer = new LegacyDataSourceRepairer($worker);
        self::assertTrue($repairer->repair(7));
        self::assertFalse($repairer->repair(7));
        $this->expectException(\RuntimeException::class);
        $repairer->repair(7);
    }
}
