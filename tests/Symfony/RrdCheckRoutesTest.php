<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RrdCheckRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Port\RrdCheckPreferences;
use Kadupul\Platform\Application\Port\RrdCheckStore;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\RrdCheck\RrdCheckFilters;
use Kadupul\Platform\Domain\RrdCheck\RrdCheckPage;
use Kadupul\Platform\Domain\RrdCheck\RrdCheckProblem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->purgeFails = false;
    $this->listed = [];
    $this->saved = [];
    $this->purged = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(RrdCheckAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new RrdCheckAccessDenied(false) : $this->actor);
    $container->set(RrdCheckAccess::class, $access);
    $this->store = $this->createMock(RrdCheckStore::class);
    $this->store->method('defaultRows')->willReturn(25);
    $this->store->method('enabled')->willReturn(true);
    $this->store->method('count')->willReturn(3);
    $this->store->method('list')->willReturnCallback(function (RrdCheckFilters $filters): RrdCheckPage {
        $this->listed[] = $filters;
        return new RrdCheckPage([
            new RrdCheckProblem(7, 'Router <b>', null, 'RRDfile is not writable - /rra/<x>.rrd', '2026-10-07 10:00:00'),
        ], 30, $filters);
    });
    $this->store->method('purge')->willReturnCallback(function (int $actorId): int {
        if ($this->purgeFails) {
            throw new \RuntimeException('lock wait timeout');
        }
        $this->purged[] = $actorId;
        return 3;
    });
    $container->set(RrdCheckStore::class, $this->store);
    $this->preferences = $this->createMock(RrdCheckPreferences::class);
    $this->preferences->method('save')->willReturnCallback(function (array $filters): void {
        $this->saved[] = $filters;
    });
    $container->set(RrdCheckPreferences::class, $this->preferences);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    $paths = ['/utilities/rrd-check?filter[]=x', '/utilities/rrd-check/purge', '/utilities/rrd-check/legacy?action=purge'];
    $this->actor = null;
    foreach ($paths as $path) {
        expect(get($path)->getStatusCode())->toBe(401, $path);
    }
    $this->actor = new Actor(42, 'operator');
    $this->denied = true;
    foreach ($paths as $path) {
        expect(get($path)->getStatusCode())->toBe(403, $path);
    }
    expect(post([])->getStatusCode())->toBe(403)
        ->and($this->listed)->toBe([])
        ->and($this->purged)->toBe([]);
});

test('list escapes stored text and keeps the filters', function (): void {
    $response = get('/utilities/rrd-check?filter=router&age=86400&rows=10&sort_column=message&sort_direction=DESC');
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    $html = (string) $response->getContent();
    expect($html)->toContain('Router &lt;b&gt;')
        ->toContain('/rra/&lt;x&gt;.rrd')
        ->toContain('<td>Deleted</td>')
        ->toContain('<option value="86400" selected>')
        ->toContain('<option value="10" selected>')
        ->toContain('class="filterTable"')
        ->toContain('class="cactiTable"')
        ->toContain('rel="next"');
    $filters = $this->listed[0];
    expect([$filters->filter, $filters->age, $filters->rows, $filters->sortColumn, $filters->sortDirection])->toBe(['router', 86400, 10, 'message', 'DESC'])
        ->and($this->saved)->toBe([['filter' => 'router', 'rows' => '10', 'page' => '1', 'sort_column' => 'message', 'sort_direction' => 'DESC', 'age' => '86400']]);
});

test('invalid filters are rejected', function (): void {
    foreach (['age=60', 'sort_column=rc.message', 'sort_direction=sideways', 'rows=0', 'page=0', 'filter[]=x', 'clear=2', 'unknown=1'] as $query) {
        expect(get('/utilities/rrd-check?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->listed)->toBe([]);
});

test('plain visit uses saved filters and clear resets them', function (): void {
    $this->preferences->expects($this->once())->method('load')->willReturn(['filter' => 'saved', 'age' => '14400']);
    expect(get('/utilities/rrd-check')->getStatusCode())->toBe(200)
        ->and([$this->listed[0]->filter, $this->listed[0]->age])->toBe(['saved', 14400])
        ->and($this->saved)->toBe([])
        ->and(get('/utilities/rrd-check?clear=1')->getStatusCode())->toBe(200)
        ->and([$this->listed[1]->filter, $this->listed[1]->age])->toBe(['', 0])
        ->and($this->saved[0]['filter'])->toBe('');
});

test('purge needs a post with a valid token', function (): void {
    $confirmation = get('/utilities/rrd-check/purge');
    expect($confirmation->getStatusCode())->toBe(200)
        ->and((string) $confirmation->getContent())->toContain('delete all 3 recorded')
        ->and((string) $confirmation->getContent())->toContain('name="rrd_check_purge[_token]"')
        ->and(post([])->getStatusCode())->toBe(422)
        ->and(post(['_token' => 'csrf-token'], 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and(post(['_token' => 'csrf-token', 'extra' => '1'])->getStatusCode())->toBe(422)
        ->and($this->purged)->toBe([]);

    $response = post(['_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe('/utilities/rrd-check?purged=1')
        ->and($this->purged)->toBe([42]);
});

test('purge failure is reported as uncertain', function (): void {
    $this->purgeFails = true;
    $response = post(['_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->toContain('Purge outcome is uncertain')
        ->and((string) $response->getContent())->not->toContain('lock wait timeout');
});

test('legacy entry navigates and never purges', function (): void {
    expect($this->kernel->handle(Request::create('/utilities/rrd-check/legacy', 'POST', ['action' => 'purge']))->getStatusCode())->toBe(409)
        ->and(get('/utilities/rrd-check/legacy?action=purge&header=false')->headers->get('Location'))->toBe('/utilities/rrd-check/purge')
        ->and(get('/utilities/rrd-check/legacy?header=false&clear=1')->headers->get('Location'))->toBe('/utilities/rrd-check?clear=1')
        ->and(get('/utilities/rrd-check/legacy')->headers->get('Location'))->toBe('/utilities/rrd-check');
    $location = (string) get('/utilities/rrd-check/legacy?header=false&filter=disk&age=43200&rows=-1')->headers->get('Location');
    expect($location)->toContain('filter=disk')
        ->toContain('age=43200');
    foreach (['action=delete', 'action[]=purge', 'clear=2', 'age=5'] as $query) {
        expect(get('/utilities/rrd-check/legacy?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->purged)->toBe([]);
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, string> $fields */
function post(array $fields, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create('/utilities/rrd-check/purge', 'POST', $fields === [] ? [] : ['rrd_check_purge' => $fields], server: ['HTTP_ORIGIN' => $origin]));
}
