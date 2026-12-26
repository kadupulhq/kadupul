<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallationConfigurationTargets;

use Kadupul\Platform\Infrastructure\Legacy\CollectorIdentity;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/kadupul-targets-' . bin2hex(random_bytes(8));
    mkdir($this->root . '/include', 0700, true);
});

afterEach(function (): void {
    (new Filesystem())->remove($this->root);
});

function config(string $body): InstallationConfiguration
{
    file_put_contents(test()->root . '/include/config.php', "<?php\n\$database_type = 'mysql';\n\$database_default = 'kadupul';\n\$database_hostname = 'local.db';\n\$database_username = 'u';\n\$database_password = 'p';\n" . $body);

    return new InstallationConfiguration(test()->root);
}

test('primary targets local as main', function (): void {
    $targets = config('')->databaseTargets();
    expect($targets['collector_id'])->toBe(1)
        ->and($targets['local']['host'])->toBe('local.db')
        ->and($targets['main'])->toBe($targets['local']);
});

test('collector targets read remote database', function (): void {
    $targets = config("\$poller_id = 3;\n\$rdatabase_type = 'mysql';\n\$rdatabase_default = 'main';\n\$rdatabase_hostname = 'main.db';\n\$rdatabase_username = 'ru';\n\$rdatabase_password = 'rp';\n")->databaseTargets();
    expect($targets['collector_id'])->toBe(3)
        ->and($targets['local']['host'])->toBe('local.db')
        ->and($targets['main']['host'])->toBe('main.db')
        ->and($targets['main']['database'])->toBe('main');
});

test('collector targets without remote database have no main', function (): void {
    $configuration = config("\$poller_id = 3;\n");
    expect($configuration->databaseTargets()['main'])->toBeNull()
        ->and((new CollectorIdentity($configuration))->isRemoteCollector())->toBeTrue();
});

test('non mysql local database is refused', function (): void {
    $configuration = config("\$database_type = 'pgsql';\n");
    $this->expectExceptionMessage('The Symfony application requires the primary MySQL installation.');
    $configuration->databaseTargets();
});

test('offline collector cannot reach main', function (): void {
    $configuration = config("\$poller_id = 3;\n\$conn_mode = 'offline';\n\$rdatabase_type = 'mysql';\n\$rdatabase_default = 'main';\n\$rdatabase_hostname = 'main.db';\n\$rdatabase_username = 'ru';\n\$rdatabase_password = 'rp';\n");
    expect($configuration->databaseTargets()['main'])->toBeNull();
});

test('primary is not a remote collector', function (): void {
    expect((new CollectorIdentity(config('')))->isRemoteCollector())->toBeFalse();
});

test('collector id zero is refused', function (): void {
    $configuration = config("\$poller_id = 0;\n");
    $this->expectExceptionMessage('Invalid collector identity.');
    $configuration->databaseTargets();
});

test('missing configuration is refused', function (): void {
    $this->expectExceptionMessage('Installation configuration is required.');
    (new InstallationConfiguration($this->root))->databaseTargets();
});

test('non mysql remote database is never main', function (): void {
    $remote = "\$poller_id = 3;\n\$rdatabase_type = 'pgsql';\n\$rdatabase_default = 'main';\n\$rdatabase_hostname = 'main.db';\n\$rdatabase_username = 'ru';\n\$rdatabase_password = 'rp';\n";
    expect(config($remote)->databaseTargets()['main'])->toBeNull();
    // The web path refuses it outright, before any connection is tried.
    $request = new Request();
    $request->attributes->set('_route', 'inventory_sites');
    $requests = new RequestStack();
    $requests->push($request);
    $this->expectExceptionMessage('Online primary configuration is required for collector administration.');
    (new InstallationConfiguration($this->root, $requests))->values();
});

test('configuration file is required only once', function (): void {
    // A global survives the require's own scope, so it counts the loads.
    $configuration = config("\$GLOBALS['kadupul_config_loads'] = (\$GLOBALS['kadupul_config_loads'] ?? 0) + 1;\n");
    try {
        $configuration->databaseTargets();
        $configuration->values();
        $configuration->databaseTargets();
        (new CollectorIdentity($configuration))->isRemoteCollector();
        expect($GLOBALS['kadupul_config_loads'])->toBe(1);
    } finally {
        unset($GLOBALS['kadupul_config_loads']);
    }
});

dataset('online collector routes', function (): iterable {
    foreach (['inventory_sites', 'inventory_sites_json', 'inventory_sites_legacy', 'inventory_site_edit', 'inventory_site_create', 'inventory_site_action', 'navigation_links', 'navigation_links_legacy', 'navigation_link_create', 'navigation_link_edit', 'navigation_link_action', 'platform_about', 'platform_about_legacy', 'graph_vdefs', 'graph_vdef_create', 'graph_vdef_edit', 'graph_vdef_item_edit', 'graph_vdef_item_delete', 'graph_vdef_item_reorder', 'graph_vdef_action', 'graph_vdef_legacy', 'extensions_plugins', 'extensions_plugins_legacy', 'extensions_plugin_action', 'extensions_plugin_uninstall'] as $route) {
        yield [$route];
    }
});

test('allowed collector routes still require online primary configuration', function (string $route): void {
    config("\$poller_id = 2;\n\$conn_mode = 'offline';\n");
    $request = new Request();
    $request->attributes->set('_route', $route);
    $requests = new RequestStack();
    $requests->push($request);
    $this->expectExceptionMessage('Online primary configuration is required for collector administration.');
    (new InstallationConfiguration($this->root, $requests))->values();
})->with('online collector routes');

test('a refused load is refused again', function (): void {
    $configuration = new InstallationConfiguration($this->root);
    foreach ([1, 2] as $attempt) {
        expect(fn() => $configuration->databaseTargets())->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toBe('Installation configuration is required.');
        }, message: 'A missing config.php was accepted on attempt ' . $attempt . '.');
    }
});
