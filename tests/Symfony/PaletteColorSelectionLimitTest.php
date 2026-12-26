<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PaletteColorSelectionLimit;

use Kadupul\Graphing\Domain\PaletteColor;
use Kadupul\Graphing\Domain\PaletteColorFilters;
use Kadupul\Graphing\Domain\PaletteColorPage;
use Kadupul\Kernel;

test('rendered page cannot submit an oversized selection', function (int $count, string $locale): void {
    $presets = array_map(static fn(int $id): PaletteColor => new PaletteColor($id, 'Color ' . $id, 'abc', false), range(1, $count));
    $filters = PaletteColorFilters::fromQuery(['rows' => '5000'], 25);
    $html = render([
        'page' => new PaletteColorPage($presets, $count, $filters),
        'filters' => $filters->query(), 'defaultRows' => 25, 'saved' => false, 'deleted' => false,
    ], $locale);
    $document = new \DOMDocument();
    expect(@$document->loadHTML($html))->toBeTrue();
    $xpath = new \DOMXPath($document);
    expect($xpath->query('//input[@name="ids[]" and not(@disabled)]')->length)->toBe(100)
        ->and($xpath->query('//input[@name="ids[]" and @disabled]')->length)->toBe($count - 100)
        ->and($document->textContent)->toContain($locale === 'fr' ? 'Sélectionnez au maximum 100 couleurs' : 'Select up to 100 colors')
        ->toContain($locale === 'fr' ? '100 lignes par page' : '100 rows per page')
        ->and($xpath->query('//form[@aria-describedby="palette-selection-help"]')->length)->toBe(1)
        ->and($xpath->query('//tbody/tr')->length)->toBe($count);
})->with('large pages');

test('protected rows remain disabled within the shared selection limit', function (): void {
    $filters = PaletteColorFilters::fromQuery(['rows' => '5000'], 25);
    $colors = array_map(static fn(int $id): PaletteColor => new PaletteColor($id, 'Color ' . $id, 'abc', $id === 1, $id === 2 ? 1 : 0), range(1, 101));
    $html = render(['page' => new PaletteColorPage($colors, 101, $filters), 'filters' => $filters->query(), 'defaultRows' => 25, 'deleted' => false], 'en');
    $document = new \DOMDocument();
    expect(@$document->loadHTML($html))->toBeTrue();
    $xpath = new \DOMXPath($document);
    expect($xpath->query('//input[@name="ids[]" and not(@disabled)]')->length)->toBe(98);
    foreach ([1, 2, 101] as $id) {
        expect($xpath->query('//input[@name="ids[]" and @value="' . $id . '" and @disabled]')->length)->toBe(1);
    }
});

/** @param array<string, mixed> $context */
function render(array $context, string $locale): string
{
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->get('translator')->setLocale($locale);

        return $container->get('twig')->render('graphing/palette_colors.html.twig', $context);
    } finally {
        $kernel->shutdown();
    }
}

dataset('large pages', function (): array {
    return [[101, 'en'], [5000, 'en'], [101, 'fr'], [5000, 'fr']];
});
