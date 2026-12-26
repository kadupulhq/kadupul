<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CompiledAssetManifest;

use Kadupul\Platform\Infrastructure\Asset\CompiledAssetManifest;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/kadupul-manifest-' . bin2hex(random_bytes(6));
    mkdir($this->directory);
});

afterEach(function (): void {
    foreach (glob($this->directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->directory);
});

test('mapped path resolves below the web root', function (): void {
    $manifest = manifest([
        'include/js/jquery.js' => '/assets/include/js/jquery-3Xa9fQ1.js',
        'include/themes/modern/main.css' => '/assets/include/themes/modern/main-p8d__QV.css',
    ]);

    expect($manifest->publicPath('include/js/jquery.js'))->toBe('public/assets/include/js/jquery-3Xa9fQ1.js')
        ->and($manifest->publicPath('include/themes/modern/main.css'))->toBe('public/assets/include/themes/modern/main-p8d__QV.css');
});

test('unmapped path has no compiled copy', function (): void {
    $manifest = manifest(['include/js/jquery.js' => '/assets/include/js/jquery-3Xa9fQ1.js']);

    expect($manifest->publicPath('include/themes/custom.css'))->toBeNull()
        ->and($manifest->publicPath(''))->toBeNull()
        ->and($manifest->publicPath('/include/js/jquery.js'))->toBeNull();
});

test('missing manifest has no compiled copies', function (): void {
    $manifest = new CompiledAssetManifest($this->directory . '/manifest.json', 'public');

    expect($manifest->publicPath('include/js/jquery.js'))->toBeNull();
});

dataset('unreadable manifests', function (): iterable {
    yield 'empty file' => [''];
    yield 'truncated JSON' => ['{"include/js/jquery.js": "/assets/include/js/jq'];
    yield 'list instead of map' => ['["/assets/include/js/jquery-3Xa9fQ1.js"]'];
    yield 'scalar' => ['"/assets/include/js/jquery-3Xa9fQ1.js"'];
    yield 'nested value' => ['{"include/js/jquery.js": {"path": "/assets/include/js/jquery-3Xa9fQ1.js"}}'];
});

test('unreadable manifest has no compiled copies', function (string $contents): void {
    file_put_contents($this->directory . '/manifest.json', $contents);
    $manifest = new CompiledAssetManifest($this->directory . '/manifest.json', 'public');

    expect($manifest->publicPath('include/js/jquery.js'))->toBeNull()
        ->and($manifest->publicPath('0'))->toBeNull();
})->with('unreadable manifests');

dataset('unsafe targets', function (): iterable {
    yield 'protocol-relative' => ['//cdn.example.com/jquery.js'];
    yield 'absolute URL' => ['https://cdn.example.com/jquery.js'];
    yield 'relative' => ['assets/include/js/jquery.js'];
    yield 'parent segment' => ['/assets/../include/config.php'];
    yield 'trailing parent segment' => ['/assets/include/..'];
    yield 'current segment' => ['/assets/./jquery.js'];
    yield 'attribute quote' => ["/assets/jquery.js' onerror='alert(1)"];
    yield 'query' => ['/assets/jquery.js?v=1'];
    yield 'backslash' => ['/assets\\jquery.js'];
    yield 'empty' => [''];
    yield 'number' => [42];
    yield 'trailing newline' => ["/assets/include/js/jquery.js\n"];
});

test('unsafe targets are ignored without dropping safe ones', function (mixed $target): void {
    $manifest = manifest([
        'include/js/jquery.js' => $target,
        'include/js/d3.js' => '/assets/include/js/d3-Ab_c9.js',
    ]);

    expect($manifest->publicPath('include/js/jquery.js'))->toBeNull()
        ->and($manifest->publicPath('include/js/d3.js'))->toBe('public/assets/include/js/d3-Ab_c9.js');
})->with('unsafe targets');

test('manifest is read once per instance', function (): void {
    $manifest = manifest(['include/js/jquery.js' => '/assets/include/js/jquery-3Xa9fQ1.js']);
    expect($manifest->publicPath('include/js/jquery.js'))->toBe('public/assets/include/js/jquery-3Xa9fQ1.js');

    unlink($this->directory . '/manifest.json');

    expect($manifest->publicPath('include/js/jquery.js'))->toBe('public/assets/include/js/jquery-3Xa9fQ1.js')
        ->and((new CompiledAssetManifest($this->directory . '/manifest.json', 'public'))->publicPath('include/js/jquery.js'))->toBeNull();
});

/** @param array<string, mixed> $entries */
function manifest(array $entries): CompiledAssetManifest
{
    file_put_contents(test()->directory . '/manifest.json', json_encode($entries, JSON_THROW_ON_ERROR));

    return new CompiledAssetManifest(test()->directory . '/manifest.json', 'public');
}
