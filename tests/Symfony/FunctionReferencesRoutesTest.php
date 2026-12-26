<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\FunctionReferencesRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\FunctionReferences;
use Kadupul\Navigation\Contract\FunctionReferenceView;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

beforeEach(function (): void {
    $this->denied = null;
    $this->anonymous = false;
    $this->functionDenied = false;
    $this->functionUnavailable = false;
    $this->functionAnonymous = false;
    $this->functionChecks = 0;
    $this->consoleAnonymous = false;
    $this->outcome = 'rows';
    $this->reads = [];
    $this->grants = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $console = $this->createStub(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->consoleAnonymous ? null : new Actor(42, 'operator'));
    $container->set(ConsoleAccess::class, $console);
    $this->preferences = new \PDO('sqlite::memory:');
    $this->preferences->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $this->preferences->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($this->preferences);
    $container->set(DatabaseConnection::class, $database);
    $access = $this->createMock(AdministrationListAccess::class);
    $access->method('authorize')->willReturnCallback(function (ListScreen $screen): void {
        $this->grants[] = $screen;
        if ($this->anonymous || $this->denied === $screen) {
            throw new AdministrationListDenied($this->anonymous);
        }
    });
    $container->set(AdministrationListAccess::class, $access);
    $functions = $this->createMock(\Kadupul\GraphDefinition\Contract\FunctionReadAccess::class);
    $functions->method('authorize')->willReturnCallback(function (): void {
        $this->functionChecks++;
        if ($this->functionUnavailable) {
            throw new \RuntimeException('private-function-backend');
        }
        if ($this->functionDenied) {
            throw new \Kadupul\GraphDefinition\Contract\FunctionReadDenied($this->functionAnonymous);
        }
    });
    $container->set(\Kadupul\GraphDefinition\Contract\FunctionReadAccess::class, $functions);

    $details = $this->createMock(FunctionReferences::class);
    $details->method('read')->willReturnCallback(function (FunctionReferenceView $view, ListFilters $filters, int $id): CatalogPage {
        $this->reads[] = [$view, $filters, $id];
        if ($this->outcome === 'missing') {
            throw new CatalogParentNotFound();
        }
        if ($this->outcome === 'failure') {
            throw new \RuntimeException('private credentials');
        }
        $record = array_fill_keys(array_keys($view->columns()), '<img src=x onerror=alert(1)>');
        $record['id'] = 7;
        $record['name'] = 'stored <b>name</b>';
        return new CatalogPage($this->outcome === 'empty' ? [] : array_fill(0, $filters->rows + 1, $record), '0');
    });
    $container->set(FunctionReferences::class, $details);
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
    foreach (FunctionReferenceView::cases() as $view) {
        yield $view->value => [$view, '/function-references/' . $view->value . '/4'];
    }
}

test('every view renders escaped metadata native filters and legacy editor', function (FunctionReferenceView $view, string $path): void {
    $response = $this->kernel->handle(Request::create($path . '?filter=test&rows=10&page=2&sort_direction=DESC'));
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent());
    $html = (string) $response->getContent();
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($html)->toContain('stored &lt;b&gt;name&lt;/b&gt;')
        ->not->toContain('<img src=x')
        ->toContain(': 0 (4)')
        ->and($this->grants)->toBe([...$view->requiredScreens(), ...$view->requiredScreens()])
        ->and($this->reads[0][2])->toBe(4)
        ->and($this->functionChecks)->toBe(2);
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML($html))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($xpath->query('//main[@id="function-references"]')->length)->toBe(1)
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

test('every required grant precedes validation and reads', function (FunctionReferenceView $view, string $path): void {
    $this->anonymous = true;
    expect($this->kernel->handle(Request::create($path . '?filter[]=bad'))->getStatusCode())->toBe(401);
    $this->anonymous = false;
    foreach ($view->requiredScreens() as $screen) {
        $this->denied = $screen;
        expect($this->kernel->handle(Request::create($path . '?filter[]=bad'))->getStatusCode())->toBe(403);
    }
    expect($this->reads)->toBe([]);
})->with(views(...));

test('missing failed and empty reads remain distinct', function (FunctionReferenceView $view, string $path): void {
    foreach (['missing' => 404, 'failure' => 502, 'empty' => 200] as $outcome => $status) {
        $this->outcome = $outcome;
        $response = $this->kernel->handle(Request::create($path));
        expect($response->getStatusCode())->toBe($status)
            ->and((string) $response->getContent())->not->toContain('private credentials');
    }
})->with(views(...));

test('malformed filters and template ranges are rejected before reading', function (): void {
    foreach (\Kadupul\Tests\CatalogRouteFixture::invalidQueries() as $query) {
        expect($this->kernel->handle(Request::create('/function-references/graph-template-cdefs/4?' . $query))->getStatusCode())->toBe(400, $query);
    }
    expect($this->kernel->handle(Request::create('/function-references/graph-template-cdefs/16777216'))->getStatusCode())->toBe(400)
        ->and($this->kernel->handle(Request::create('/function-references/data-template-cdefs/16777216'))->getStatusCode())->toBe(400)
        ->and($this->kernel->handle(Request::create('/function-references/aggregate-base-cdefs/4294967296'))->getStatusCode())->toBe(400)
        ->and($this->reads)->toBe([])
        ->and($this->kernel->handle(Request::create('/function-references/graph-template-cdefs/4?filter=' . rawurlencode(str_repeat('é', 255))))->getStatusCode())->toBe(200);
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
            ->and((string) $response->getContent())->toContain('Les expressions et remplacements d’agrégats ne sont pas évalués')
            ->and((string) $response->getContent())->toContain('références ' . (str_contains($view->value, 'vdefs') ? 'VDEF' : 'CDEF'));
    }
});

test('missing console identity precedes admission and reads', function (): void {
    $this->consoleAnonymous = true;
    expect($this->kernel->handle(Request::create('/function-references/data-template-cdefs/4?filter[]=bad'))->getStatusCode())->toBe(401)
        ->and($this->grants)->toBe([])
        ->and($this->reads)->toBe([]);
});

test('actual owner widths and strict identity grammar apply to all views', function (): void {
    foreach (FunctionReferenceView::cases() as $view) {
        $path = '/function-references/' . $view->value . '/';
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

test('every function reference view is reachable from its existing catalog', function (): void {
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
    foreach (FunctionReferenceView::cases() as $view) {
        $path = str_replace('app.php', '', $view->parentScreen()->path());
        $response = $this->kernel->handle(Request::create($path));
        expect($response->getStatusCode())->toBe(200);
        $dom = new \DOMDocument();
        expect(@$dom->loadHTML((string) $response->getContent()))->toBeTrue();
        $links = (new \DOMXPath($dom))->query('//a[contains(@href, "/function-references/' . $view->value . '/4")]');
        expect($links->length)->toBe(1, $view->value);
    }
});

test('function access is required before validation and reads', function (): void {
    $this->functionDenied = true;
    foreach (FunctionReferenceView::cases() as $view) {
        expect($this->kernel->handle(Request::create('/function-references/' . $view->value . '/4?filter[]=bad'))->getStatusCode())->toBe(403);
    }
    expect($this->reads)->toBe([]);
    $this->functionAnonymous = true;
    expect($this->kernel->handle(Request::create('/function-references/data-template-cdefs/4'))->getStatusCode())->toBe(401)
        ->and($this->reads)->toBe([]);
});

test('function backend failure does not read protected data', function (): void {
    $this->functionUnavailable = true;
    $response = $this->kernel->handle(Request::create('/function-references/data-template-cdefs/4'));
    expect($response->getStatusCode())->toBe(502)
        ->and($this->reads)->toBe([])
        ->and((string) $response->getContent())->not->toContain('private-function-backend');
});

function pageSize(): \Kadupul\Navigation\Application\Port\ListPageSize
{
    $pageSize = test()->createStub(\Kadupul\Navigation\Application\Port\ListPageSize::class);
    $pageSize->method('defaultRows')->willReturn(30);
    return $pageSize;
}
