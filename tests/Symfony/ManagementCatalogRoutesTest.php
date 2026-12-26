<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Tests\ManagementCatalogRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\ManagementCatalogAccess;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Application\Query\ViewManagementCatalog;
use Kadupul\Navigation\Contract\Management\CatalogFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use Kadupul\Navigation\Contract\ManagementCatalog;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->consoleAllowed = true;
    $this->failure = false;
    $this->missing = false;
    $this->empty = false;
    $this->reads = [];
    $this->operationOverride = null;
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->consoleAllowed ? $this->actor : null);
    $container->set(ConsoleAccess::class, $console);
    $identity = $this->createStub(AuthenticatedAccess::class);
    $identity->method('authenticatedActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(AuthenticatedAccess::class, $identity);
    $this->preferences = new \PDO('sqlite::memory:');
    $this->preferences->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $this->preferences->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($this->preferences);
    $container->set(DatabaseConnection::class, $database);
    $access = $this->createMock(ManagementCatalogAccess::class);
    $access->method('authorize')->willReturnCallback(fn(CatalogScreen $screen): Actor => $this->actor === null || $this->denied ? throw new AdministrationListDenied($this->actor === null) : $this->actor);
    $container->set(ManagementCatalogAccess::class, $access);
    $catalog = $this->createMock(ManagementCatalog::class);
    $catalog->method('supports')->willReturn(true);
    $catalog->method('read')->willReturnCallback(function (CatalogScreen $screen, CatalogFilters $filters, int $actorId, int $parentId): CatalogPage {
        $this->reads[] = [$screen, $filters, $actorId, $parentId];
        if ($this->failure) {
            throw new \RuntimeException('Private database credentials');
        }
        if ($this->missing) {
            throw new CatalogParentNotFound();
        }
        $record = array_fill_keys(array_keys($screen->columns()), '<script>window.bad = 1</script>');
        $record['id'] = 7;
        if (isset($record['lastsent'])) {
            $record['lastsent'] = 0;
            $record['mailtime'] = 1700000000;
        }
        $record['name'] = 'Router <img src=x onerror=alert(1)>';
        return new CatalogPage($this->empty ? [] : array_fill(0, $filters->rows + 1, $record), $screen->scoped() ? 'Parent <b>' : null, $this->operationOverride);
    });
    $container->set(ViewManagementCatalog::class, new ViewManagementCatalog([$catalog], $access));
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/monitor/']);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

function screens(): iterable
{
    foreach (CatalogScreen::cases() as $screen) {
        yield $screen->value => [$screen, substr($screen->path(), 7) . ($screen->scoped() ? '/4' : '')];
    }
}

test('every screen renders escaped data and preserves legacy operations', function (CatalogScreen $screen, string $path): void {
    $response = get($path . '?filter=router&rows=10&sort_column=name&sort_direction=DESC&page=2');
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent())
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    $html = (string) $response->getContent();
    expect($html)->toContain('Router &lt;img')
        ->not->toContain('<script>window.bad')
        ->not->toContain('<img src=x');
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML($html))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($xpath->query('//main[@id="management-catalog"]')->length)->toBe(1)
        ->and($xpath->query('//main//th[@scope="col"]')->length)->toBe(count($screen->columns()))
        ->and($xpath->query('//main//tbody/tr')->length)->toBe(10)
        ->and($xpath->query('//main//script | //main//*[@onclick] | //main//form[@method="post"]')->length)->toBe(0);
    $next = $xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href');
    foreach (['filter=router', 'rows=10', 'sort_column=name', 'sort_direction=DESC', 'page=3'] as $part) {
        expect($next)->toContain($part);
    }
    if ($screen->scoped()) {
        expect($next)->toContain($path . '?')
            ->and($html)->toContain('Parent &lt;b&gt; (4)');
    }
    $legacy = '/monitor/' . $screen->legacyScript();
    expect($html)->toContain($legacy);
    if ($screen->editableRecord()) {
        $query = http_build_query($screen->legacyQuery(4, 7));
        expect($html)->toContain('/monitor/' . $screen->recordScript() . '?' . htmlspecialchars($query, ENT_QUOTES));
    }
    expect($this->reads[0][2])->toBe(42)
        ->and($this->reads[0][3])->toBe($screen->scoped() ? 4 : 0);
    $head = $this->kernel->handle(Request::create($path, 'HEAD'));
    expect($head->getStatusCode())->toBe(200)
        ->and($head->getContent())->toBe('');
    $reads = count($this->reads);
    expect($this->kernel->handle(Request::create($path, 'POST', ['action' => 'delete']))->getStatusCode())->toBe(405)
        ->and($this->reads)->toHaveCount($reads);
})->with(screens(...));

test('admission precedes malformed input and data access', function (CatalogScreen $screen, string $path): void {
    $this->actor = null;
    expect(get($path . '?filter[]=bad')->getStatusCode())->toBe(401);
    $this->actor = new Actor(42, 'operator');
    $this->denied = true;
    expect(get($path . '?filter[]=bad')->getStatusCode())->toBe(403)
        ->and($this->reads)->toBe([]);
})->with(screens(...));

test('personal reports do not require a console grant', function (): void {
    $this->consoleAllowed = false;
    expect(get('/management/my-reports')->getStatusCode())->toBe(200)
        ->and(get('/management/my-report-items/4')->getStatusCode())->toBe(200)
        ->and(get('/management/reports')->getStatusCode())->toBe(401)
        ->and(get('/management/report-items/4')->getStatusCode())->toBe(401);
});

dataset('instance screens', function (): iterable {
    foreach (screens() as $name => [$screen, $path]) {
        if ($screen->instanceView()) {
            yield $name => [$screen, $path];
        }
    }
});

test('instance outcomes and subdirectory links', function (CatalogScreen $screen, string $path): void {
    $this->missing = true;
    expect(get($path)->getStatusCode())->toBe(404);
    $this->missing = false;
    $this->failure = true;
    $failed = get($path);
    expect($failed->getStatusCode())->toBe(502)
        ->and((string) $failed->getContent())->not->toContain('Private database');
    $this->failure = false;
    $this->empty = true;
    expect((string) get($path)->getContent())->toContain('No records found.');
    $this->empty = false;
    $response = $this->kernel->handle(Request::create('https://localhost/monitor/app.php' . $path, server: [
        'SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/srv/monitor/app.php', 'PHP_SELF' => '/monitor/app.php' . $path,
    ]));
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getContent())->toContain('/monitor/app.php' . $path . '?');
    $reads = count($this->reads);
    expect(get(substr($path, 0, strrpos($path, '/') + 1) . ($screen->maximumParentId() + 1))->getStatusCode())->toBe(400)
        ->and($this->reads)->toHaveCount($reads);
})->with('instance screens');

test('parent catalogs expose every new native view', function (): void {
    foreach (['graphs' => ['graph-items', 'graph-data-sources'], 'data-sources' => ['data-source-definitions', 'data-source-graphs'],
        'aggregate-graphs' => ['aggregate-members'], 'reports' => ['report-items'], 'my-reports' => ['my-report-items']] as $parent => $children) {
        $html = (string) get('/management/' . $parent)->getContent();
        foreach ($children as $child) {
            expect($html)->toContain('/management/' . $child . '/7');
        }
    }
});

test('missing parents failed reads and empty lists have different outcomes', function (): void {
    $this->missing = true;
    expect(get('/management/graph-template-items/4')->getStatusCode())->toBe(404);
    $this->missing = false;
    $this->failure = true;
    $response = get('/management/plugins');
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->not->toContain('Private database');
    $this->failure = false;
    $this->empty = true;
    $response = get('/management/graph-template-inputs/4');
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getContent())->toContain('No records found.')
        ->and((string) $response->getContent())->not->toContain('rel="next"');
});

test('filter shapes ranges unicode and parent identities are validated', function (): void {
    foreach (['filter[]=x', 'page=0', 'page=-1', 'page=1e3', 'page=100000', 'rows=0', 'rows=-1', 'rows=101', 'sort_column=password', 'sort_direction=sideways', 'purge=1', 'filter=%00', 'filter=' . str_repeat('x', 256)] as $query) {
        expect(get('/management/graphs?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect(get('/management/graph-template-inputs/16777216')->getStatusCode())->toBe(400)
        ->and($this->reads)->toBe([])
        ->and(get('/management/graphs?filter=' . rawurlencode(str_repeat('é', 255)))->getStatusCode())->toBe(200)
        ->and(get('/management/graphs?filter=' . rawurlencode(str_repeat('é', 256)))->getStatusCode())->toBe(400)
        ->and($this->reads)->toHaveCount(1);
});

test('french preference is selected through the real subscriber', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->preferences->exec("INSERT INTO settings VALUES ('i18n_language_support','1'), ('i18n_auto_detection','0'), ('i18n_default_language','en')");
    $preference = $this->createStub(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn('fr-BE');
    $container->set(LocalePreference::class, $preference);
    foreach (screens() as [$screen, $path]) {
        $response = $this->kernel->handle(Request::create($path, cookies: ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(200)
            ->and((string) $response->getContent())->toContain('<html lang="fr">')
            ->and((string) $response->getContent())->toContain('Modification, actions et filtres avancés');
    }
});

test('installation and front controller paths remain in scoped links', function (): void {
    $response = $this->kernel->handle(Request::create('https://localhost/monitor/app.php/management/graph-template-items/4', server: [
        'SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/srv/monitor/app.php', 'PHP_SELF' => '/monitor/app.php/management/graph-template-items/4',
    ]));
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getContent())->toContain('/monitor/app.php/management/graph-template-items/4?')
        ->and((string) $response->getContent())->toContain('/monitor/graph_templates_items.php?');
});

test('all collector routes reject an offline local fallback', function (): void {
    $directory = sys_get_temp_dir() . '/management-offline-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n");
    try {
        foreach (CatalogScreen::cases() as $screen) {
            $requests = new \Symfony\Component\HttpFoundation\RequestStack();
            $request = Request::create('/management/graphs');
            $request->attributes->set('_route', $screen->route());
            $requests->push($request);
            expect(fn() => (new \Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration($directory, $requests))->values())->toThrow(function (\RuntimeException $error): void {
                expect($error->getMessage())->toBe('Online primary configuration is required for collector administration.');
            }, message: 'Offline collector must not use local data for this catalog.');
        }
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

test('container wires exactly one owning catalog per screen', function (): void {
    $kernel = new Kernel('test', true);
    $kernel->boot();
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $catalogs = [
            $container->get(\Kadupul\Automation\Infrastructure\Persistence\DbalNetworkDeviceCatalog::class),
            $container->get(\Kadupul\Graphing\Infrastructure\Persistence\DbalInstanceCatalog::class),
            $container->get(\Kadupul\Reporting\Infrastructure\Persistence\DbalReportItemCatalog::class),
            $container->get(\Kadupul\Platform\Infrastructure\Persistence\DbalCollectorDeviceCatalog::class),
            $container->get(\Kadupul\Graphing\Infrastructure\Persistence\DbalMappingCatalog::class),
            $container->get(\Kadupul\Platform\Infrastructure\Persistence\DbalMibCatalog::class),
            $container->get(\Kadupul\Graphing\Infrastructure\Persistence\DbalGraphingManagementCatalog::class),
            $container->get(\Kadupul\DataInput\Infrastructure\Persistence\DbalQueryGraphCatalog::class),
            $container->get(\Kadupul\Reporting\Infrastructure\Persistence\DbalReportManagementCatalog::class),
            $container->get(\Kadupul\Platform\Infrastructure\Persistence\DbalPluginManagementCatalog::class),
        ];
        foreach (CatalogScreen::cases() as $screen) {
            expect(array_filter($catalogs, static fn(ManagementCatalog $catalog): bool => $catalog->supports($screen)))->toHaveCount(1, $screen->value);
        }
    } finally {
        $kernel->shutdown();
    }
});

test('operation links carry the authoritative owning template and query', function (): void {
    $this->operationOverride = ['action' => 'input_edit', 'id' => 4, 'graph_template_id' => 99];
    $response = get('/management/graph-input-items/4');
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getContent())->toContain('/monitor/graph_templates_inputs.php?action=input_edit&amp;id=4&amp;graph_template_id=99');
    $this->operationOverride = ['action' => 'item_edit', 'id' => 4, 'snmp_query_id' => 98];
    expect((string) get('/management/query-data-sources/4')->getContent())->toContain('/monitor/data_queries.php?action=item_edit&amp;id=4&amp;snmp_query_id=98')
        ->and(get('/management/mib-objects/4294967295')->getStatusCode())->toBe(200)
        ->and($this->reads[2][3])->toBe(4294967295)
        ->and(get('/management/mib-objects/4294967296')->getStatusCode())->toBe(400);
});

test('mib registry links to each native metadata view', function (): void {
    $response = get('/management/snmp-mibs');
    expect($response->getStatusCode())->toBe(200);
    foreach (['mib-objects', 'mib-conventions', 'mib-notification-attributes'] as $child) {
        expect((string) $response->getContent())->toContain('/management/' . $child . '/7');
    }
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}
