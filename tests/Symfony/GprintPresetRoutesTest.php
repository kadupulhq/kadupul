<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GprintPresetRoutes;

use Kadupul\Graphing\Application\Port\GprintPresetAccess;
use Kadupul\Graphing\Application\Port\GprintPresetPreferences;
use Kadupul\Graphing\Application\Port\GprintPresetStore;
use Kadupul\Graphing\Application\Query\GprintPresetAccessDenied;
use Kadupul\Graphing\Domain\GprintPreset;
use Kadupul\Graphing\Domain\GprintPresetFilters;
use Kadupul\Graphing\Domain\GprintPresetPage;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->savedPreferences = [];
    $this->denied = false;
    $this->listed = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn($actor);
    $container->set(ConsoleAccess::class, $console);
    $this->access = $this->createMock(GprintPresetAccess::class);
    $this->access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new GprintPresetAccessDenied(false) : $actor);
    $container->set(GprintPresetAccess::class, $this->access);
    $this->store = $this->createMock(GprintPresetStore::class);
    $this->store->method('defaultRows')->willReturn(25);
    $this->store->method('defaultHasGraphs')->willReturn(false);
    $this->store->method('list')->willReturnCallback(fn(GprintPresetFilters $filters): GprintPresetPage => new GprintPresetPage($this->listed, count($this->listed), $filters));
    $container->set(GprintPresetStore::class, $this->store);
    $this->preferences = $this->createMock(GprintPresetPreferences::class);
    $this->preferences->method('save')->willReturnCallback(function (array $filters): void {
        $this->savedPreferences[] = $filters;
    });
    $container->set(GprintPresetPreferences::class, $this->preferences);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('legacy redirect does not load the preset page', function (): void {
    $this->store->expects($this->never())->method('list');
    $this->preferences->expects($this->never())->method('load');
    foreach (['/graphing/gprint-presets/legacy', '/graphing/gprint-presets/legacy?filter=cpu'] as $url) {
        expect(get($url)->getStatusCode())->toBe(302);
    }
});

test('legacy menu visit keeps saved filters and clear resets them', function (): void {
    $this->store->expects($this->never())->method('save');
    $this->store->expects($this->never())->method('delete');
    $response = get('/graphing/gprint-presets/legacy');
    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe('/graphing/gprint-presets')
        ->and(get('/graphing/gprint-presets/legacy?clear=1&header=false')->headers->get('Location'))->toBe('/graphing/gprint-presets?reset=1')
        ->and(get('/graphing/gprint-presets/legacy?action=edit')->headers->get('Location'))->toBe('/graphing/gprint-presets/new')
        ->and(get('/graphing/gprint-presets/legacy?action=edit&id=12&header=false')->headers->get('Location'))->toBe('/graphing/gprint-presets/12/edit');
    $location = get('/graphing/gprint-presets/legacy?filter=cpu&has_graphs=true&header=false')->headers->get('Location');
    expect($location)->toContain('filter=cpu')
        ->toContain('has_graphs=true');

    $this->preferences->expects($this->once())->method('load')->willReturn(['filter' => 'saved', 'rows' => '10']);
    $html = (string) get('/graphing/gprint-presets')->getContent();
    expect($this->savedPreferences)->toBe([])
        ->and($html)->toContain('value="saved"')
        ->toContain('<option value="10" selected>');
});

test('legacy forms and actions never mutate', function (): void {
    $this->store->expects($this->never())->method('save');
    $this->store->expects($this->never())->method('delete');
    $request = Request::create('/graphing/gprint-presets/legacy', 'POST', ['action' => 'actions', 'drp_action' => '1', 'selected_items' => serialize([1])]);
    expect($this->kernel->handle($request)->getStatusCode())->toBe(409);
    foreach (['actions', 'save'] as $action) {
        expect(get('/graphing/gprint-presets/legacy?action=' . $action)->getStatusCode())->toBe(405);
    }
    foreach (['action=remove', 'action[]=edit', 'action=edit&id=../1', 'clear=2', 'rows=0'] as $query) {
        expect(get('/graphing/gprint-presets/legacy?' . $query)->getStatusCode())->toBe(400, $query);
    }
});

test('explicit filters are saved on the primary collector', function (): void {
    $response = get('/graphing/gprint-presets?filter=cpu&rows=10&has_graphs=true');
    expect($response->getStatusCode())->toBe(200)
        ->and($this->savedPreferences)->toBe([['filter' => 'cpu', 'rows' => '10', 'page' => 1, 'sort_column' => 'name', 'sort_direction' => 'ASC', 'has_graphs' => 'true']])
        ->and((string) $response->getContent())->toContain('<option value="10" selected>')
        ->and(get('/graphing/gprint-presets?named=true')->getStatusCode())->toBe(400);
});

test('array valued query flags are rejected without a server error', function (): void {
    $this->store->method('find')->willReturn(new GprintPreset(3, 'Preset', '%s', 'hash'));
    expect(get('/graphing/gprint-presets/3/edit?saved[]=1')->getStatusCode())->toBe(200)
        ->and(get('/graphing/gprint-presets?saved[]=1')->getStatusCode())->toBe(400);
});

test('denied access stops before reading the store', function (): void {
    $this->denied = true;
    $this->store->expects($this->never())->method('findMany');
    $this->store->expects($this->never())->method('find');
    $this->preferences->expects($this->never())->method('load');
    foreach (['/graphing/gprint-presets', '/graphing/gprint-presets/new', '/graphing/gprint-presets/3/edit', '/graphing/gprint-presets/actions/delete?ids[]=3', '/graphing/gprint-presets/legacy'] as $path) {
        expect(get($path)->getStatusCode())->toBe(403, $path);
    }
});

test('list offers only deletable rows within the selection limit', function (): void {
    $this->listed = array_map(static fn(int $id): GprintPreset => new GprintPreset($id, 'Preset ' . $id, '%s', 'hash', $id === 2 ? 1 : 0, $id === 3 ? 1 : 0), range(1, 150));
    $document = new \DOMDocument();
    expect(@$document->loadHTML((string) get('/graphing/gprint-presets?rows=5000')->getContent()))->toBeTrue();
    $xpath = new \DOMXPath($document);
    expect($xpath->query('//input[@name="ids[]" and not(@disabled)]')->length)->toBe(98);
    foreach ([2, 3, 101, 150] as $id) {
        expect($xpath->query('//input[@name="ids[]" and @value="' . $id . '" and @disabled]')->length)->toBe(1);
    }
    expect($xpath->query('//form[@aria-describedby="gprint-selection-help"]')->length)->toBe(1)
        ->and($xpath->query('//tbody/tr')->length)->toBe(150);
});

test('delete refuses oversized and in use selections and deletes the confirmed one', function (): void {
    $oversized = implode('&', array_map(static fn(int $id): string => 'ids[]=' . $id, range(1, GprintPresetStore::MAX_DELETE_SELECTION + 1)));
    expect(get('/graphing/gprint-presets/actions/delete?' . $oversized)->getStatusCode())->toBe(400);

    $free = new GprintPreset(1, 'Free <b>', '%s', 'hash');
    $used = new GprintPreset(2, 'Used', '%s', 'hash', 1);
    $this->store->method('findMany')->willReturnCallback(static fn(array $ids): array => array_values(array_filter([$free, $used], static fn(GprintPreset $preset): bool => in_array($preset->id, $ids, true))));
    $calls = [];
    $this->store->method('delete')->willReturnCallback(static function (...$arguments) use (&$calls): void {
        $calls[] = $arguments;
    });

    $confirmation = get('/graphing/gprint-presets/actions/delete?ids[]=1&ids[]=2');
    expect($confirmation->getStatusCode())->toBe(200)
        ->and((string) $confirmation->getContent())->toContain('Free &lt;b&gt;')
        ->and((string) $confirmation->getContent())->toContain('cannot be deleted')
        ->and(post('/graphing/gprint-presets/actions/delete?ids[]=1&ids[]=2', '[1,2]', [1 => $free->revision, 2 => $used->revision])->getStatusCode())->toBe(422)
        ->and(post('/graphing/gprint-presets/actions/delete?ids[]=1', '{"0":1}', [1 => $free->revision])->getStatusCode())->toBe(422)
        ->and($calls)->toBe([]);

    $response = post('/graphing/gprint-presets/actions/delete?ids[]=1&filter=cpu', '[1]', [1 => $free->revision]);
    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and((string) $response->headers->get('Location'))->toContain('deleted=1')
        ->and((string) $response->headers->get('Location'))->toContain('filter=cpu')
        ->and($calls)->toBe([[42, [1], [1 => $free->revision]]]);
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<int, string> $revisions */
function post(string $uri, string $selection, array $revisions): Response
{
    $data = ['selection' => $selection, 'revisions' => json_encode($revisions, JSON_THROW_ON_ERROR), '_token' => 'csrf-token'];
    return test()->kernel->handle(Request::create($uri, 'POST', ['gprint_preset_delete' => $data], server: ['HTTP_ORIGIN' => 'http://localhost']));
}
