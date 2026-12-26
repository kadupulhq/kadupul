<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\RealtimeGraphImage;

use Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphImage;
use Symfony\Component\Filesystem\Filesystem;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/realtime-graph-image-' . bin2hex(random_bytes(8));
    (new Filesystem())->mkdir([$this->directory . '/cache', $this->directory . '/private'], 0700);
});

afterEach(function (): void {
    (new Filesystem())->remove($this->directory);
});

test('the image is one entry of the cache directory', function (): void {
    expect(RealtimeGraphImage::path($this->directory . '/cache', 'Ab-9_z', 7))->toBe($this->directory . '/cache/user_Ab-9_z_lgi_7.png');
});

dataset('identities', function (): iterable {
    yield 'parent directory' => ['../private/secret', 7];
    yield 'absolute path' => ['/etc/passwd', 7];
    yield 'separator' => ['abc/def', 7];
    yield 'NUL byte' => ["abc\0", 7];
    yield 'trailing newline' => ["abc\n", 7];
    yield 'empty session hash' => ['', 7];
    yield 'oversized session hash' => [str_repeat('a', 65), 7];
    yield 'graph zero' => ['abc', 0];
    yield 'negative graph' => ['abc', -7];
});

test('an identity that could leave the cache directory is refused', function (string $hash, int $graph): void {
    $this->expectException(\InvalidArgumentException::class);
    RealtimeGraphImage::path($this->directory . '/cache', $hash, $graph);
})->with('identities');

test('only a regular cache file is read', function (): void {
    $image = RealtimeGraphImage::path($this->directory . '/cache', 'abc', 7);
    expect(RealtimeGraphImage::read($image))->toBeNull();
    file_put_contents($image, "image\0data");
    expect(RealtimeGraphImage::read($image))->toBe("image\0data");

    file_put_contents($this->directory . '/private/secret', 'SECRET');
    $link = RealtimeGraphImage::path($this->directory . '/cache', 'abc', 8);
    symlink($this->directory . '/private/secret', $link);
    expect(RealtimeGraphImage::read($link))->toBeNull();
    symlink($this->directory . '/private/missing', RealtimeGraphImage::path($this->directory . '/cache', 'abc', 9));
    expect(RealtimeGraphImage::read(RealtimeGraphImage::path($this->directory . '/cache', 'abc', 9)))->toBeNull()
        ->and(RealtimeGraphImage::read($this->directory . '/cache'))->toBeNull();
});
