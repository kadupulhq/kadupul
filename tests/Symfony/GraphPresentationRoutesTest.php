<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphPresentationRoutes;

use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\GraphPresentation;
use Kadupul\Navigation\Contract\GraphPresentationView;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

pest()->extend(\Kadupul\Tests\CatalogRouteFixture::class);

beforeEach(function (): void {
    $container = $this->bootCatalog();
    $details = $this->createMock(GraphPresentation::class);
    $details->method('read')->willReturnCallback(function (GraphPresentationView $view, ListFilters $filters, int $id): CatalogPage {
        $this->reads[] = [$view, $filters, $id];
        if ($this->outcome === 'missing') {
            throw new CatalogParentNotFound();
        }
        if ($this->outcome === 'failure') {
            throw new \RuntimeException('private credentials');
        }
        if ($this->outcome === 'values') {
            return new CatalogPage([
                ['id' => '7:right_axis', 'name' => 'right_axis', 'definition_id' => 7, 'value' => null, 'override_flag' => null],
                ['id' => '7:right_axis_label', 'name' => 'right_axis_label', 'definition_id' => 7, 'value' => '', 'override_flag' => ''],
                ['id' => '7:right_axis_format', 'name' => 'right_axis_format', 'definition_id' => 7, 'value' => '0', 'override_flag' => 'on'],
            ], '0');
        }
        $record = array_fill_keys(array_keys($view->columns()), '<img src=x onerror=alert(1)>');
        $record['id'] = 7;
        $record['name'] = array_key_first($view->fields());
        $record['value'] = 'stored <b>name</b>';
        return new CatalogPage($this->outcome === 'empty' ? [] : array_fill(0, $filters->rows + 1, $record), '0');
    });
    $container->set(GraphPresentation::class, $details);
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/monitor/']);
    $container->set(LegacyConfiguration::class, $configuration);
    $container->set(\Kadupul\Navigation\Application\Port\ListPageSize::class, pageSize());
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

function views(): iterable
{
    foreach (GraphPresentationView::cases() as $view) {
        yield $view->value => [$view, '/graph-presentation/' . $view->value . '/4'];
    }
}

test('every view renders escaped metadata native filters and legacy editor', function (GraphPresentationView $view, string $path): void {
    $response = $this->kernel->handle(Request::create($path . '?filter=test&rows=10&page=2&sort_direction=DESC'));
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent());
    $html = (string) $response->getContent();
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($html)->toContain('stored &lt;b&gt;name&lt;/b&gt;')
        ->not->toContain('<img src=x')
        ->toContain(': 0 (4)')
        ->and($this->grants)->toBe([...$view->requiredScreens(), ...$view->requiredScreens()])
        ->and($this->reads[0][2])->toBe(4);
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML($html))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($xpath->query('//main[@id="graph-presentation"]')->length)->toBe(1)
        ->and($xpath->query('//main//tbody/tr')->length)->toBe(10)
        ->and($xpath->query('//main//th[@scope="col"]')->length)->toBe(count($view->columns()))
        ->and($xpath->query('//main//script | //main//*[@onclick] | //main//form[@method="post"]')->length)->toBe(0);
    $next = $xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href');
    foreach (['filter=test', 'rows=10', 'page=3', 'sort_direction=DESC'] as $part) {
        expect($next)->toContain($part);
    }
    expect($html)->toContain('/monitor/' . $view->parentScreen()->legacyScript() . '?' . htmlspecialchars(http_build_query($view->parentScreen()->editQuery(4)), ENT_QUOTES))
        ->and($this->kernel->handle(Request::create($path, 'HEAD'))->getStatusCode())->toBe(200);
    $count = count($this->reads);
    expect($this->kernel->handle(Request::create($path, 'POST'))->getStatusCode())->toBe(405)
        ->and($this->reads)->toHaveCount($count);
})->with(views(...));

test('every required grant precedes validation and reads', function (GraphPresentationView $view, string $path): void {
    $this->anonymous = true;
    expect($this->kernel->handle(Request::create($path . '?filter[]=bad'))->getStatusCode())->toBe(401);
    $this->anonymous = false;
    foreach ($view->requiredScreens() as $screen) {
        $this->denied = $screen;
        expect($this->kernel->handle(Request::create($path . '?filter[]=bad'))->getStatusCode())->toBe(403);
    }
    expect($this->reads)->toBe([]);
})->with(views(...));

test('missing failed and empty reads remain distinct', function (GraphPresentationView $view, string $path): void {
    foreach (['missing' => 404, 'failure' => 502, 'empty' => 200] as $outcome => $status) {
        $this->outcome = $outcome;
        $response = $this->kernel->handle(Request::create($path));
        expect($response->getStatusCode())->toBe($status)
            ->and((string) $response->getContent())->not->toContain('private credentials');
    }
})->with(views(...));

test('malformed filters and template ranges are rejected before reading', function (): void {
    foreach (\Kadupul\Tests\CatalogRouteFixture::invalidQueries() as $query) {
        expect($this->kernel->handle(Request::create('/graph-presentation/graph-scaling/4?' . $query))->getStatusCode())->toBe(400, $query);
    }
    expect($this->kernel->handle(Request::create('/graph-presentation/graph-scaling/16777216'))->getStatusCode())->toBe(400)
        ->and($this->kernel->handle(Request::create('/graph-presentation/aggregate-scaling/4294967296'))->getStatusCode())->toBe(400)
        ->and($this->reads)->toBe([])
        ->and($this->kernel->handle(Request::create('/graph-presentation/graph-scaling/4?filter=' . rawurlencode(str_repeat('é', 255))))->getStatusCode())->toBe(200);
});

test('locale selection and subdirectory routes', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->preferences->exec("INSERT INTO settings VALUES ('i18n_language_support','1'), ('i18n_auto_detection','0'), ('i18n_default_language','en')");
    $preference = $this->createStub(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn('fr-CA');
    $container->set(LocalePreference::class, $preference);
    foreach (views() as [$view, $path]) {
        $response = $this->kernel->handle(Request::create('https://localhost/monitor/app.php' . $path, cookies: ['Cacti' => 'fixture'], server: [
            'SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/srv/monitor/app.php', 'PHP_SELF' => '/monitor/app.php' . $path,
        ]));
        expect($response->getStatusCode())->toBe(200)
            ->and((string) $response->getContent())->toContain('<html lang="fr-CA">')
            ->and((string) $response->getContent())->toContain('/monitor/app.php' . $path . '?')
            ->and((string) $response->getContent())->toContain('Modification, actions et filtres avancés')
            ->and((string) $response->getContent())->toContain('Les valeurs par défaut, l’héritage et la sortie RRDtool ne sont pas calculés')
            ->and((string) $response->getContent())->toContain('Paramètres ');
    }
});

test('missing console identity precedes admission and reads', function (): void {
    $this->consoleAnonymous = true;
    expect($this->kernel->handle(Request::create('/graph-presentation/graph-scaling/4?filter[]=bad'))->getStatusCode())->toBe(401)
        ->and($this->grants)->toBe([])
        ->and($this->reads)->toBe([]);
});

test('actual owner widths and strict identity grammar apply to all views', function (): void {
    foreach (GraphPresentationView::cases() as $view) {
        $path = '/graph-presentation/' . $view->value . '/';
        $before = count($this->reads);
        foreach (['0', '04', '-1', '1e3'] as $invalid) {
            expect($this->kernel->handle(Request::create($path . $invalid))->getStatusCode())->toBe(404);
        }
        expect($this->kernel->handle(Request::create($path . ($view->maximumId() + 1)))->getStatusCode())->toBe(400)
            ->and($this->reads)->toHaveCount($before)
            ->and($this->kernel->handle(Request::create($path . $view->maximumId()))->getStatusCode())->toBe(200)
            ->and($this->reads[$before][2])->toBe($view->maximumId());
    }
});

test('every graph presentation view is reachable from its existing catalog', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $catalog = $this->createStub(\Kadupul\Navigation\Contract\AdministrationCatalog::class);
    $catalog->method('supports')->willReturn(true);
    $catalog->method('read')->willReturnCallback(static function (ListScreen $screen, ListFilters $filters): array {
        $row = array_fill_keys(array_keys($screen->columns()), '');
        $row['id'] = 4;
        $row['name'] = 'Example';
        return [$row];
    });
    $access = $container->get(AdministrationListAccess::class);
    $container->set(
        \Kadupul\Navigation\Application\Query\ViewAdministrationList::class,
        new \Kadupul\Navigation\Application\Query\ViewAdministrationList([$catalog], $access, pageSize(), $this->createStub(\Kadupul\Navigation\Application\Port\ListPreferences::class))
    );
    foreach (GraphPresentationView::cases() as $view) {
        $path = str_replace('app.php', '', $view->parentScreen()->path());
        $response = $this->kernel->handle(Request::create($path));
        expect($response->getStatusCode())->toBe(200);
        $dom = new \DOMDocument();
        expect(@$dom->loadHTML((string) $response->getContent()))->toBeTrue();
        $links = (new \DOMXPath($dom))->query('//a[contains(@href, "/graph-presentation/' . $view->value . '/4")]');
        expect($links->length)->toBe(1, $view->value);
    }
});

test('stored null empty and zero remain distinct in the rendered cells', function (): void {
    $this->outcome = 'values';
    $response = $this->kernel->handle(Request::create('/graph-presentation/graph-axes/4'));
    expect($response->getStatusCode())->toBe(200);
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) $response->getContent()))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    foreach ([3 => ['Not set', 'Empty', '0'], 4 => ['Not set', 'Empty', 'on']] as $column => $expected) {
        $cells = $xpath->query('//main//tbody/tr/td[' . $column . ']');
        expect(array_map(static fn(\DOMNode $cell): string => trim($cell->textContent), iterator_to_array($cells)))->toBe($expected);
    }
});

function pageSize(): \Kadupul\Navigation\Application\Port\ListPageSize
{
    $pageSize = test()->createStub(\Kadupul\Navigation\Application\Port\ListPageSize::class);
    $pageSize->method('defaultRows')->willReturn(30);
    return $pageSize;
}
