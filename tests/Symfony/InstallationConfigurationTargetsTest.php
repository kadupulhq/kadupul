<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Legacy\CollectorIdentity;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class InstallationConfigurationTargetsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kadupul-targets-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/include', 0700, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    private function config(string $body): InstallationConfiguration
    {
        file_put_contents($this->root . '/include/config.php', "<?php\n\$database_type = 'mysql';\n\$database_default = 'kadupul';\n\$database_hostname = 'local.db';\n\$database_username = 'u';\n\$database_password = 'p';\n" . $body);

        return new InstallationConfiguration($this->root);
    }

    public function testPrimaryTargetsLocalAsMain(): void
    {
        $targets = $this->config('')->databaseTargets();
        self::assertSame(1, $targets['collector_id']);
        self::assertSame('local.db', $targets['local']['host']);
        self::assertSame($targets['local'], $targets['main']);
    }

    public function testCollectorTargetsReadRemoteDatabase(): void
    {
        $targets = $this->config("\$poller_id = 3;\n\$rdatabase_type = 'mysql';\n\$rdatabase_default = 'main';\n\$rdatabase_hostname = 'main.db';\n\$rdatabase_username = 'ru';\n\$rdatabase_password = 'rp';\n")->databaseTargets();
        self::assertSame(3, $targets['collector_id']);
        self::assertSame('local.db', $targets['local']['host']);
        self::assertSame('main.db', $targets['main']['host']);
        self::assertSame('main', $targets['main']['database']);
    }

    public function testCollectorTargetsWithoutRemoteDatabaseHaveNoMain(): void
    {
        $configuration = $this->config("\$poller_id = 3;\n");
        self::assertNull($configuration->databaseTargets()['main']);
        self::assertTrue((new CollectorIdentity($configuration))->isRemoteCollector());
    }

    public function testNonMysqlLocalDatabaseIsRefused(): void
    {
        $configuration = $this->config("\$database_type = 'pgsql';\n");
        $this->expectExceptionMessage('The Symfony application requires the primary MySQL installation.');
        $configuration->databaseTargets();
    }

    public function testOfflineCollectorCannotReachMain(): void
    {
        $configuration = $this->config("\$poller_id = 3;\n\$conn_mode = 'offline';\n\$rdatabase_type = 'mysql';\n\$rdatabase_default = 'main';\n\$rdatabase_hostname = 'main.db';\n\$rdatabase_username = 'ru';\n\$rdatabase_password = 'rp';\n");
        self::assertNull($configuration->databaseTargets()['main']);
    }

    public function testPrimaryIsNotARemoteCollector(): void
    {
        self::assertFalse((new CollectorIdentity($this->config('')))->isRemoteCollector());
    }

    public function testCollectorIdZeroIsRefused(): void
    {
        $configuration = $this->config("\$poller_id = 0;\n");
        $this->expectExceptionMessage('Invalid collector identity.');
        $configuration->databaseTargets();
    }

    public function testMissingConfigurationIsRefused(): void
    {
        $this->expectExceptionMessage('Installation configuration is required.');
        (new InstallationConfiguration($this->root))->databaseTargets();
    }

    public function testNonMysqlRemoteDatabaseIsNeverMain(): void
    {
        $remote = "\$poller_id = 3;\n\$rdatabase_type = 'pgsql';\n\$rdatabase_default = 'main';\n\$rdatabase_hostname = 'main.db';\n\$rdatabase_username = 'ru';\n\$rdatabase_password = 'rp';\n";
        self::assertNull($this->config($remote)->databaseTargets()['main']);
        // The web path refuses it outright, before any connection is tried.
        $request = new Request();
        $request->attributes->set('_route', 'inventory_sites');
        $requests = new RequestStack();
        $requests->push($request);
        $this->expectExceptionMessage('Online primary configuration is required for collector administration.');
        (new InstallationConfiguration($this->root, $requests))->values();
    }

    public function testConfigurationFileIsRequiredOnlyOnce(): void
    {
        // A global survives the require's own scope, so it counts the loads.
        $configuration = $this->config("\$GLOBALS['kadupul_config_loads'] = (\$GLOBALS['kadupul_config_loads'] ?? 0) + 1;\n");
        try {
            $configuration->databaseTargets();
            $configuration->values();
            $configuration->databaseTargets();
            (new CollectorIdentity($configuration))->isRemoteCollector();
            self::assertSame(1, $GLOBALS['kadupul_config_loads']);
        } finally {
            unset($GLOBALS['kadupul_config_loads']);
        }
    }

    public static function onlineCollectorRoutes(): iterable
    {
        foreach (['inventory_sites', 'inventory_sites_json', 'inventory_sites_legacy', 'inventory_site_edit', 'inventory_site_create', 'inventory_site_action', 'navigation_links', 'navigation_links_legacy', 'navigation_link_create', 'navigation_link_edit', 'navigation_link_action', 'platform_about', 'platform_about_legacy', 'graph_vdefs', 'graph_vdef_create', 'graph_vdef_edit', 'graph_vdef_item_edit', 'graph_vdef_item_delete', 'graph_vdef_item_reorder', 'graph_vdef_action', 'graph_vdef_legacy', 'extensions_plugins', 'extensions_plugins_legacy', 'extensions_plugin_action', 'extensions_plugin_uninstall'] as $route) {
            yield [$route];
        }
    }

    #[DataProvider('onlineCollectorRoutes')]
    public function testAllowedCollectorRoutesStillRequireOnlinePrimaryConfiguration(string $route): void
    {
        $this->config("\$poller_id = 2;\n\$conn_mode = 'offline';\n");
        $request = new Request();
        $request->attributes->set('_route', $route);
        $requests = new RequestStack();
        $requests->push($request);
        $this->expectExceptionMessage('Online primary configuration is required for collector administration.');
        (new InstallationConfiguration($this->root, $requests))->values();
    }

    public function testARefusedLoadIsRefusedAgain(): void
    {
        $configuration = new InstallationConfiguration($this->root);
        foreach ([1, 2] as $attempt) {
            try {
                $configuration->databaseTargets();
                self::fail('A missing config.php was accepted on attempt ' . $attempt . '.');
            } catch (\RuntimeException $error) {
                self::assertSame('Installation configuration is required.', $error->getMessage());
            }
        }
    }
}
