<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Legacy\InstallerTableCatalog;
use Kadupul\Platform\Infrastructure\Legacy\InstallerTemplateCatalog;
use Kadupul\Platform\Infrastructure\Legacy\InstallerToolPaths;
use Kadupul\Platform\Infrastructure\Legacy\NativeInstallerFunctions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Native compatibility and failure contracts for the extracted installation catalogs. */
abstract class InstallerCatalogServicesFixture extends TestCase
{
    /** @var array<string, string> Saved options retain explicit zero and missing distinctions. */
    public static array $catalogOptions = [];

    /** @var mixed Native base-table selection, including injected malformed reads. */
    public static mixed $tables = [];

    /** @var array<string, mixed>|false Native table metadata or a read failure. */
    public static array|false $tableRow = [];

    /** The exact disposable connection used by native table reads. */
    public static ?\PDO $database = null;

    /** Owned filesystem fixture root. */
    protected string $directory;

    /** Define native hooks only in the isolated test process. */
    protected function setUp(): void
    {
        if (!\Kadupul\Tests\inIsolatedProcess()) {
            return;
        }
        $root = dirname(__DIR__, 2);
        require $root . '/include/global_constants.php';
        require $root . '/install/functions.php';
        require $root . '/tests/Fixtures/installer-catalog-before.php';
        $this->directory = sys_get_temp_dir() . '/installer-catalog-' . bin2hex(random_bytes(10));
        mkdir($this->directory, 0700);
        $GLOBALS['config'] = ['base_path' => $this->directory, 'cacti_server_os' => 'unix'];
        require $root . '/tests/Fixtures/installer-catalog-hooks.php';
    }

    /** Remove only the fixture tree created by this test. */
    protected function tearDown(): void
    {
        if (!\Kadupul\Tests\inIsolatedProcess()) {
            return;
        }
        (new Filesystem())->remove($this->directory);
    }
}
