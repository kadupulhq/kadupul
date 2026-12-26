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
use Symfony\Component\Filesystem\Filesystem;

/** Native compatibility and failure contracts for the extracted installation catalogs. */
require_once __DIR__ . '/InstallerCatalogServicesFixture.php';

pest()->extend(InstallerCatalogServicesFixture::class);

/** Real bundled metadata must match the former parser byte-for-byte at the array boundary. */
test('bundled packages match the frozen native catalog', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $GLOBALS['config'] = ['base_path' => dirname(__DIR__, 2), 'is_web' => false];
        $expected = \installer_before_install_setup_get_templates();
        $catalog = new InstallerTemplateCatalog(dirname(__DIR__, 2));
        expect($expected)->toHaveCount(30);
        expect($catalog->templates())->toBe($expected);
        expect(\install_setup_get_templates())->toBe($expected);
        expect(InstallerTemplateCatalog::toArray((object) ['x' => (object) ['name' => 'value']]))->toBe(['x' => ['name' => 'value']]);
        expect(\to_array('scalar'))->toBe('scalar');
    });
});

/** Missing and malformed release files fail without publishing a partial successful catalog. */
test('broken package metadata restores the previous xml handler', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        mkdir($this->directory . '/install/templates', 0700, true);
        $catalog = new InstallerTemplateCatalog($this->directory);
        foreach ([null, '<invalid', '<package/>', '<package><info><author/><email/><description/><homepage/></info></package>'] as $xml) {
            if ($xml !== null) {
                file_put_contents($this->directory . '/install/templates/ACME.xml.gz', gzencode($xml));
            }
            $previous = libxml_use_internal_errors(false);
            try {
                $catalog->templates(web: true);
                $this->fail('Incomplete release catalog was accepted.');
            } catch (\RuntimeException $error) {
                expect($error->getMessage())->toContain('installation package');
            } finally {
                expect(libxml_use_internal_errors())->toBeFalse();
                libxml_use_internal_errors($previous);
            }
        }
    });
});

/** The fallback runs the fixed argv command, checks exit status and bounds both pipes. */
test('package info worker uses literal arguments and rejects failures', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        mkdir($this->directory . '/cli', 0700);
        $script = $this->directory . '/cli/import_package.php';
        $catalog = new InstallerTemplateCatalog($this->directory);
        $worker = new \ReflectionMethod($catalog, 'worker');
        $file = $this->directory . '/literal $(touch INJECTED); package.xml.gz';
        file_put_contents($script, '<?php print json_encode(["argument" => $argv[1], "mode" => $argv[2]]);');
        expect($worker->invoke($catalog, $file, PHP_BINARY))->toBe(['argument' => '--filename=' . $file, 'mode' => '--info']);
        $this->assertFileDoesNotExist($this->directory . '/INJECTED');
        foreach ([null, 'php', '/missing/php', "bad\0php"] as $php) {
            try {
                $worker->invoke($catalog, $file, $php);
                $this->fail('Invalid interpreter accepted.');
            } catch (\RuntimeException $error) {
                expect($error->getMessage())->toContain('PHP executable');
            }
        }
        foreach (['exit(7);', 'fwrite(STDERR,"failed");print "{}";', 'print "false";', 'print "[1]";', 'print "invalid";', 'print str_repeat("x",1048577);', 'fwrite(STDERR,str_repeat("x",65537));'] as $program) {
            file_put_contents($script, '<?php ' . $program);
            try {
                $worker->invoke($catalog, $file, PHP_BINARY);
                $this->fail('Unconfirmed worker response accepted.');
            } catch (\RuntimeException|\JsonException $error) {
                $this->assertNotSame('', $error->getMessage());
            }
        }
    });
});

/** Path precedence, key retention and field metadata match the frozen implementation. */
test('tool selection matches native defaults and explicit overrides', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $GLOBALS['config'] = ['base_path' => $this->directory, 'cacti_server_os' => 'unix', 'php_path' => $this->directory];
        $GLOBALS['settings'] = ['path' => [
            'path_spine_config' => ['default' => ''], 'path_cactilog' => ['default' => ''], 'path_stderrlog' => ['default' => ''],
            'path_snmpget' => ['default' => 'metadata-default', 'install_optional' => true],
        ], 'general' => ['rrdtool_version' => ['default' => 'metadata-version']]];
        $paths = new InstallerToolPaths(new NativeInstallerFunctions());
        $beforePath = getenv('PATH');
        $beforeBindir = getenv('PHP_BINDIR');
        try {
            putenv('PATH=' . $this->directory . '::' . $this->directory);
            putenv('PHP_BINDIR=' . $this->directory);
            file_put_contents($this->directory . '/rrdtool', 'owned executable fixture');
            chmod($this->directory . '/rrdtool', 0700);
            foreach ([[], ['path_rrdtool' => $this->directory . '/rrdtool'], ['path_php_binary' => '0', 'path_cactilog' => 'saved.log', 'path_stderrlog' => '']] as $catalogOptions) {
                self::$catalogOptions = $catalogOptions;
                expect($paths->definitions($GLOBALS['config'], $GLOBALS['settings']))->toBe(\installer_before_install_file_paths());
                expect(\install_file_paths())->toBe(\installer_before_install_file_paths());
            }
            foreach (['unix', 'win32'] as $os) {
                putenv('PATH=first\\path;second\\path');
                expect($paths->searchPaths($os, $this->directory))->toBe(\installer_before_find_search_paths($os));
            }
            expect($paths->tool('sendmail', ['unix' => '/mail'], ['cacti_server_os' => 'win32'], []))->toBe(false);
            expect($paths->bestPath('definitely-not-installed', 'unix'))->toBe('');
        } finally {
            putenv($beforePath === false ? 'PATH' : 'PATH=' . $beforePath);
            putenv($beforeBindir === false ? 'PHP_BINDIR' : 'PHP_BINDIR=' . $beforeBindir);
        }
    });
});

/** Windows and BSD overrides take precedence even over a saved binary path. */
test('platform overrides use the injected filesystem', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $files = $this->createMock(Filesystem::class);
        $files->method('exists')->willReturnCallback(static fn(string $path): bool => in_array($path, ['d:/xampp/php/php.exe', '/usr/local/bin/spine'], true));
        $paths = new InstallerToolPaths(new NativeInstallerFunctions(), $files);
        $settings = ['path' => ['path_spine_config' => ['default' => ''], 'path_cactilog' => ['default' => ''], 'path_stderrlog' => ['default' => '']]];
        $windows = $paths->definitions(['base_path' => $this->directory, 'cacti_server_os' => 'win32'], $settings);
        expect($windows['path_php_binary']['default'])->toBe('d:/xampp/php/php.exe');
        $this->assertArrayNotHasKey('settings_sendmail_path', $windows);
        $unix = $paths->definitions(['base_path' => $this->directory, 'cacti_server_os' => 'unix'], $settings);
        expect($unix['path_spine']['default'])->toBe('/usr/local/bin/spine');
    });
});

/** Metadata read failure remains distinct from a successful empty conversion list. */
test('table catalog rejects failed reads and preserves conversion reasons', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $catalog = new InstallerTableCatalog(new NativeInstallerFunctions());
        self::$tables = false;
        expect($catalog->tables())->toBeFalse();
        self::$tables = [];
        expect($catalog->tables())->toBe([]);
        foreach (['not-a-list', [42]] as $malformed) {
            self::$tables = $malformed;
            try {
                $catalog->tables();
                $this->fail('Malformed native table catalog accepted.');
            } catch (\RuntimeException $error) {
                expect($error->getMessage())->toContain('installation table');
            }
        }

        self::$tables = ['host'];
        foreach ([false] as $row) {
            self::$tableRow = $row;
            try {
                $catalog->tables();
                $this->fail('Failed read became a conversion plan.');
            } catch (\RuntimeException $error) {
                expect($error->getMessage())->toContain('could not be read');
            }
        }
        foreach ([['utf8mb4_unicode_ci', 'InnoDB', 'Dynamic', false], ['latin1_swedish_ci', 'InnoDB', 'Dynamic', true],
            ['utf8mb4_unicode_ci', 'MyISAM', 'Fixed', true], ['utf8mb4_unicode_ci', 'InnoDB', 'Compact', true]] as [$collation, $engine, $format, $needs]) {
            self::$tableRow = ['Collation' => $collation, 'Engine' => $engine, 'Row_format' => $format, 'Rows' => 0];
            $result = $catalog->tables();
            expect(isset($result['host']))->toBe($needs);
            if ($needs) {
                expect($result['host'])->toBe(['Name' => 'host', 'Collation' => $collation, 'Engine' => $engine, 'Rows' => 0, 'Row_format' => $format]);
            }
            expect(\install_setup_get_tables())->toBe($result);
        }
    });
});

/** Native SHOW metadata selects an exact identity, not a LIKE wildcard match. */
test('table catalog uses the actual selected database and exact table names', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
            $this->markTestSkipped('An explicitly configured disposable MySQL/MariaDB server is required.');
        }
        $database = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]);
        $schema = 'installer_catalog_' . bin2hex(random_bytes(10));
        $database->exec('CREATE DATABASE ' . $schema);
        try {
            $database->exec('USE ' . $schema);
            $database->exec('CREATE TABLE exact_name (id INT) ENGINE=InnoDB ROW_FORMAT=DYNAMIC COLLATE=utf8mb4_unicode_ci');
            $database->exec('CREATE TABLE exactXname (id INT) ENGINE=MyISAM COLLATE=latin1_swedish_ci');
            self::$database = $database;
            self::$tables = ['exact_name', 'exactXname', 'created_by_later_upgrade'];
            $rows = (new InstallerTableCatalog(new NativeInstallerFunctions()))->tables();
            expect(array_keys($rows))->toBe(['exactXname']);
            expect($rows['exactXname']['Engine'])->toBe('MyISAM');
            expect($rows['exactXname']['Collation'])->toBe('latin1_swedish_ci');
            expect($database->inTransaction())->toBeFalse();
        } finally {
            $database->exec('DROP DATABASE ' . $schema);
            self::$database = null;
        }
    });
});
