<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Kadupul\Platform\Infrastructure\Package\FilesystemImportStaging;
use PHPUnit\Framework\TestCase;

/** Staged uploads are private to the account and kind that staged them, expire, and are never followed through links. */
final class FilesystemImportStagingTest extends TestCase
{
    private string $root;
    private string $directory;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kadupul-import-staging-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->directory = $this->root . '/staging';
    }

    protected function tearDown(): void
    {
        foreach ([$this->directory, $this->root] as $directory) {
            foreach (glob($directory . '/{,.}*', GLOB_BRACE) ?: [] as $entry) {
                if (in_array(basename($entry), ['.', '..'], true)) {
                    continue;
                }
                is_dir($entry) && !is_link($entry) ? rmdir($entry) : unlink($entry);
            }
        }
        rmdir($this->root);
    }

    public function testAnUploadIsPrivateToItsAccountAndKind(): void
    {
        $staging = new FilesystemImportStaging($this->directory);
        $token = $staging->stage(42, ImportKind::Package, "bytes\0with binary");

        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $token);
        self::assertSame(0700, fileperms($this->directory) & 0777);
        $path = $staging->path(42, ImportKind::Package, $token);
        self::assertNotNull($path);
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame("bytes\0with binary", file_get_contents($path));
        self::assertNull($staging->path(43, ImportKind::Package, $token));
        self::assertNull($staging->path(42, ImportKind::Template, $token));
        self::assertNull($staging->path(0, ImportKind::Package, $token));
        foreach (['', '../' . $token, strtoupper($token), $token . "\n", str_repeat('a', 31)] as $invalid) {
            self::assertNull($staging->path(42, ImportKind::Package, $invalid), var_export($invalid, true));
        }

        $staging->discard(43, ImportKind::Package, $token);
        self::assertFileExists($path);
        $staging->discard(42, ImportKind::Package, $token);
        self::assertFileDoesNotExist($path);
        self::assertNull($staging->path(42, ImportKind::Package, $token));
        self::assertNotSame($token, $staging->stage(42, ImportKind::Package, 'again'));
    }

    public function testAnUploadIsClaimedOnceAndReleasedForARetry(): void
    {
        $staging = new FilesystemImportStaging($this->directory);
        $token = $staging->stage(42, ImportKind::Template, 'staged');
        $staged = (string) $staging->path(42, ImportKind::Template, $token);

        self::assertNull($staging->claim(43, ImportKind::Template, $token));
        self::assertNull($staging->claim(42, ImportKind::Package, $token));
        $claimed = $staging->claim(42, ImportKind::Template, $token);
        self::assertNotNull($claimed);
        self::assertSame('staged', file_get_contents($claimed));
        self::assertFileDoesNotExist($staged);
        // A second confirm of the same token, even from another process, finds nothing to import.
        self::assertNull((new FilesystemImportStaging($this->directory))->claim(42, ImportKind::Template, $token));
        self::assertNull($staging->path(42, ImportKind::Template, $token));

        $staging->release(43, ImportKind::Template, $token);
        self::assertFileExists($claimed);
        $staging->release(42, ImportKind::Template, $token);
        self::assertSame($staged, $staging->path(42, ImportKind::Template, $token));
        self::assertFileDoesNotExist($claimed);

        self::assertSame($claimed, $staging->claim(42, ImportKind::Template, $token));
        $staging->discard(42, ImportKind::Template, $token);
        self::assertFileDoesNotExist($claimed);
        self::assertNull($staging->claim(42, ImportKind::Template, $token));
        $staging->release(42, ImportKind::Template, $token);
        self::assertNull($staging->path(42, ImportKind::Template, $token));
    }

    public function testAnAbandonedClaimIsSweptAfterTheWorkerCouldHaveFinished(): void
    {
        $staging = new FilesystemImportStaging($this->directory, 60);
        $recent = $staging->stage(42, ImportKind::Package, 'recent');
        $recentClaim = (string) $staging->claim(42, ImportKind::Package, $recent);
        $old = $staging->stage(42, ImportKind::Package, 'old');
        $oldClaim = (string) $staging->claim(42, ImportKind::Package, $old);
        // Older than the upload lifetime, but not older than the lifetime plus the worker's time.
        touch($recentClaim, time() - 120);
        touch($oldClaim, time() - 3600);
        clearstatcache();

        $staging->stage(42, ImportKind::Package, 'new');
        self::assertFileExists($recentClaim);
        self::assertFileDoesNotExist($oldClaim);
    }

    public function testAnExpiredUploadIsGoneAndOnlyOwnFilesAreSwept(): void
    {
        $staging = new FilesystemImportStaging($this->directory, 60);
        $old = $staging->stage(42, ImportKind::Template, 'old');
        $oldPath = (string) $staging->path(42, ImportKind::Template, $old);
        touch($oldPath, time() - 120);
        $foreign = $this->directory . '/notes.upload';
        file_put_contents($foreign, 'keep');
        touch($foreign, time() - 120);
        clearstatcache();

        self::assertNull($staging->path(42, ImportKind::Template, $old));
        $staging->stage(42, ImportKind::Template, 'new');
        self::assertFileDoesNotExist($oldPath);
        self::assertFileExists($foreign);
    }

    public function testTheSweepDoesNotNeedGlobBrace(): void
    {
        // Alpine's musl libc has no GLOB_BRACE, so PHP does not define the constant there and staging would fail on every upload.
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Platform/Infrastructure/Package/FilesystemImportStaging.php');
        self::assertIsString($source);
        self::assertStringNotContainsString('GLOB_BRACE', str_replace('GLOB_BRACE is not defined', '', $source));
    }

    public function testLinksAreNeverFollowed(): void
    {
        $staging = new FilesystemImportStaging($this->directory);
        $token = $staging->stage(42, ImportKind::Template, 'staged');
        $path = (string) $staging->path(42, ImportKind::Template, $token);
        $target = $this->root . '/target';
        file_put_contents($target, 'outside');
        unlink($path);
        symlink($target, $path);

        self::assertNull($staging->path(42, ImportKind::Template, $token));
        self::assertNull($staging->claim(42, ImportKind::Template, $token));
        $staging->discard(42, ImportKind::Template, $token);
        self::assertFileExists($target);
        unlink($path);

        $linked = $this->root . '/linked';
        symlink($this->directory, $linked);
        $linkedStaging = new FilesystemImportStaging($linked);
        self::assertNull($linkedStaging->path(42, ImportKind::Template, $token));
        $this->expectException(\RuntimeException::class);
        $linkedStaging->stage(42, ImportKind::Template, 'bytes');
    }

    public function testAnUnwritableDirectoryRefusesToStage(): void
    {
        mkdir($this->directory, 0500);
        if (is_writable($this->directory)) {
            chmod($this->directory, 0700);
            self::markTestSkipped('Permissions are not enforced for this user.');
        }
        try {
            $this->expectExceptionObject(new \RuntimeException('Unable to stage the upload.'));
            (new FilesystemImportStaging($this->directory))->stage(42, ImportKind::Template, 'bytes');
        } finally {
            chmod($this->directory, 0700);
        }
    }
}
