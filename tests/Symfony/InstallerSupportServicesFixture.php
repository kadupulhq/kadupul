<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Tests\Fixtures\InstallerReadFailureStream;
use Kadupul\Platform\Domain\Installer\MigrationStatus;
use Kadupul\Platform\Infrastructure\Legacy\InstallerAutomationRepair;
use Kadupul\Platform\Infrastructure\Legacy\InstallerCollectorConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallerCollectorSynchronization;
use Kadupul\Platform\Infrastructure\Legacy\InstallerColorImport;
use Kadupul\Platform\Infrastructure\Legacy\InstallerConfigurationWriter;
use Kadupul\Platform\Infrastructure\Legacy\InstallerDatabaseDiagnostics;
use Kadupul\Platform\Infrastructure\Legacy\InstallerDefaultSettings;
use Kadupul\Platform\Infrastructure\Legacy\InstallerLogger;
use Kadupul\Platform\Infrastructure\Legacy\InstallerMigrationDatabase;
use Kadupul\Platform\Infrastructure\Legacy\InstallerMigrationProgress;
use Kadupul\Platform\Infrastructure\Legacy\NativeInstallerFunctions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/** Exercise extracted rules through their actual native boundary and task-owned resources. */
abstract class InstallerSupportServicesFixture extends TestCase
{
    /** @var array<string, \Closure> Failure injection belongs at the external native operations. */
    public static array $handlers = [];

    /** @var list<array{0: string, 1: list<mixed>}> Exact native handoffs in order. */
    public static array $calls = [];

    /** @var array<string, mixed> Mutable native settings for each isolated test. */
    public static array $installerOptions = [];

    /** Task-owned fixture directory, never an application installation. */
    protected string $directory;

    /** Typed native bridge under test. */
    protected NativeInstallerFunctions $native;

    /** Preserve producer signatures while allowing independent external outcomes. */
    public static function invoke(string $name, array $arguments): mixed
    {
        self::$calls[] = [$name, $arguments];
        if (isset(self::$handlers[$name])) {
            return (self::$handlers[$name])(...$arguments);
        }
        return match ($name) {
            'read_config_option' => self::$installerOptions[$arguments[0]] ?? '',
            'config_value_exists' => array_key_exists($arguments[0], self::$installerOptions),
            'clean_up_lines' => $arguments[0],
            '__' => count($arguments) === 1 ? $arguments[0] : vsprintf($arguments[0], array_slice($arguments, 1)),
            'db_error' => $GLOBALS['database_last_error'] ?? false,
            'db_fetch_cell_prepared', 'db_fetch_cell' => false,
            'db_fetch_row_prepared', 'db_fetch_assoc_prepared', 'db_fetch_assoc' => [],
            'db_execute_prepared', 'db_execute', 'db_table_exists', 'db_column_exists', 'db_add_column', 'db_remove_column' => true,
            'db_index_matches' => 0,
            'db_index_exists', 'db_connect_real', 'replicate_out', 'sql_save' => false,
            default => null,
        };
    }

    /** Every test uses a fresh runtime and a private writable installation skeleton. */
    protected function setUp(): void
    {
        if (!\Kadupul\Tests\inIsolatedProcess()) {
            return;
        }
        $root = dirname(__DIR__, 2);
        require $root . '/include/global_constants.php';
        require $root . '/install/functions.php';
        require $root . '/tests/Fixtures/installer-support-hooks.php';
        $this->directory = sys_get_temp_dir() . '/installer-services-' . bin2hex(random_bytes(10));
        mkdir($this->directory, 0700);
        mkdir($this->directory . '/log', 0700);
        $this->native = new NativeInstallerFunctions();
        $GLOBALS['config'] = ['base_path' => $this->directory, 'cacti_db_version' => '1.2.30'];
        $GLOBALS['database_last_error'] = false;
        $GLOBALS['cacti_upgrade_version'] = '1.3.0';
        $GLOBALS['database_upgrade_status'] = [];
        $_SESSION = [];
    }

    /** Remove only the private fixture tree created by this test. */
    protected function tearDown(): void
    {
        if (!\Kadupul\Tests\inIsolatedProcess()) {
            return;
        }
        (new Filesystem())->remove($this->directory);
    }

    /** Assertions inspect progress separately from PHPUnit output. */
    protected function quiet(\Closure $operation): mixed
    {
        ob_start();
        try {
            return $operation();
        } finally {
            ob_end_clean();
        }
    }
}
