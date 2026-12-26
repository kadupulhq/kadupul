<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\BoostGraphCacheKey;

use InvalidArgumentException;
use Kadupul\Graphing\Domain\BoostGraphCacheKey;

/** @return array<string, string> */
function viewer(array $override = []): array
{
    return $override + [
        'theme' => 'modern', 'selected_theme' => 'modern', 'color_mode' => '', 'fonts' => str_repeat('a', 64),
        'date_format' => '1', 'datechar' => '1', 'php_tz' => 'UTC', 'tz' => '', 'lang' => '',
        'locale' => '', 'country' => '',
    ];
}

/** The key as lib/boost.php built it before the move. */
function legacyKey(array $viewer, array $graph): string
{
    $parts = ['theme' => $viewer['theme'], 'color_mode' => $viewer['color_mode'], 'fonts' => $viewer['fonts'],
        'date_format' => $viewer['date_format'], 'datechar' => $viewer['datechar'], 'php_tz' => $viewer['php_tz'],
        'tz' => $viewer['tz'], 'lang' => $viewer['lang'], 'locale' => $viewer['locale'], 'country' => $viewer['country'],
        'graph_start' => (string) ($graph['graph_start'] ?? ''), 'graph_end' => (string) ($graph['graph_end'] ?? '')];
    foreach (['graph_width', 'graph_height', 'graph_nolegend'] as $field) {
        $parts[$field] = [array_key_exists($field, $graph), $graph[$field] ?? null];
    }
    $parts['graphv'] = isset($graph['graphv']) ? 'on' : '';
    $parts['image_format'] = (string) ($graph['image_format'] ?? '');

    return hash('sha256', serialize($parts));
}

dataset('cases', function (): iterable {
    yield 'defaults' => [viewer(), []];
    yield 'sized' => [viewer(), ['graph_width' => '600px', 'graph_height' => 150]];
    yield 'false nolegend' => [viewer(), ['graph_nolegend' => false]];
    yield 'window' => [viewer(['color_mode' => 'dark']), ['graph_start' => -3600, 'graph_end' => 1790510400, 'graphv' => true, 'image_format' => 'png']];
    yield 'locale and zone' => [viewer(['php_tz' => 'Asia/Tokyo', 'tz' => 'GMT-9', 'lang' => 'C', 'locale' => 'de-DE', 'country' => 'de']), []];
    yield 'non UTF-8 font fingerprint' => [viewer(['fonts' => "Sans\xff"]), []];
});

test('matches legacy key', function (array $viewer, array $graph): void {
    $key = BoostGraphCacheKey::fromGraphRequest(7, 1, 0, $graph, $viewer);

    expect($key->renderKey())->toBe(legacyKey($viewer, $graph))
        ->and($key->renderKey())->toMatch('/^[0-9a-f]{64}$/');
})->with('cases');

test('every viewer input changes the key', function (): void {
    $base = BoostGraphCacheKey::fromGraphRequest(7, 1, 0, [], viewer())->renderKey();
    foreach (['theme' => 'dark', 'color_mode' => 'dark', 'fonts' => 'b', 'date_format' => '3', 'datechar' => '0',
        'php_tz' => 'Europe/Berlin', 'tz' => 'GMT+3', 'lang' => 'fr', 'locale' => 'fr-FR', 'country' => 'fr'] as $name => $value) {
        expect(BoostGraphCacheKey::fromGraphRequest(7, 1, 0, [], viewer([$name => $value]))->renderKey())->not->toBe($base, $name);
    }
});

test('missing viewer input is rejected', function (): void {
    $viewer = viewer();
    unset($viewer['locale']);

    $this->expectException(InvalidArgumentException::class);
    BoostGraphCacheKey::fromGraphRequest(7, 1, 0, [], $viewer);
});

test('rejects negative ids', function (int $graph, int $rra, int $timespan): void {
    $this->expectException(InvalidArgumentException::class);
    BoostGraphCacheKey::fromGraphRequest($graph, $rra, $timespan, [], viewer());
})->with('negative ids');

dataset('negative ids', function (): iterable {
    yield 'graph' => [-1, 1, 0];
    yield 'rra' => [7, -1, 0];
    yield 'timespan' => [7, 0, -1];
});

test('file name keeps the legacy layout', function (): void {
    $sized = BoostGraphCacheKey::fromGraphRequest(7, 1, 3600, ['graph_height' => '150px', 'graph_width' => '1/../x'], viewer());
    expect($sized->fileName('/c'))->toBe('/c/modern_lgi_7_rrai_1_height_150_width_1_rk_' . $sized->renderKey() . '.png');

    $thumb = BoostGraphCacheKey::fromGraphRequest(7, 0, 3600, ['graph_nolegend' => false], viewer());
    expect($thumb->fileName('/c'))->toBe('/c/modern_lgi_7_rrai_0_tsi_3600_rk_' . $thumb->renderKey() . '_thumb.png');
});

test('file name stays inside cache directory', function (): void {
    $key = BoostGraphCacheKey::fromGraphRequest(7, 1, 0, ['graph_height' => '../../etc', 'graph_width' => '/x'], viewer());
    $path = $key->fileName('/var/cache/boost');

    expect(dirname($path))->toBe('/var/cache/boost')
        ->and(basename($path))->not->toContain('..')
        ->and(basename($path))->not->toContain('/');
});

test('file name refuses a theme that could leave the directory', function (string $theme): void {
    $key = BoostGraphCacheKey::fromGraphRequest(7, 1, 0, [], viewer(['selected_theme' => $theme]));

    $this->expectException(InvalidArgumentException::class);
    $key->fileName('/c');
})->with('hostile themes');

dataset('hostile themes', function (): iterable {
    yield 'traversal' => ['../x'];
    yield 'separator' => ['a/b'];
    yield 'empty' => [''];
});

test('file name refuses an empty or nul directory', function (): void {
    $key = BoostGraphCacheKey::fromGraphRequest(7, 1, 0, [], viewer());
    foreach (['', "/c\0x"] as $directory) {
        expect(fn() => $key->fileName($directory))->toThrow(InvalidArgumentException::class, message: 'accepted ' . json_encode($directory));
    }
});
