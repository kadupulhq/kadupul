<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Tests\RelationshipRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\ListPageSize;
use Kadupul\Navigation\Application\Port\RelationshipAccess;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Application\Query\ViewRelationships;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\RelationshipCatalog;
use Kadupul\Navigation\Contract\Relationships\RelationshipPage;
use Kadupul\Navigation\Contract\Relationships\RelationshipParentNotFound;
use Kadupul\Navigation\Contract\Relationships\RelationshipScreen;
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
    $this->recordOverride = null;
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
    $access = $this->createMock(RelationshipAccess::class);
    $access->method('authorize')->willReturnCallback(function (RelationshipScreen $screen): void {
        if ($this->actor === null || $this->denied) {
            throw new AdministrationListDenied($this->actor === null);
        }
    });
    $container->set(RelationshipAccess::class, $access);
    $catalog = $this->createMock(RelationshipCatalog::class);
    $catalog->method('supports')->willReturn(true);
    $catalog->method('read')->willReturnCallback(function (RelationshipScreen $screen, ListFilters $filters, int $parentId): RelationshipPage {
        $this->reads[] = [$screen, $filters, $parentId];
        if ($this->failure) {
            throw new \RuntimeException('Private database credentials');
        }
        if ($this->missing) {
            throw new RelationshipParentNotFound();
        }
        if ($this->recordOverride !== null) {
            return new RelationshipPage('Parent <b>', $this->recordOverride);
        }
        $record = array_fill_keys(array_keys($screen->columns()), '<script>window.bad = 1</script>');
        $record['id'] = 7;
        if (isset($record['lastsent'])) {
            $record['lastsent'] = 0;
            $record['mailtime'] = 1700000000;
        }
        $record['name'] = 'Router <img src=x onerror=alert(1)>';
        if (isset($record['event_time'])) {
            $record['event_time'] = 1700000000;
        }
        return new RelationshipPage('Parent <b>', $this->empty ? [] : array_fill(0, $filters->rows + 1, $record));
    });
    $container->set(ViewRelationships::class, new ViewRelationships([$catalog], $access, pageSize()));
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/monitor/']);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

function screens(): iterable
{
    foreach (RelationshipScreen::cases() as $screen) {
        yield $screen->value => [$screen, substr($screen->path(), 7) . '/4'];
    }
}

test('every screen renders escaped data and preserves legacy operations', function (RelationshipScreen $screen, string $path): void {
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
    expect($xpath->query('//main[@id="relationship-list"]')->length)->toBe(1)
        ->and($xpath->query('//main//th[@scope="col"]')->length)->toBe(count($screen->columns()))
        ->and($xpath->query('//main//tbody/tr')->length)->toBe(10)
        ->and($xpath->query('//main//script | //main//*[@onclick] | //main//form[@method="post"]')->length)->toBe(0);
    $next = $xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href');
    foreach (['filter=router', 'rows=10', 'sort_column=name', 'sort_direction=DESC', 'page=3'] as $part) {
        expect($next)->toContain($part);
    }
    if (true) {
        expect($next)->toContain($path . '?')
            ->and($html)->toContain('Parent &lt;b&gt; (4)');
    }
    $legacy = '/monitor/' . $screen->parentScreen()->legacyScript();
    expect($html)->toContain($legacy);
    if ($screen->editableEntry()) {
        $query = http_build_query($screen->entryQuery(4, 7));
        expect($html)->toContain('/monitor/' . $screen->entryScript() . '?' . htmlspecialchars($query, ENT_QUOTES));
    }
    expect($this->reads[0][2])->toBe(4);
    $head = $this->kernel->handle(Request::create($path, 'HEAD'));
    expect($head->getStatusCode())->toBe(200)
        ->and($head->getContent())->toBe('');
    $reads = count($this->reads);
    expect($this->kernel->handle(Request::create($path, 'POST', ['action' => 'delete']))->getStatusCode())->toBe(405)
        ->and($this->reads)->toHaveCount($reads);
})->with(screens(...));

test('admission precedes malformed input and data access', function (RelationshipScreen $screen, string $path): void {
    $this->actor = null;
    expect(get($path . '?filter[]=bad')->getStatusCode())->toBe(401);
    $this->actor = new Actor(42, 'operator');
    $this->denied = true;
    expect(get($path . '?filter[]=bad')->getStatusCode())->toBe(403)
        ->and($this->reads)->toBe([]);
})->with(screens(...));

test('missing parents failed reads and empty lists have different outcomes', function (): void {
    $this->missing = true;
    expect(get('/relationships/device-template-queries/4')->getStatusCode())->toBe(404);
    $this->missing = false;
    $this->failure = true;
    $response = get('/relationships/receiver-history/4');
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->not->toContain('Private database');
    $this->failure = false;
    $this->empty = true;
    $response = get('/relationships/data-template-definitions/4');
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getContent())->toContain('No records found.')
        ->and((string) $response->getContent())->not->toContain('rel="next"');
});

test('filter shapes ranges unicode and parent identities are validated', function (): void {
    foreach (['filter[]=x', 'page=0', 'page=-1', 'page=1e3', 'page=100000', 'rows=0', 'rows=-2', 'rows=01', 'rows=1e2', 'rows=5001', 'sort_column=password', 'sort_direction=sideways', 'purge=1', 'filter=%00', 'filter=' . str_repeat('x', 256)] as $query) {
        expect(get('/relationships/snmp-option-entries/4?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect(get('/relationships/data-template-definitions/4294967296')->getStatusCode())->toBe(400)
        ->and($this->reads)->toBe([])
        ->and(get('/relationships/snmp-option-entries/4?filter=' . rawurlencode(str_repeat('é', 255)))->getStatusCode())->toBe(200)
        ->and(get('/relationships/snmp-option-entries/4?filter=' . rawurlencode(str_repeat('é', 256)))->getStatusCode())->toBe(400)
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
            ->and((string) $response->getContent())->toContain('Modification et opérations avancées');
    }
});

test('installation and front controller paths remain in scoped links', function (): void {
    $response = $this->kernel->handle(Request::create('https://localhost/monitor/app.php/relationships/device-template-queries/4', server: [
        'SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/srv/monitor/app.php', 'PHP_SELF' => '/monitor/app.php/relationships/device-template-queries/4',
    ]));
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getContent())->toContain('/monitor/app.php/relationships/device-template-queries/4?')
        ->and((string) $response->getContent())->toContain('/monitor/host_templates.php?');
});

test('all collector routes reject an offline local fallback', function (): void {
    $directory = sys_get_temp_dir() . '/management-offline-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n");
    try {
        foreach (RelationshipScreen::cases() as $screen) {
            $requests = new \Symfony\Component\HttpFoundation\RequestStack();
            $request = Request::create('/relationships/snmp-option-entries');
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
            $container->get(\Kadupul\IdentityAccess\Infrastructure\Persistence\DbalIdentityRelationships::class),
            $container->get(\Kadupul\Graphing\Infrastructure\Persistence\DbalTemplateRelationships::class),
            $container->get(\Kadupul\Automation\Infrastructure\Persistence\DbalAutomationRelationships::class),
            $container->get(\Kadupul\Platform\Infrastructure\Persistence\DbalReceiverRelationships::class),
        ];
        foreach (RelationshipScreen::cases() as $screen) {
            expect(array_filter($catalogs, static fn(RelationshipCatalog $catalog): bool => $catalog->supports($screen)))->toHaveCount(1, $screen->value);
        }
    } finally {
        $kernel->shutdown();
    }
});

test('parent authorization delegation and unsigned identity', function (): void {
    $parents = $this->createMock(\Kadupul\Navigation\Application\Port\AdministrationListAccess::class);
    $actual = [];
    $parents->method('authorize')->willReturnCallback(function ($screen) use (&$actual): void {
        $actual[] = $screen;
    });
    $access = new \Kadupul\Navigation\Infrastructure\Persistence\ParentRelationshipAccess($parents);
    foreach (RelationshipScreen::cases() as $screen) {
        $access->authorize($screen);
        expect(array_pop($actual))->toBe($screen->parentScreen());
    }
    expect(get('/relationships/receiver-history/4294967295')->getStatusCode())->toBe(200)
        ->and($this->reads[0][2])->toBe(4294967295);
});

test('stored settings keep zero empty and null distinct and translate labels', function (): void {
    $this->recordOverride = [
        ['id' => 'selected_theme', 'name' => 'selected_theme', 'value' => '0'],
        ['id' => 'page_refresh', 'name' => 'page_refresh', 'value' => ''],
    ];
    foreach ([RelationshipScreen::UserDisplay, RelationshipScreen::GroupDisplay] as $screen) {
        $html = (string) get(substr($screen->path(), 7) . '/4')->getContent();
        $dom = new \DOMDocument();
        expect(@$dom->loadHTML($html))->toBeTrue();
        $xpath = new \DOMXPath($dom);
        expect(trim($xpath->query('//tr[td/code="selected_theme"]/td[2]')->item(0)->textContent))->toBe('0')
            ->and(trim($xpath->query('//tr[td/code="page_refresh"]/td[2]')->item(0)->textContent))->toBe('Empty string')
            ->and($xpath->query('//tr[td/code="selected_theme"]/td[1]')->item(0)->textContent)->toContain('Theme')
            ->and($html)->toContain('Missing settings have no stored override.');
    }
    $this->recordOverride = [['id' => 'graph_settings', 'name' => 'graph_settings', 'value' => null]];
    $response = get('/relationships/user-login-options/4');
    expect((string) $response->getContent())->toContain('Not set');
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

function pageSize(): ListPageSize
{
    $pageSize = test()->createStub(ListPageSize::class);
    $pageSize->method('defaultRows')->willReturn(40);
    return $pageSize;
}

test('absent and default rows use the configured page size', function (): void {
    foreach (['', '?rows=-1'] as $query) {
        $this->reads = [];
        $html = (string) get('/relationships/snmp-option-entries/4' . $query)->getContent();
        expect($this->reads[0][1]->rows)->toBe(40);
        $dom = new \DOMDocument();
        expect(@$dom->loadHTML($html))->toBeTrue();
        $xpath = new \DOMXPath($dom);
        expect($xpath->query('//select[@name="rows"]/option[@selected]')->item(0)?->getAttribute('value'))->toBe('-1')
            ->and($xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href'))->toContain('rows=-1');
    }
    $this->reads = [];
    expect(get('/relationships/snmp-option-entries/4?rows=5000')->getStatusCode())->toBe(200)
        ->and($this->reads[0][1]->rows)->toBe(5000);
});
