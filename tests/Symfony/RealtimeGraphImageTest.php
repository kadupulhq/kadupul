<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class RealtimeGraphImageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/realtime-graph-image-' . bin2hex(random_bytes(8));
        (new Filesystem())->mkdir([$this->directory . '/cache', $this->directory . '/private'], 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testTheImageIsOneEntryOfTheCacheDirectory(): void
    {
        self::assertSame($this->directory . '/cache/user_Ab-9_z_lgi_7.png', RealtimeGraphImage::path($this->directory . '/cache', 'Ab-9_z', 7));
    }

    public static function identities(): iterable
    {
        yield 'parent directory' => ['../private/secret', 7];
        yield 'absolute path' => ['/etc/passwd', 7];
        yield 'separator' => ['abc/def', 7];
        yield 'NUL byte' => ["abc\0", 7];
        yield 'trailing newline' => ["abc\n", 7];
        yield 'empty session hash' => ['', 7];
        yield 'oversized session hash' => [str_repeat('a', 65), 7];
        yield 'graph zero' => ['abc', 0];
        yield 'negative graph' => ['abc', -7];
    }

    #[DataProvider('identities')]
    public function testAnIdentityThatCouldLeaveTheCacheDirectoryIsRefused(string $hash, int $graph): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RealtimeGraphImage::path($this->directory . '/cache', $hash, $graph);
    }

    public function testOnlyARegularCacheFileIsRead(): void
    {
        $image = RealtimeGraphImage::path($this->directory . '/cache', 'abc', 7);
        self::assertNull(RealtimeGraphImage::read($image));
        file_put_contents($image, "image\0data");
        self::assertSame("image\0data", RealtimeGraphImage::read($image));

        file_put_contents($this->directory . '/private/secret', 'SECRET');
        $link = RealtimeGraphImage::path($this->directory . '/cache', 'abc', 8);
        symlink($this->directory . '/private/secret', $link);
        self::assertNull(RealtimeGraphImage::read($link));
        symlink($this->directory . '/private/missing', RealtimeGraphImage::path($this->directory . '/cache', 'abc', 9));
        self::assertNull(RealtimeGraphImage::read(RealtimeGraphImage::path($this->directory . '/cache', 'abc', 9)));
        self::assertNull(RealtimeGraphImage::read($this->directory . '/cache'));
    }
}
