<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\FilteredDeleteActionRoutes;

use Kadupul\Graphing\Application\Port\GprintPresetAccess;
use Kadupul\Graphing\Application\Port\GprintPresetStore;
use Kadupul\Graphing\Application\Port\PaletteColorAccess;
use Kadupul\Graphing\Application\Port\PaletteColorStore;
use Kadupul\Graphing\Application\Query\GprintPresetAccessDenied;
use Kadupul\Graphing\Application\Query\PaletteColorAccessDenied;
use Kadupul\Graphing\Domain\GprintPreset;
use Kadupul\Graphing\Domain\PaletteColor;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// The GPRINT Preset and Color list's confirm-then-delete pages.

beforeEach(function (): void {
    $this->actor = null;
    $this->authorization = 'none';
    $this->readFails = false;
    $this->reads = 0;
    $this->deletes = [];
    $this->deleteError = null;
    $this->readError = null;
    $this->authorizations = 0;
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);

    $gprint = new GprintPreset(3, 'Bits <b>', 'text', 'hash', 0, 0);
    $used = new GprintPreset(7, 'In use', 'text', 'hash', 2, 0);
    $gprintAccess = $this->createMock(GprintPresetAccess::class);
    $gprintAccess->method('authorize')->willReturnCallback(fn(): Actor => authorize(new GprintPresetAccessDenied(false), new GprintPresetAccessDenied(true)));
    $gprintStore = $this->createMock(GprintPresetStore::class);
    $gprintStore->method('defaultRows')->willReturn(30);
    $gprintStore->method('defaultHasGraphs')->willReturn(false);
    $gprintStore->method('findMany')->willReturnCallback(fn(array $ids): array => read([3 => $gprint, 7 => $used], $ids));
    $gprintStore->method('delete')->willReturnCallback(fn(int $actor, array $ids, array $revisions) => delete($actor, $ids, $revisions));
    $container->set(GprintPresetAccess::class, $gprintAccess);
    $container->set(GprintPresetStore::class, $gprintStore);

    $color = new PaletteColor(3, 'Red <b>', 'ff0000', false);
    $usedColor = new PaletteColor(7, 'In use', '00ff00', false, 1);
    $paletteAccess = $this->createMock(PaletteColorAccess::class);
    $paletteAccess->method('authorize')->willReturnCallback(fn(): Actor => authorize(new PaletteColorAccessDenied(false), new PaletteColorAccessDenied(true)));
    $paletteStore = $this->createMock(PaletteColorStore::class);
    $paletteStore->method('defaultRows')->willReturn(30);
    $paletteStore->method('defaultHasGraphs')->willReturn(false);
    $paletteStore->method('findMany')->willReturnCallback(fn(array $ids): array => read([3 => $color, 7 => $usedColor], $ids));
    $paletteStore->method('delete')->willReturnCallback(fn(int $actor, array $ids, array $revisions = []) => delete($actor, $ids, $revisions));
    $container->set(PaletteColorAccess::class, $paletteAccess);
    $container->set(PaletteColorStore::class, $paletteStore);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

/** @return iterable<string, array{string, string, string, string, string}> path, form name, list path, 404 text, 'in use' text */
function features(): iterable
{
    yield 'GPRINT presets' => ['/graphing/gprint-presets/actions/delete', 'gprint_preset_delete', '/graphing/gprint-presets', 'One or more selected GPRINT Presets no longer exist.', 'GPRINT Presets in use by a graph or graph template cannot be deleted.'];
    yield 'colors' => ['/graphing/colors/actions/delete', 'palette_color_delete', '/graphing/colors', 'One or more selected Colors no longer exist.', 'Colors in use by a graph or graph template cannot be deleted.'];
}

dataset('feature forms', function (): array {
    return array_map(static fn(array $case): array => array_slice($case, 0, 2), iterator_to_array(features()));
});

dataset('feature lists', function (): array {
    return array_map(static fn(array $case): array => array_slice($case, 0, 3), iterator_to_array(features()));
});

test('anonymous and unauthorized requests stop before the store', function (string $path, string $form): void {
    $this->actor = null;
    expect(get($path . '?ids[]=3')->getStatusCode())->toBe(401)
        ->and(submit($path . '?ids[]=3', [$form => fields([3])])->getStatusCode())->toBe(401);
    $this->actor = new Actor(42, 'operator');
    foreach (['denied' => 403, 'unauthenticated' => 401] as $mode => $status) {
        $this->authorization = $mode;
        expect(get($path . '?ids[]=3')->getStatusCode())->toBe($status, $mode)
            ->and(submit($path . '?ids[]=3', [$form => fields([3])])->getStatusCode())->toBe($status, $mode);
    }
    expect($this->reads)->toBe(0)
        ->and($this->deletes)->toBe([]);
})->with('feature forms');

test('confirmation lists the selection and refuses malformed ones before reading', function (string $path, string $form, string $list, string $missing, string $inUse): void {
    $response = get($path . '?ids[]=7&ids[]=3&ids[]=7&rows=10');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $page = (string) $response->getContent();
    expect($page)->toContain('&lt;b&gt;')
        ->not->toContain('<b>')
        ->toContain('name="' . $form . '[selection]" value="[3,7]"')
        ->toContain($inUse)
        ->toContain($path . '?ids%5B0%5D=3&amp;ids%5B1%5D=7')
        ->toContain('rows=10');

    $reads = $this->reads;
    foreach (['', 'ids=3', 'ids[]=x', 'ids[]=0', 'ids[]=03', 'ids[]=-1', 'ids[]=3.0', 'ids[]=12345678901', 'ids[][]=3', 'ids[]=3&ids[]=',
        http_build_query(['ids' => array_map('strval', range(1, 101))])] as $query) {
        expect(get($path . '?' . $query)->getStatusCode())->toBe(400, $query)
            ->and(submit($path . '?' . $query, [$form => fields([3])])->getStatusCode())->toBe(400, $query);
    }
    expect($this->reads)->toBe($reads);
    $absent = get($path . '?ids[]=3&ids[]=9');
    expect($absent->getStatusCode())->toBe(404)
        ->and($absent->getContent())->toBe($missing);
    $this->readFails = true;
    expect(get($path . '?ids[]=3')->getStatusCode())->toBe(502);
    $this->authorization = 'fails';
    expect(get($path . '?ids[]=3')->getStatusCode())->toBe(502)
        ->and($this->deletes)->toBe([]);
})->with(features(...));

test('access revoked while the selection is read is a denial', function (string $path, string $form): void {
    $gprint = $form === 'gprint_preset_delete';
    $this->readError = $gprint ? new GprintPresetAccessDenied(false) : new PaletteColorAccessDenied(false);
    expect(get($path . '?ids[]=3')->getStatusCode())->toBe(403);
    $this->readError = $gprint ? new GprintPresetAccessDenied(true) : new PaletteColorAccessDenied(true);
    expect(get($path . '?ids[]=3')->getStatusCode())->toBe(401);
    $this->readError = new \InvalidArgumentException('rejected');
    expect(get($path . '?ids[]=3')->getStatusCode())->toBe(400)
        ->and($this->deletes)->toBe([]);
})->with('feature forms');

test('deletes only from a post with the token selection and revisions', function (string $path, string $form, string $list): void {
    $uri = $path . '?ids[]=3&rows=10';
    $fields = fields([3]);
    foreach ([
        'missing token' => array_diff_key($fields, ['_token' => true]),
        'extra field' => $fields + ['extra' => '1'],
        'another selection' => ['selection' => '[4]'] + $fields,
        'malformed selection' => ['selection' => '['] + $fields,
        'malformed revisions' => ['revisions' => '['] + $fields,
        'too few revisions' => ['revisions' => '[]'] + $fields,
        'scalar revisions' => ['revisions' => '1'] + $fields,
    ] as $case => $body) {
        expect(submit($uri, [$form => $body])->getStatusCode())->toBe(422, $case);
    }
    expect(submit($uri, [$form => $fields], 'https://attacker.invalid')->getStatusCode())->toBe(422);
    // A row that is in use cannot be deleted, even with a valid form.
    expect(submit($path . '?ids[]=7', [$form => fields([7])])->getStatusCode())->toBe(422)
        ->and($this->deletes)->toBe([]);

    foreach ([
        [new \InvalidArgumentException('The row changed since you opened this form.'), 409, 'changed since'],
        [new \InvalidArgumentException('Not allowed.'), 422, 'Not allowed.'],
        [new \RuntimeException('database down'), 502, 'Delete outcome is uncertain.'],
    ] as [$error, $status, $text]) {
        $this->deleteError = $error;
        $refused = submit($uri, [$form => $fields]);
        expect($refused->getStatusCode())->toBe($status, $text)
            ->and((string) $refused->getContent())->toContain($text)
            ->and((string) $refused->getContent())->not->toContain('database down');
    }
    $gprint = $form === 'gprint_preset_delete';
    $this->deleteError = $gprint ? new GprintPresetAccessDenied(false) : new PaletteColorAccessDenied(false);
    expect(submit($uri, [$form => $fields])->getStatusCode())->toBe(403);
    $this->deleteError = $gprint ? new GprintPresetAccessDenied(true) : new PaletteColorAccessDenied(true);
    expect(submit($uri, [$form => $fields])->getStatusCode())->toBe(401);
    $this->deleteError = null;
    expect($this->deletes)->toBe([]);
    $this->authorizations = 0;

    $deleted = submit($uri, [$form => $fields]);
    expect($deleted->getStatusCode())->toBe(303);
    // The list's filters come back normalised, whatever subset the query carried.
    $location = (string) $deleted->headers->get('Location');
    expect($location)->toStartWith($list . '?deleted=1&filter=&rows=10&page=1&sort_column=name&sort_direction=ASC&has_graphs=false')
        ->and(substr($location, strlen($list . '?deleted=1&filter=&rows=10&page=1&sort_column=name&sort_direction=ASC&has_graphs=false')))->toBe($form === 'palette_color_delete' ? '&named=true' : '')
        ->and((string) $deleted->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->deletes)->toBe([[42, [3], [3 => 'revision']]]);
    // The Color use cases authorize again, as they did before the flow was shared.
    expect($this->authorizations)->toBe($gprint ? 1 : 3);
})->with('feature lists');

function authorize(\Throwable $denied, \Throwable $unauthenticated): Actor
{
    test()->authorizations++;
    return match (test()->authorization) {
        'denied' => throw $denied,
        'unauthenticated' => throw $unauthenticated,
        'fails' => throw new \RuntimeException('authorization backend down'),
        default => test()->actor ?? new Actor(42, 'operator'),
    };
}

/**
 * @param array<int, GprintPreset|PaletteColor> $rows
 * @param list<int> $ids
 * @return list<GprintPreset|PaletteColor>
 */
function read(array $rows, array $ids): array
{
    test()->reads++;
    if (test()->readError !== null) {
        throw test()->readError;
    }
    if (test()->readFails) {
        throw new \RuntimeException('database unavailable');
    }
    return array_values(array_intersect_key($rows, array_flip($ids)));
}

/**
 * @param list<int> $ids
 * @param array<int|string, mixed> $revisions
 */
function delete(int $actor, array $ids, array $revisions): void
{
    if (test()->deleteError !== null) {
        throw test()->deleteError;
    }
    test()->deletes = [...test()->deletes, [$actor, $ids, $revisions]];
}

/**
 * @param list<int> $ids
 * @return array<string, string>
 */
function fields(array $ids): array
{
    return ['selection' => json_encode($ids, JSON_THROW_ON_ERROR), 'revisions' => json_encode(array_fill_keys($ids, 'revision'), JSON_THROW_ON_ERROR), '_token' => 'csrf-token'];
}

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $body */
function submit(string $uri, array $body, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $body, server: ['HTTP_ORIGIN' => $origin]));
}
