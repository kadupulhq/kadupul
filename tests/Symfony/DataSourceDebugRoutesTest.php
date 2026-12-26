<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataSourceDebugRoutes;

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
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// The Troubleshooter routes through the kernel, the native session firewall,
// the realm voter and the managed object voter. Only the session, the realm
// grants, the device scope, the store and the repair worker are doubles.

beforeEach(function (): void {
    $this->actor = null;
    $this->realms = [8, 15];
    $this->permitted = [7, 8];
    $this->writes = [];
    $this->failure = null;
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    // The firewall reads AuthenticatedSession and the console menu ConsoleAccess; one double serves both.
    $console = new class (actor(...)) implements AuthenticatedSession, ConsoleAccess {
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
});

function actor(): ?Actor
{
    return test()->actor;
}

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and realmless accounts are refused before any read', function (): void {
    $this->store->expects($this->never())->method('list');
    $this->store->expects($this->never())->method('report');
    $this->actor = null;
    foreach (['/graphing/data-source-debug', '/graphing/data-source-debug/7', '/graphing/data-source-debug/legacy'] as $uri) {
        $response = get($uri);
        expect($response->getStatusCode())->toBe(401, $uri)
            ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue($uri)
            ->and($response->headers->hasCacheControlDirective('private'))->toBeTrue($uri);
    }
    expect(post('run', ['ids' => ['7']])->getStatusCode())->toBe(401);
    $this->actor = new Actor(42, 'operator');
    $this->realms = [8];
    foreach (['/graphing/data-source-debug', '/graphing/data-source-debug/7', '/graphing/data-source-debug/legacy'] as $uri) {
        expect(get($uri)->getStatusCode())->toBe(403, $uri);
    }
    expect(post('purge')->getStatusCode())->toBe(403)
        ->and($this->writes)->toBe([]);
});

test('list escapes stored names and carries the filters into every form', function (): void {
    $response = get('/graphing/data-source-debug?host_id=5&status=0&refresh=300');
    expect($response->getStatusCode())->toBe(200);
    $html = (string) $response->getContent();
    expect($html)->not->toContain('<b>in</b>')
        ->not->toContain('<site>')
        ->toContain('<meta http-equiv="refresh" content="300">');
    $xpath = xpath($response);
    expect($xpath->query('//input[@name="data_source_debug_action[ids][]"]')->length)->toBe(2)
        ->and($xpath->query('//tbody/tr[1]/td[2]/a')->item(0)->getAttribute('href'))->toBe('/graphing/data-source-debug/7');
    $runAll = $xpath->query('//form[button[contains(., "Run All")]]')->item(0)->getAttribute('action');
    expect($runAll)->toContain('host_id=5')
        ->toContain('status=0')
        ->and($xpath->query('//form[@method="post"]//input[@name="data_source_debug_action[_token]"]')->length)->toBe(3)
        ->and($xpath->query('//*[@onclick or @onchange or @onsubmit]')->length)->toBe(0)
        ->and($xpath->query('//script')->length)->toBe(0);
});

test('malformed filters are refused', function (): void {
    foreach (['?rows=0', '?rfilter[]=x', '?sort_column=info', '?status=3', '?debug=2', '?refresh=5', '?host_id=x', '?rfilter=(', '?done=hacked', '?unknown=1'] as $query) {
        expect(get('/graphing/data-source-debug' . $query)->getStatusCode())->toBe(400, $query);
    }
});

test('view never writes and hides data sources outside the scope', function (): void {
    $response = get('/graphing/data-source-debug/7');
    expect($response->getStatusCode())->toBe(200);
    $html = (string) $response->getContent();
    expect($html)->not->toContain('<b>in</b>')
        ->toContain('rrdtool tune /var/rra/traffic_7.rrd');
    $xpath = xpath($response);
    expect($xpath->query('//form[contains(@action, "/actions/repair")]')->length)->toBe(1)
        ->and($xpath->query('//form[contains(@action, "/actions/rerun")]')->length)->toBe(1)
        ->and(get('/graphing/data-source-debug/9')->getStatusCode())->toBe(404)
        ->and(get('/graphing/data-source-debug/7?id=8')->getStatusCode())->toBe(400)
        ->and($this->writes)->toBe([]);
});

test('every write needs a valid token and a permitted selection', function (): void {
    expect(post('run', ['ids' => ['7']], 'wrong')->getStatusCode())->toBe(422)
        ->and(post('run', ['ids' => ['7']], null, 'https://elsewhere.example')->getStatusCode())->toBe(422)
        ->and(post('run', ['ids' => ['7'], 'extra' => '1'])->getStatusCode())->toBe(422)
        ->and(post('run', ['ids' => ['07']])->getStatusCode())->toBe(422)
        ->and(post('run')->getStatusCode())->toBe(400)
        ->and(post('repair', ['ids' => ['7', '8']])->getStatusCode())->toBe(400)
        ->and(post('purge', ['ids' => ['7']])->getStatusCode())->toBe(400);
    // One data source outside the account's devices refuses the whole selection.
    expect(post('delete', ['ids' => ['7', '9']])->getStatusCode())->toBe(403)
        ->and($this->kernel->handle(Request::create('/graphing/data-source-debug/actions/run'))->getStatusCode())->toBe(405)
        ->and($this->writes)->toBe([]);

    $response = post('run', ['ids' => ['8', '7']]);
    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/graphing/data-source-debug?done=started&rfilter=&rows=-1&page=1&sort_column=name_cache&sort_direction=ASC&site_id=-1&host_id=-1&template_id=-1&status=-1&profile=-1&debug=-1&refresh=60')
        ->and(post('rerun', ['ids' => ['7']])->headers->get('Location'))->toBe('/graphing/data-source-debug/7?done=started')
        ->and(post('delete', ['ids' => ['7']])->getStatusCode())->toBe(303)
        ->and(post('purge')->getStatusCode())->toBe(303);
    $filtered = post('run-all', [], 'csrf-token', 'http://localhost', '?host_id=5&rfilter=eth');
    expect($filtered->getStatusCode())->toBe(303)
        ->and((string) $filtered->headers->get('Location'))->toContain('host_id=5')
        ->and($this->writes[0])->toBe(['start', [7, 8]])
        ->and($this->writes[1])->toBe(['start', [7]])
        ->and($this->writes[2])->toBe(['delete', [7]])
        ->and($this->writes[3])->toBe(['purge', null])
        ->and($this->writes[4][0])->toBe('startFiltered')
        ->and($this->writes[4][1]->hostId)->toBe(5);
    expect($this->writes[4][1]->search)->toBe('eth');
});

test('repair runs the worker inside the stores write', function (): void {
    $this->repairer->expects($this->exactly(2))->method('repair')->with(7)->willReturnOnConsecutiveCalls(true, false);
    expect(post('repair', ['ids' => ['7']])->headers->get('Location'))->toBe('/graphing/data-source-debug/7?done=repaired')
        ->and(post('repair', ['ids' => ['7']])->headers->get('Location'))->toBe('/graphing/data-source-debug/7?done=repair_failed')
        ->and($this->writes)->toBe([['repair', 7], ['repair', 7]])
        ->and((string) get('/graphing/data-source-debug/7?done=repair_failed')->getContent())->toContain('One or more RRDfile repairs failed.');
});

test('refusals and unknown outcomes at the write are reported', function (): void {
    $this->failure = new DataSourceDebugAccessDenied();
    expect(post('run', ['ids' => ['7']])->getStatusCode())->toBe(403);
    $this->failure = new \RuntimeException('lost connection');
    $unknown = post('delete', ['ids' => ['7']]);
    expect($unknown->getStatusCode())->toBe(502)
        ->and((string) $unknown->getContent())->not->toContain('lost connection');
});

test('legacy urls redirect and never replay a mutation', function (): void {
    expect(get('/graphing/data-source-debug/legacy?action=view&id=12')->headers->get('Location'))->toBe('/graphing/data-source-debug/12')
        ->and(get('/graphing/data-source-debug/legacy?action=view&id=0')->getStatusCode())->toBe(404);
    $filtered = get('/graphing/data-source-debug/legacy?host_id=5&rfilter=' . base64_encode('eth[0-9]') . '&header=false&sort_column=nosort3');
    expect($filtered->getStatusCode())->toBe(302);
    $location = (string) $filtered->headers->get('Location');
    expect($location)->toContain('host_id=5')
        ->toContain('rfilter=eth%5B0-9%5D')
        ->toContain('sort_column=name_cache')
        ->and(get('/graphing/data-source-debug/legacy?purge=1&debug=-1&header=false')->getStatusCode())->toBe(302)
        ->and(get('/graphing/data-source-debug/legacy?action=runall&debug=-1')->getStatusCode())->toBe(302)
        ->and(get('/graphing/data-source-debug/legacy?action=ajax_hosts&term=a')->getStatusCode())->toBe(405)
        ->and(get('/graphing/data-source-debug/legacy?status=9')->getStatusCode())->toBe(400)
        ->and($this->kernel->handle(Request::create('/graphing/data-source-debug/legacy', 'POST', ['action' => 'actions', 'drp_action' => '2', 'chk_7' => 'on']))->getStatusCode())->toBe(409);
    expect($this->writes)->toBe([]);
});

test('only run all takes filters and legacy urls refuse unknown or nested queries', function (): void {
    expect(post('delete', ['ids' => ['7']], 'csrf-token', 'http://localhost', '?host_id=5')->getStatusCode())->toBe(400)
        ->and(get('/graphing/data-source-debug/legacy?host_id[]=5')->getStatusCode())->toBe(400)
        ->and(get('/graphing/data-source-debug/legacy?surprise=1')->getStatusCode())->toBe(400);
    // A search that is not base64, or only looks like it, is the search itself.
    foreach (['eth-0' => 'eth-0', 'abc' => 'abc', base64_encode("\xff\xfe") => '//4%3D'] as $search => $encoded) {
        $location = (string) get('/graphing/data-source-debug/legacy?rfilter=' . rawurlencode((string) $search))->headers->get('Location');
        expect($location)->toContain('rfilter=' . $encoded);
    }
    expect($this->writes)->toBe([]);
});

test('subdirectory installations keep their prefix', function (): void {
    $request = Request::create('http://localhost/cacti/app.php/graphing/data-source-debug/legacy?action=view&id=7', server: ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php']);
    expect($this->kernel->handle($request)->headers->get('Location'))->toBe('/cacti/app.php/graphing/data-source-debug/7');
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $operation, array $fields = [], ?string $token = 'csrf-token', string $origin = 'http://localhost', string $query = ''): Response
{
    $body = $fields + ($token === null ? [] : ['_token' => $token]);

    return test()->kernel->handle(Request::create('/graphing/data-source-debug/actions/' . $operation . $query, 'POST', ['data_source_debug_action' => $body], server: ['HTTP_ORIGIN' => $origin]));
}

function xpath(Response $response): \DOMXPath
{
    $document = new \DOMDocument();
    expect(@$document->loadHTML((string) $response->getContent()))->toBeTrue();

    return new \DOMXPath($document);
}
