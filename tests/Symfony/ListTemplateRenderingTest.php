<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\GraphDefinition\Domain\VdefListCriteria;
use Kadupul\Graphing\Domain\PaletteColor;
use Kadupul\Graphing\Domain\PaletteColorFilters;
use Kadupul\Graphing\Domain\PaletteColorPage;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;

/**
 * The list macros must not change what the palette and VDEF lists submit or
 * link to. Each case is compared with HTML captured from the templates before
 * they used templates/_list.html.twig. Class attributes are dropped before the
 * comparison because the macros add the legacy theme hooks.
 */
require_once __DIR__ . '/ListTemplateRenderingFixture.php';

pest()->extend(ListTemplateRenderingFixture::class);

dataset('cases', ListTemplateRenderingFixture::cases(...));

test('list region matches the pre macro rendering', function (string $name, string $template, \Closure $context): void {
    $actual = self::listRegion(self::render($template, $context()));
    $expected = file_get_contents(self::GOLDEN_DIR . '/' . $name . '.html');
    expect($expected)->toBeString();
    // libxml versions serialize equivalent attribute quotes differently.
    expect($actual)->toBe(self::listRegion($expected));
})->with('cases');

test('list markup carries legacy theme hooks', function (): void {
    $context = self::cases()['palette sorted by hex descending, page 2'][2];
    $document = new \DOMDocument();
    expect($document->loadHTML(self::render('graphing/palette_colors.html.twig', $context()), LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();
    $xpath = new \DOMXPath($document);
    expect($xpath->query('//form[contains(concat(" ", @class, " "), " filterTable ")]')->length)->toBe(1);
    expect($xpath->query('//table[contains(concat(" ", @class, " "), " cactiTable ")]')->length)->toBe(1);
    expect($xpath->query('//thead/tr[contains(concat(" ", @class, " "), " tableHeader ")]')->length)->toBe(1);
    expect($xpath->query('//th[contains(concat(" ", @class, " "), " sortable ")]')->length)->toBe(4);
    expect($xpath->query('//th[contains(concat(" ", @class, " "), " primarySort ")]//a[contains(@href, "sort_column=hex")]')->length)->toBe(1);
    expect($xpath->query('//nav[contains(concat(" ", @class, " "), " navBarNavigation ")]')->length)->toBe(1);
    expect($xpath->query('//nav//*[contains(concat(" ", @class, " "), " navBarNavigationPrevious ")]')->length)->toBe(1);
    expect($xpath->query('//td[contains(concat(" ", @class, " "), " checkbox ")]/input[@name="ids[]"]')->length)->toBe(2);
});

test('macros escape values and translate in the callers domain', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->get('translator')->setLocale('fr');
        $hostile = '"><script>x</script>';
        $html = $container->get('twig')->createTemplate(<<<'TWIG'
            {% import '_list.html.twig' as list %}
            <table><tr>{{ list.sort_header('graph_vdefs', {filter: value, sort_column: 'name', sort_direction: 'ASC'}, 'name', 'Next', 'graph_definition') }}</tr>
            <tr>{{ list.selection_cell(value, value, 'palette', 'row-' ~ value, true) }}</tr></table>
            {{ list.pagination('graph_vdefs', {filter: value}, 2, true, true, 'VDEF pages', 'Page %page% of %pages%', {'%page%': 2, '%pages%': 3}, 'graph_definition') }}
            TWIG)->render(['value' => $hostile]);
    } finally {
        $kernel->shutdown();
    }
    $document = new \DOMDocument();
    expect($document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();
    $xpath = new \DOMXPath($document);

    expect($xpath->query('//script')->length)->toBe(0);
    $sort = $xpath->query('//th[@class="sortable primarySort"]/a')->item(0);
    expect($sort->textContent)->toBe('Suivant');
    parse_str((string) parse_url($sort->getAttribute('href'), PHP_URL_QUERY), $query);
    expect($query)->toBe(['filter' => $hostile, 'sort_column' => 'name', 'sort_direction' => 'DESC']);
    $checkbox = $xpath->query('//td[@class="checkbox"]/input')->item(0);
    expect($checkbox->getAttribute('value'))->toBe($hostile);
    expect($checkbox->getAttribute('aria-label'))->toBe('Sélectionner ' . $hostile);
    expect($checkbox->hasAttribute('disabled'))->toBeTrue();
    $label = $xpath->query('//td[@class="checkbox"]/label')->item(0);
    expect($label->textContent)->toBe('Sélectionner');
    expect($label->getAttribute('for'))->toBe('row-' . $hostile);
    expect($checkbox->getAttribute('id'))->toBe('row-' . $hostile);
    expect(array_map(static fn(\DOMNode $node): string => $node->textContent, iterator_to_array($xpath->query('//nav[@class="navBarNavigation"]/*'))))->toBe(['Précédent', 'Page 2 sur 3', 'Suivant']);
    foreach (['prev' => '1', 'next' => '3'] as $rel => $target) {
        parse_str((string) parse_url($xpath->query('//a[@rel="' . $rel . '"]')->item(0)->getAttribute('href'), PHP_URL_QUERY), $query);
        expect($query)->toBe(['filter' => $hostile, 'page' => $target]);
    }
});
