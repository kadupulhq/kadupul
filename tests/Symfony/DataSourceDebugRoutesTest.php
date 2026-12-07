<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Troubleshooter routes through the kernel, the native session firewall,
 * the realm voter and the managed object voter. Only the session, the realm
 * grants, the device scope, the store and the repair worker are doubles.
 */
final class DataSourceDebugRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    /** @var list<int> */
    private array $realms = [8, 15];
    /** @var list<int> data sources whose device the account may manage */
    private array $permitted = [7, 8];
    private DataSourceDebugStore&MockObject $store;
    private DataSourceRepairer&MockObject $repairer;
    /** @var list<array{0: string, 1: mixed}> */
    private array $writes = [];
    private ?\Throwable $failure = null;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        // The firewall reads AuthenticatedSession and the console menu ConsoleAccess; one double serves both.
        $console = new class ($this->actor(...)) implements AuthenticatedSession, ConsoleAccess {
            /** @param \Closure(): ?Actor $actor */
            public function __construct(private readonly \Closure $actor) {}

            public function consoleActor(): ?Actor
            {
                return ($this->actor)();
            }

            public function canManageDevices(Actor $actor): bool
            {
                return true;
            }
        };
        // Both interfaces alias one native session service.
        $container->set(ConsoleAccess::class, $console);
        $realms = $this->createMock(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => $actor === 42 && in_array($realm, $this->realms, true));
        $container->set(RealmAccessChecker::class, $realms);
        $scope = $this->createMock(ManagedObjectScope::class);
        $scope->method('permitted')->willReturnCallback(fn(int $actor, ManagedObjects $objects): array => $objects->kind === ManagedObjectKind::DebugDataSource
            ? array_values(array_intersect($objects->ids, $this->permitted)) : []);
        $container->set(ManagedObjectScope::class, $scope);
        $this->store = $this->createMock(DataSourceDebugStore::class);
        $this->store->method('defaultRows')->willReturn(30);
        $this->store->method('list')->willReturnCallback(fn(int $actor, DebugFilters $filters): DebugPage => new DebugPage([
            new DebugCheck(7, 'Traffic <b>in</b>', true, 'operator', 1700000000, true, ['rrd_writable' => 1, 'rrd_exists' => 1, 'active' => 'on', 'rrd_match' => 0, 'valid_data' => 1, 'rra_timestamp2' => 1700000300], ['RRDfile does not match Data Source']),
            new DebugCheck(8, 'Load', false, null, null, false, [], []),
        ], 2, $filters, [3 => 'Main <site>'], [5 => 'router (10.0.0.1)'], [9 => 'Interface'], [1 => '5 Minute'], null));
        $this->store->method('report')->willReturnCallback(fn(int $actor, int $id): ?DebugReport => in_array($id, $this->permitted, true)
            ? new DebugReport($id, 'Traffic <b>in</b>', '/var/rra/traffic_7.rrd', DebugStatus::Complete, ['rrd_match' => 0, 'rrd_match_array' => ['ds' => ['traffic_in' => ['type' => 'COUNTER']]]], ['RRDfile does not match Data Source'], ['traffic_in' => ['type' => 'COUNTER']], ['rrdtool tune /var/rra/traffic_7.rrd --data-source-type traffic_in:COUNTER'], true)
            : null);
        foreach (['start', 'delete', 'startFiltered', 'purge'] as $method) {
            $this->store->method($method)->willReturnCallback(function (int $actor, mixed $selection = null) use ($method): int {
                if ($this->failure !== null) {
                    throw $this->failure;
                }
                $this->writes[] = [$method, $selection];
                return 1;
            });
        }
        $this->store->method('repair')->willReturnCallback(function (int $actor, int $id, \Closure $apply): bool {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->writes[] = ['repair', $id];
            return $apply($id);
        });
        $container->set(DataSourceDebugStore::class, $this->store);
        $this->repairer = $this->createMock(DataSourceRepairer::class);
        $container->set(DataSourceRepairer::class, $this->repairer);
    }

    private function actor(): ?Actor
    {
        return $this->actor;
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndRealmlessAccountsAreRefusedBeforeAnyRead(): void
    {
        $this->store->expects(self::never())->method('list');
        $this->store->expects(self::never())->method('report');
        $this->actor = null;
        foreach (['/graphing/data-source-debug', '/graphing/data-source-debug/7', '/graphing/data-source-debug/legacy'] as $uri) {
            $response = $this->get($uri);
            self::assertSame(401, $response->getStatusCode(), $uri);
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'), $uri);
            self::assertTrue($response->headers->hasCacheControlDirective('private'), $uri);
        }
        self::assertSame(401, $this->post('run', ['ids' => ['7']])->getStatusCode());
        $this->actor = new Actor(42, 'operator');
        $this->realms = [8];
        foreach (['/graphing/data-source-debug', '/graphing/data-source-debug/7', '/graphing/data-source-debug/legacy'] as $uri) {
            self::assertSame(403, $this->get($uri)->getStatusCode(), $uri);
        }
        self::assertSame(403, $this->post('purge')->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testListEscapesStoredNamesAndCarriesTheFiltersIntoEveryForm(): void
    {
        $response = $this->get('/graphing/data-source-debug?host_id=5&status=0&refresh=300');
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();
        self::assertStringNotContainsString('<b>in</b>', $html);
        self::assertStringNotContainsString('<site>', $html);
        self::assertStringContainsString('<meta http-equiv="refresh" content="300">', $html);
        $xpath = $this->xpath($response);
        self::assertSame(2, $xpath->query('//input[@name="data_source_debug_action[ids][]"]')->length);
        self::assertSame('/graphing/data-source-debug/7', $xpath->query('//tbody/tr[1]/td[2]/a')->item(0)->getAttribute('href'));
        $runAll = $xpath->query('//form[button[contains(., "Run All")]]')->item(0)->getAttribute('action');
        self::assertStringContainsString('host_id=5', $runAll);
        self::assertStringContainsString('status=0', $runAll);
        self::assertSame(3, $xpath->query('//form[@method="post"]//input[@name="data_source_debug_action[_token]"]')->length);
        self::assertSame(0, $xpath->query('//*[@onclick or @onchange or @onsubmit]')->length);
        self::assertSame(0, $xpath->query('//script')->length);
    }

    public function testMalformedFiltersAreRefused(): void
    {
        foreach (['?rows=0', '?rfilter[]=x', '?sort_column=info', '?status=3', '?debug=2', '?refresh=5', '?host_id=x', '?rfilter=(', '?done=hacked', '?unknown=1'] as $query) {
            self::assertSame(400, $this->get('/graphing/data-source-debug' . $query)->getStatusCode(), $query);
        }
    }

    public function testViewNeverWritesAndHidesDataSourcesOutsideTheScope(): void
    {
        $response = $this->get('/graphing/data-source-debug/7');
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();
        self::assertStringNotContainsString('<b>in</b>', $html);
        self::assertStringContainsString('rrdtool tune /var/rra/traffic_7.rrd', $html);
        $xpath = $this->xpath($response);
        self::assertSame(1, $xpath->query('//form[contains(@action, "/actions/repair")]')->length);
        self::assertSame(1, $xpath->query('//form[contains(@action, "/actions/rerun")]')->length);
        self::assertSame(404, $this->get('/graphing/data-source-debug/9')->getStatusCode());
        self::assertSame(400, $this->get('/graphing/data-source-debug/7?id=8')->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testEveryWriteNeedsAValidTokenAndAPermittedSelection(): void
    {
        self::assertSame(422, $this->post('run', ['ids' => ['7']], 'wrong')->getStatusCode());
        self::assertSame(422, $this->post('run', ['ids' => ['7']], null, 'https://elsewhere.example')->getStatusCode());
        self::assertSame(422, $this->post('run', ['ids' => ['7'], 'extra' => '1'])->getStatusCode());
        self::assertSame(422, $this->post('run', ['ids' => ['07']])->getStatusCode());
        self::assertSame(400, $this->post('run')->getStatusCode());
        self::assertSame(400, $this->post('repair', ['ids' => ['7', '8']])->getStatusCode());
        self::assertSame(400, $this->post('purge', ['ids' => ['7']])->getStatusCode());
        // One data source outside the account's devices refuses the whole selection.
        self::assertSame(403, $this->post('delete', ['ids' => ['7', '9']])->getStatusCode());
        self::assertSame(405, $this->kernel->handle(Request::create('/graphing/data-source-debug/actions/run'))->getStatusCode());
        self::assertSame([], $this->writes);

        $response = $this->post('run', ['ids' => ['8', '7']]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/graphing/data-source-debug?done=started&rfilter=&rows=-1&page=1&sort_column=name_cache&sort_direction=ASC&site_id=-1&host_id=-1&template_id=-1&status=-1&profile=-1&debug=-1&refresh=60', $response->headers->get('Location'));
        self::assertSame('/graphing/data-source-debug/7?done=started', $this->post('rerun', ['ids' => ['7']])->headers->get('Location'));
        self::assertSame(303, $this->post('delete', ['ids' => ['7']])->getStatusCode());
        self::assertSame(303, $this->post('purge')->getStatusCode());
        $filtered = $this->post('run-all', [], 'csrf-token', 'http://localhost', '?host_id=5&rfilter=eth');
        self::assertSame(303, $filtered->getStatusCode());
        self::assertStringContainsString('host_id=5', (string) $filtered->headers->get('Location'));
        self::assertSame(['start', [7, 8]], $this->writes[0]);
        self::assertSame(['start', [7]], $this->writes[1]);
        self::assertSame(['delete', [7]], $this->writes[2]);
        self::assertSame(['purge', null], $this->writes[3]);
        self::assertSame('startFiltered', $this->writes[4][0]);
        self::assertSame(5, $this->writes[4][1]->hostId);
        self::assertSame('eth', $this->writes[4][1]->search);
    }

    public function testRepairRunsTheWorkerInsideTheStoresWrite(): void
    {
        $this->repairer->expects(self::exactly(2))->method('repair')->with(7)->willReturnOnConsecutiveCalls(true, false);
        self::assertSame('/graphing/data-source-debug/7?done=repaired', $this->post('repair', ['ids' => ['7']])->headers->get('Location'));
        self::assertSame('/graphing/data-source-debug/7?done=repair_failed', $this->post('repair', ['ids' => ['7']])->headers->get('Location'));
        self::assertSame([['repair', 7], ['repair', 7]], $this->writes);
        self::assertStringContainsString('One or more RRDfile repairs failed.', (string) $this->get('/graphing/data-source-debug/7?done=repair_failed')->getContent());
    }

    public function testRefusalsAndUnknownOutcomesAtTheWriteAreReported(): void
    {
        $this->failure = new DataSourceDebugAccessDenied();
        self::assertSame(403, $this->post('run', ['ids' => ['7']])->getStatusCode());
        $this->failure = new \RuntimeException('lost connection');
        $unknown = $this->post('delete', ['ids' => ['7']]);
        self::assertSame(502, $unknown->getStatusCode());
        self::assertStringNotContainsString('lost connection', (string) $unknown->getContent());
    }

    public function testLegacyUrlsRedirectAndNeverReplayAMutation(): void
    {
        self::assertSame('/graphing/data-source-debug/12', $this->get('/graphing/data-source-debug/legacy?action=view&id=12')->headers->get('Location'));
        self::assertSame(404, $this->get('/graphing/data-source-debug/legacy?action=view&id=0')->getStatusCode());
        $filtered = $this->get('/graphing/data-source-debug/legacy?host_id=5&rfilter=' . base64_encode('eth[0-9]') . '&header=false&sort_column=nosort3');
        self::assertSame(302, $filtered->getStatusCode());
        $location = (string) $filtered->headers->get('Location');
        self::assertStringContainsString('host_id=5', $location);
        self::assertStringContainsString('rfilter=eth%5B0-9%5D', $location);
        self::assertStringContainsString('sort_column=name_cache', $location);
        self::assertSame(302, $this->get('/graphing/data-source-debug/legacy?purge=1&debug=-1&header=false')->getStatusCode());
        self::assertSame(302, $this->get('/graphing/data-source-debug/legacy?action=runall&debug=-1')->getStatusCode());
        self::assertSame(405, $this->get('/graphing/data-source-debug/legacy?action=ajax_hosts&term=a')->getStatusCode());
        self::assertSame(400, $this->get('/graphing/data-source-debug/legacy?status=9')->getStatusCode());
        self::assertSame(409, $this->kernel->handle(Request::create('/graphing/data-source-debug/legacy', 'POST', ['action' => 'actions', 'drp_action' => '2', 'chk_7' => 'on']))->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testOnlyRunAllTakesFiltersAndLegacyUrlsRefuseUnknownOrNestedQueries(): void
    {
        self::assertSame(400, $this->post('delete', ['ids' => ['7']], 'csrf-token', 'http://localhost', '?host_id=5')->getStatusCode());
        self::assertSame(400, $this->get('/graphing/data-source-debug/legacy?host_id[]=5')->getStatusCode());
        self::assertSame(400, $this->get('/graphing/data-source-debug/legacy?surprise=1')->getStatusCode());
        // A search that is not base64, or only looks like it, is the search itself.
        foreach (['eth-0' => 'eth-0', 'abc' => 'abc', base64_encode("\xff\xfe") => '//4%3D'] as $search => $encoded) {
            $location = (string) $this->get('/graphing/data-source-debug/legacy?rfilter=' . rawurlencode((string) $search))->headers->get('Location');
            self::assertStringContainsString('rfilter=' . $encoded, $location);
        }
        self::assertSame([], $this->writes);
    }

    public function testSubdirectoryInstallationsKeepTheirPrefix(): void
    {
        $request = Request::create('http://localhost/cacti/app.php/graphing/data-source-debug/legacy?action=view&id=7', server: ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php']);
        self::assertSame('/cacti/app.php/graphing/data-source-debug/7', $this->kernel->handle($request)->headers->get('Location'));
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $operation, array $fields = [], ?string $token = 'csrf-token', string $origin = 'http://localhost', string $query = ''): Response
    {
        $body = $fields + ($token === null ? [] : ['_token' => $token]);

        return $this->kernel->handle(Request::create('/graphing/data-source-debug/actions/' . $operation . $query, 'POST', ['data_source_debug_action' => $body], server: ['HTTP_ORIGIN' => $origin]));
    }

    private function xpath(Response $response): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue(@$document->loadHTML((string) $response->getContent()));

        return new \DOMXPath($document);
    }
}
