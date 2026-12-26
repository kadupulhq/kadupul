<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyIncludePathResolver;

use Kadupul\Platform\Infrastructure\Legacy\LegacyIncludePathResolver;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

test('resolver preserves absolute then application relative lookup order', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-include-path-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();

    try {
        $filesystem->mkdir($root);
        $filesystem->dumpFile($root . '/assets/app.js', 'asset');
        $resolver = new LegacyIncludePathResolver($filesystem);

        expect($resolver->existingRelativePath($root . '/assets/app.js', $root))->toBe('assets/app.js')
            ->and($resolver->existingRelativePath('assets/app.js', $root))->toBe('assets/app.js')
            ->and($resolver->existingRelativePath('assets/app.js', $root . '/'))->toBe('assets/app.js')
            ->and($resolver->existingRelativePath('missing.js', $root))->toBeFalse();
    } finally {
        $filesystem->remove($root);
    }
});

test('resolver treats overlong absolute and relative paths as absent', function (): void {
    $resolver = new LegacyIncludePathResolver(new Filesystem());
    $longPath = str_repeat('a', PHP_MAXPATHLEN);

    expect($resolver->existingRelativePath($longPath, sys_get_temp_dir()))->toBeFalse()
        ->and($resolver->existingRelativePath(sys_get_temp_dir() . '/' . $longPath, sys_get_temp_dir()))->toBeFalse();
});

test('resolver stops after the first existing path', function (): void {
    $filesystem = $this->createMock(Filesystem::class);
    $filesystem->expects($this->once())->method('exists')->with('/application/app.js')->willReturn(true);

    expect((new LegacyIncludePathResolver($filesystem))->existingRelativePath('/application/app.js', '/application'))->toBe('app.js');
});

test('legacy wrapper keeps search order and notification behavior', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-include-wrapper-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();

    try {
        $filesystem->mkdir($root);
        $filesystem->dumpFile($root . '/app.js', 'asset');

        $source = file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php');
        expect($source)->toBeString();
        $script = 'require ' . var_export(dirname(__DIR__, 2) . '/include/vendor/autoload.php', true) . ';'
            . 'function debounce_run_notification($key) { return $GLOBALS["notify"] ?? false; }'
            . 'function cacti_log(...$arguments) { $GLOBALS["log"] = $arguments; }'
            . 'function admin_email(...$arguments) { $GLOBALS["email"] = $arguments; }'
            . 'function __($message, ...$arguments) { return $arguments ? vsprintf($message, $arguments) : $message; }'
            . 'eval(' . var_export(test_php_function_source($source, 'get_include_relpath'), true) . ');'
            . '$config = ["base_path" => ' . var_export($root, true) . '];'
            . '$absolute = get_include_relpath(' . var_export($root . '/app.js', true) . ');'
            . '$relative = get_include_relpath("app.js");'
            . '$GLOBALS["notify"] = false; $quietMissing = get_include_relpath("missing.js");'
            . '$numericMissing = get_include_relpath(123);'
            . '$GLOBALS["notify"] = true; $reportedMissing = get_include_relpath("missing.js");'
            . 'echo json_encode([$absolute, $relative, $quietMissing, $numericMissing, $reportedMissing, $GLOBALS["log"], $GLOBALS["email"]], JSON_THROW_ON_ERROR);';
        $process = new Process([PHP_BINARY, '-r', $script]);
        $process->run();

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
                'app.js',
                'app.js',
                '',
                '',
                'missing.js',
                [sprintf('WARNING: Key Kadupul Include File %s/missing.js missing.  Please locate and replace this file', $root), false, 'WEBUI'],
                [
                    'Kadupul System Warning',
                    sprintf('WARNING:  Key Kadupul Include File %s/missing.js missing.  Please locate and replace this file', $root),
                ],
            ]);
    } finally {
        $filesystem->remove($root);
    }
});

test('legacy wrapper keeps working before composer autoload is registered', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-preautoload-' . bin2hex(random_bytes(6));
    $filesystem = new Filesystem();

    try {
        $filesystem->mkdir($root);
        $filesystem->dumpFile($root . '/app.js', 'asset');
        $filesystem->dumpFile($root . '/outside/app.js', 'outside asset');
        $source = file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php');
        expect($source)->toBeString();
        $script = 'function debounce_run_notification($key) { return false; }'
            . 'eval(' . var_export(test_php_function_source($source, 'get_include_relpath'), true) . ');'
            . '$config = ["base_path" => ' . var_export($root, true) . '];'
            . '$absolute = get_include_relpath(' . var_export($root . '/app.js', true) . ');'
            . '$relative = get_include_relpath("app.js");'
            . '$config = ["base_path" => ' . var_export($root . '/outside', true) . '];'
            . '$outside = get_include_relpath(' . var_export($root . '/app.js', true) . ');'
            . 'echo json_encode([$absolute, $relative, $outside, get_include_relpath("missing.js")], JSON_THROW_ON_ERROR);';
        $process = new Process([PHP_BINARY, '-r', $script]);
        $process->run();

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe(['app.js', 'app.js', $root . '/app.js', '']);
    } finally {
        $filesystem->remove($root);
    }
});
