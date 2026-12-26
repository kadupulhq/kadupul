<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReportPluginDetailsRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\ManagementCatalogAccess;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use Kadupul\Navigation\Contract\ReportPluginDetails;
use Kadupul\Navigation\Contract\ReportPluginView;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

beforeEach(function (): void {
    $this->denied = null;
    $this->anonymous = false;
    $this->consoleAnonymous = false;
    $this->identityAnonymous = false;
    $this->viewerId = 42;
    $this->outcome = 'rows';
    $this->reads = [];
    $this->grants = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $console = $this->createStub(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->consoleAnonymous ? null : new Actor(42, 'operator'));
    $container->set(ConsoleAccess::class, $console);
    $identity = $this->createStub(AuthenticatedAccess::class);
    $identity->method('authenticatedActor')->willReturnCallback(fn(): ?Actor => $this->identityAnonymous ? null : new Actor(42, 'operator'));
    $container->set(AuthenticatedAccess::class, $identity);
    $this->preferences = new \PDO('sqlite::memory:');
    $this->preferences->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $this->preferences->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($this->preferences);
    $container->set(DatabaseConnection::class, $database);
    $access = $this->createMock(ManagementCatalogAccess::class);
    $access->method('authorize')->willReturnCallback(function (CatalogScreen $screen): Actor {
        $this->grants[] = $screen;
        if ($this->anonymous || $this->denied === $screen) {
            throw new AdministrationListDenied($this->anonymous);
        }
        return new Actor($this->viewerId, 'operator');
    });
    $container->set(ManagementCatalogAccess::class, $access);
    $details = $this->createMock(ReportPluginDetails::class);
    $details->method('read')->willReturnCallback(function (ReportPluginView $view, ListFilters $filters, int $id, int $viewerId): CatalogPage {
        $this->reads[] = [$view, $filters, $id, $viewerId];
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
    $container->set(ReportPluginDetails::class, $details);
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
    foreach (ReportPluginView::cases() as $view) {
        yield $view->value => [$view, '/report-plugin/' . $view->value . '/4'];
    }
}

test('every view renders escaped metadata native filters and legacy editor', function (ReportPluginView $view, string $path): void {
    $response = $this->kernel->handle(Request::create($path . '?filter=test&rows=10&page=2&sort_direction=DESC'));
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent());
    $html = (string) $response->getContent();
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($html)->toContain('stored &lt;b&gt;name&lt;/b&gt;')
        ->not->toContain('<img src=x')
        ->toContain(': 0 (4)')
        ->and($this->grants)->toBe([...[$view->parentScreen()], ...[$view->parentScreen()]])
        ->and($this->reads[0][2])->toBe(4);
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML($html))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($xpath->query('//main[@id="report-plugin-details"]')->length)->toBe(1)
        ->and($xpath->query('//main//tbody/tr')->length)->toBe(10)
        ->and($xpath->query('//main//th[@scope="col"]')->length)->toBe(count($view->columns()))
        ->and($xpath->query('//main//script | //main//*[@onclick] | //main//form[@method="post"]')->length)->toBe(0);
    $next = $xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href');
    foreach (['filter=test', 'rows=10', 'page=3', 'sort_direction=DESC'] as $part) {
        expect($next)->toContain($part);
    }
    expect($html)->toContain('/monitor/' . $view->legacyScript() . '?' . htmlspecialchars(http_build_query($view->legacyQuery(4)), ENT_QUOTES))
        ->and($this->kernel->handle(Request::create($path, 'HEAD'))->getStatusCode())->toBe(200);
    $count = count($this->reads);
    expect($this->kernel->handle(Request::create($path, 'POST'))->getStatusCode())->toBe(405)
        ->and($this->reads)->toHaveCount($count);
})->with(views(...));

test('every required grant precedes validation and reads', function (ReportPluginView $view, string $path): void {
    $this->anonymous = true;
    expect($this->kernel->handle(Request::create($path . '?filter[]=bad'))->getStatusCode())->toBe(401);
    $this->anonymous = false;
    foreach ([$view->parentScreen()] as $screen) {
        $this->denied = $screen;
        expect($this->kernel->handle(Request::create($path . '?filter[]=bad'))->getStatusCode())->toBe(403);
    }
    expect($this->reads)->toBe([]);
})->with(views(...));

test('missing failed and empty reads remain distinct', function (ReportPluginView $view, string $path): void {
    foreach (['missing' => 404, 'failure' => 502, 'empty' => 200] as $outcome => $status) {
        $this->outcome = $outcome;
        $response = $this->kernel->handle(Request::create($path));
        expect($response->getStatusCode())->toBe($status)
            ->and((string) $response->getContent())->not->toContain('private credentials');
    }
})->with(views(...));

test('malformed filters and template ranges are rejected before reading', function (): void {
    foreach (\Kadupul\Tests\CatalogRouteFixture::invalidQueries() as $query) {
        expect($this->kernel->handle(Request::create('/report-plugin/report-settings/4?' . $query))->getStatusCode())->toBe(400, $query);
    }
    expect($this->kernel->handle(Request::create('/report-plugin/report-settings/16777216'))->getStatusCode())->toBe(400)
        ->and($this->kernel->handle(Request::create('/report-plugin/plugin-details/16777216'))->getStatusCode())->toBe(400)
        ->and($this->reads)->toBe([])
        ->and($this->kernel->handle(Request::create('/report-plugin/report-settings/4?filter=' . rawurlencode(str_repeat('é', 255))))->getStatusCode())->toBe(200);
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
            ->and((string) $response->getContent())->toContain('Modification, actions et filtres avancés');
    }
});

test('personal routes require sign in and realm but do not require console', function (): void {
    $this->consoleAnonymous = true;
    foreach ([ReportPluginView::MySettings, ReportPluginView::MySchedule, ReportPluginView::MyItems] as $view) {
        $response = $this->kernel->handle(Request::create('/report-plugin/' . $view->value . '/4'));
        expect($response->getStatusCode())->toBe(200);
    }
    $before = count($this->reads);
    expect($this->kernel->handle(Request::create('/report-plugin/report-items/4'))->getStatusCode())->toBe(401)
        ->and($this->reads)->toHaveCount($before);
    $this->identityAnonymous = true;
    expect($this->kernel->handle(Request::create('/report-plugin/my-report-items/4?filter[]=bad'))->getStatusCode())->toBe(401)
        ->and($this->reads)->toHaveCount($before);
});

test('malformed filters on personal routes are rejected before reading', function (): void {
    $before = count($this->reads);
    foreach (['filter[]=x', 'rows=0', 'sort_column=password', 'delete=1'] as $query) {
        expect($this->kernel->handle(Request::create('/report-plugin/my-report-items/4?' . $query))->getStatusCode())->toBe(400, $query);
    }
    expect($this->reads)->toHaveCount($before);
});

test('the authorized viewer is passed explicitly to the reader', function (): void {
    $this->viewerId = 77;
    expect($this->kernel->handle(Request::create('/report-plugin/my-report-items/4'))->getStatusCode())->toBe(200)
        ->and($this->reads[0][3])->toBe(77);
});

test('every view is reachable from its existing report or plugin catalog', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $catalog = $this->createStub(\Kadupul\Navigation\Contract\ManagementCatalog::class);
    $catalog->method('supports')->willReturn(true);
    $catalog->method('read')->willReturnCallback(static function (CatalogScreen $screen, \Kadupul\Navigation\Contract\Management\CatalogFilters $filters, int $actor, int $parent): CatalogPage {
        $row = array_fill_keys(array_keys($screen->columns()), '');
        $row['id'] = 4;
        $row['name'] = 'Example';
        $row['mailtime'] = 0;
        $row['lastsent'] = 0;
        return new CatalogPage([$row]);
    });
    $access = $container->get(ManagementCatalogAccess::class);
    $container->set(
        \Kadupul\Navigation\Application\Query\ViewManagementCatalog::class,
        new \Kadupul\Navigation\Application\Query\ViewManagementCatalog([$catalog], $access)
    );
    foreach (ReportPluginView::cases() as $view) {
        $response = $this->kernel->handle(Request::create('/management/' . $view->parentScreen()->value));
        expect($response->getStatusCode())->toBe(200);
        $dom = new \DOMDocument();
        expect(@$dom->loadHTML((string) $response->getContent()))->toBeTrue();
        $links = (new \DOMXPath($dom))->query('//a[contains(@href, "/report-plugin/' . $view->value . '/4")]');
        expect($links->length)->toBe(1, $view->value);
    }
});

function pageSize(): \Kadupul\Navigation\Application\Port\ListPageSize
{
    $pageSize = test()->createStub(\Kadupul\Navigation\Application\Port\ListPageSize::class);
    $pageSize->method('defaultRows')->willReturn(30);
    return $pageSize;
}
