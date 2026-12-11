<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * GHSA-pr9x: the package file diff reads the installed copy of a file named
 * by the package. The worker resolves that name only inside scripts/ or
 * resource/ (or a plugin's) under the base path. The production resolver and
 * the path helpers it uses are loaded from their source files.
 */

namespace Kadupul\Tests\Security\TemplateExchangeDiffPath;

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Kadupul\\Platform\\Infrastructure\\Package\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__, 3) . '/src/Platform/Infrastructure/Package/' . substr($class, strlen($prefix)) . '.php';
    }
});

$root = dirname(__DIR__, 3);
foreach ([['bin/legacy-template-exchange.php', 'template_exchange_installed_path'], ['lib/functions.php', 'validate_relative_path_within'], ['lib/functions.php', 'cacti_path_is_within']] as [$file, $function]) {
    $source = file_get_contents($root . '/' . $file);
    if (!is_string($source)) {
        throw new \RuntimeException('Unable to read ' . $file . '.');
    }
    eval('namespace ' . __NAMESPACE__ . '; ' . test_php_function_source($source, $function)); // nosemgrep: php.lang.security.eval-use.eval-use
}

function base(): string
{
    static $base = null;
    if ($base === null) {
        $base = sys_get_temp_dir() . '/kadupul-diff-path-' . bin2hex(random_bytes(6));
        foreach (['/scripts', '/resource/snmp_queries', '/plugins/thold/scripts', '/include', '/outside'] as $directory) {
            mkdir($base . $directory, 0700, true);
        }
        file_put_contents($base . '/scripts/ss_test.php', '<?php');
        file_put_contents($base . '/include/config.php', '<?php');
        file_put_contents($base . '/outside/secret.txt', 'secret');
        symlink($base . '/outside', $base . '/scripts/linked');
        symlink($base . '/include/config.php', $base . '/resource/config.xml');
        register_shutdown_function(static function () use ($base): void {
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                // Links are removed as entries; their targets are removed in their own place.
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($base);
        });
    }

    return $base;
}

test('names inside scripts or resource resolve within the base path', function (string $name, string $expected) {
    expect(template_exchange_installed_path($name, base()))->toBe(realpath(base()) . '/' . $expected);
})->with([
    ['scripts/ss_test.php', 'scripts/ss_test.php'],
    ['/scripts/ss_test.php', 'scripts/ss_test.php'],
    ['scripts\\ss_test.php', 'scripts/ss_test.php'],
    ['resource/snmp_queries/new.xml', 'resource/snmp_queries/new.xml'],
    ['plugins/thold/scripts/new.php', 'plugins/thold/scripts/new.php'],
]);

test('names outside the package directories or through links are refused', function (string $name) {
    expect(template_exchange_installed_path($name, base()))->toBeNull();
})->with([
    'include/config.php',
    'config.php',
    'scripts/../include/config.php',
    'resource/..\\include/config.php',
    'scripts/./ss_test.php',
    "scripts/ss_test.php\0.xml",
    'C:/scripts/ss_test.php',
    'plugins/../scripts/ss_test.php',
    'plugins/thold/include/x.php',
    'scripts/linked/secret.txt',
    'resource/config.xml',
    'scripts',
    '',
]);
