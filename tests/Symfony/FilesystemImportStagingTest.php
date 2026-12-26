<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\FilesystemImportStaging;

use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Kadupul\Platform\Infrastructure\Package\FilesystemImportStaging;
use Kadupul\Platform\Infrastructure\Package\ImportStagingFault;

// Loaded with the test classes, before any test stages a file, so the staging class's calls resolve to these.
require_once __DIR__ . '/import_staging_filesystem_functions.php';

// Staged uploads are private to the account and kind that staged them, expire, and are never followed through links.

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/kadupul-import-staging-' . bin2hex(random_bytes(8));
    mkdir($this->root, 0700);
    $this->directory = $this->root . '/staging';
});

afterEach(function (): void {
    ImportStagingFault::$function = null;
    foreach ([$this->directory, $this->root] as $directory) {
        foreach (glob($directory . '/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            if (in_array(basename($entry), ['.', '..'], true)) {
                continue;
            }
            is_dir($entry) && !is_link($entry) ? rmdir($entry) : unlink($entry);
        }
    }
    rmdir($this->root);
});

test('an upload is private to its account and kind', function (): void {
    $staging = new FilesystemImportStaging($this->directory);
    $token = $staging->stage(42, ImportKind::Package, "bytes\0with binary");

    expect($token)->toMatch('/\A[0-9a-f]{32}\z/')
        ->and(fileperms($this->directory) & 0777)->toBe(0700);
    $path = $staging->path(42, ImportKind::Package, $token);
    expect($path)->not->toBeNull()
        ->and(fileperms($path) & 0777)->toBe(0600)
        ->and(file_get_contents($path))->toBe("bytes\0with binary")
        ->and($staging->path(43, ImportKind::Package, $token))->toBeNull()
        ->and($staging->path(42, ImportKind::Template, $token))->toBeNull()
        ->and($staging->path(0, ImportKind::Package, $token))->toBeNull();
    foreach (['', '../' . $token, strtoupper($token), $token . "\n", str_repeat('a', 31)] as $invalid) {
        expect($staging->path(42, ImportKind::Package, $invalid))->toBeNull(var_export($invalid, true));
    }

    $staging->discard(43, ImportKind::Package, $token);
    expect($path)->toBeFile();
    $staging->discard(42, ImportKind::Package, $token);
    expect($path)->not->toBeFile()
        ->and($staging->path(42, ImportKind::Package, $token))->toBeNull()
        ->and($staging->stage(42, ImportKind::Package, 'again'))->not->toBe($token);
});

test('an upload is claimed once and released for a retry', function (): void {
    $staging = new FilesystemImportStaging($this->directory);
    $token = $staging->stage(42, ImportKind::Template, 'staged');
    $staged = (string) $staging->path(42, ImportKind::Template, $token);

    expect($staging->claim(43, ImportKind::Template, $token))->toBeNull()
        ->and($staging->claim(42, ImportKind::Package, $token))->toBeNull();
    $claimed = $staging->claim(42, ImportKind::Template, $token);
    expect($claimed)->not->toBeNull()
        ->and(file_get_contents($claimed))->toBe('staged')
        ->and($staged)->not->toBeFile();
    // A second confirm of the same token, even from another process, finds nothing to import.
    expect((new FilesystemImportStaging($this->directory))->claim(42, ImportKind::Template, $token))->toBeNull()
        ->and($staging->path(42, ImportKind::Template, $token))->toBeNull();

    $staging->release(43, ImportKind::Template, $token);
    expect($claimed)->toBeFile();
    $staging->release(42, ImportKind::Template, $token);
    expect($staging->path(42, ImportKind::Template, $token))->toBe($staged)
        ->and($claimed)->not->toBeFile();

    expect($staging->claim(42, ImportKind::Template, $token))->toBe($claimed);
    $staging->discard(42, ImportKind::Template, $token);
    expect($claimed)->not->toBeFile()
        ->and($staging->claim(42, ImportKind::Template, $token))->toBeNull();
    $staging->release(42, ImportKind::Template, $token);
    expect($staging->path(42, ImportKind::Template, $token))->toBeNull();
});

test('an abandoned claim is swept after the worker could have finished', function (): void {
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
    expect($recentClaim)->toBeFile()
        ->and($oldClaim)->not->toBeFile();
});

test('an expired upload is gone and only own files are swept', function (): void {
    $staging = new FilesystemImportStaging($this->directory, 60);
    $old = $staging->stage(42, ImportKind::Template, 'old');
    $oldPath = (string) $staging->path(42, ImportKind::Template, $old);
    touch($oldPath, time() - 120);
    $foreign = $this->directory . '/notes.upload';
    file_put_contents($foreign, 'keep');
    touch($foreign, time() - 120);
    clearstatcache();

    expect($staging->path(42, ImportKind::Template, $old))->toBeNull();
    $staging->stage(42, ImportKind::Template, 'new');
    expect($oldPath)->not->toBeFile()
        ->and($foreign)->toBeFile();
});

test('the sweep does not need glob brace', function (): void {
    // Alpine's musl libc has no GLOB_BRACE, so PHP does not define the constant there and staging would fail on every upload.
    $source = file_get_contents(dirname(__DIR__, 2) . '/src/Platform/Infrastructure/Package/FilesystemImportStaging.php');
    expect($source)->toBeString()
        ->and(str_replace('GLOB_BRACE is not defined', '', $source))->not->toContain('GLOB_BRACE');
});

test('links are never followed', function (): void {
    $staging = new FilesystemImportStaging($this->directory);
    $token = $staging->stage(42, ImportKind::Template, 'staged');
    $path = (string) $staging->path(42, ImportKind::Template, $token);
    $target = $this->root . '/target';
    file_put_contents($target, 'outside');
    unlink($path);
    symlink($target, $path);

    expect($staging->path(42, ImportKind::Template, $token))->toBeNull()
        ->and($staging->claim(42, ImportKind::Template, $token))->toBeNull();
    $staging->discard(42, ImportKind::Template, $token);
    expect($target)->toBeFile();
    unlink($path);

    $linked = $this->root . '/linked';
    symlink($this->directory, $linked);
    $linkedStaging = new FilesystemImportStaging($linked);
    expect($linkedStaging->path(42, ImportKind::Template, $token))->toBeNull();
    $this->expectException(\RuntimeException::class);
    $linkedStaging->stage(42, ImportKind::Template, 'bytes');
});

dataset('staging failures', function (): iterable {
    yield 'the file cannot be created' => ['fopen', false];
    yield 'its mode cannot be restricted' => ['chmod', false];
    yield 'a write fails' => ['fwrite', false];
    yield 'a write accepts nothing, as on a full volume' => ['fwrite', 0];
    yield 'the bytes cannot be flushed' => ['fflush', false];
});

test('a failed write stages nothing and leaves no partial file', function (string $function, int|false $result): void {
    $staging = new FilesystemImportStaging($this->directory);
    $kept = $staging->stage(42, ImportKind::Template, 'kept');
    ImportStagingFault::$function = $function;
    ImportStagingFault::$result = $result;

    expect(fn() => $staging->stage(42, ImportKind::Template, 'bytes that do not reach the volume'))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Unable to stage the upload.');
    }, message: 'A failed write was reported as staged.');
    expect(ImportStagingFault::$function)->toBeNull('The staging class made the call that was asked to fail');
    // Only the earlier upload remains: nothing truncated is left for a later confirm to import.
    expect(glob($this->directory . '/*'))->toBe([(string) $staging->path(42, ImportKind::Template, $kept)])
        ->and(file_get_contents((string) $staging->path(42, ImportKind::Template, $kept)))->toBe('kept');
})->with('staging failures');

test('a short write is continued until every byte is staged', function (): void {
    $staging = new FilesystemImportStaging($this->directory);
    ImportStagingFault::$function = 'fwrite';
    ImportStagingFault::$result = 3;

    $token = $staging->stage(42, ImportKind::Package, "bytes\0sent in two writes");

    expect(ImportStagingFault::$function)->toBeNull()
        ->and(file_get_contents((string) $staging->path(42, ImportKind::Package, $token)))->toBe("bytes\0sent in two writes");
});

test('a claim that cannot move the upload leaves it staged', function (): void {
    $staging = new FilesystemImportStaging($this->directory);
    $token = $staging->stage(42, ImportKind::Template, 'staged');
    $staged = (string) $staging->path(42, ImportKind::Template, $token);
    ImportStagingFault::$function = 'rename';

    expect($staging->claim(42, ImportKind::Template, $token))->toBeNull()
        ->and(ImportStagingFault::$function)->toBeNull()
        ->and(glob($this->directory . '/*'))->toBe([$staged], 'Nothing was claimed, so the upload can still be confirmed')
        ->and($staging->claim(42, ImportKind::Template, $token))->toBe(substr($staged, 0, -strlen('upload')) . 'claimed');
});

test('release and discard ignore an account or token this class never issued', function (): void {
    $staging = new FilesystemImportStaging($this->directory);
    $token = $staging->stage(42, ImportKind::Template, 'staged');
    $claimed = (string) $staging->claim(42, ImportKind::Template, $token);

    foreach ([[0, $token], [42, '../' . $token], [42, strtoupper($token)], [42, '']] as [$actor, $invalid]) {
        $staging->release($actor, ImportKind::Template, $invalid);
        $staging->discard($actor, ImportKind::Template, $invalid);
    }
    expect(glob($this->directory . '/*'))->toBe([$claimed]);

    // Before anything was staged there is no directory to look in.
    $unused = new FilesystemImportStaging($this->root . '/unused');
    $unused->release(42, ImportKind::Template, $token);
    $unused->discard(42, ImportKind::Template, $token);
    expect($this->root . '/unused')->not->toBeDirectory();
});

test('a directory that cannot be created refuses to stage', function (): void {
    // A regular file stands where the parent directory would be.
    expect(file_put_contents($this->root . '/occupied', 'not a directory'))->not->toBeFalse();

    expect(fn() => (new FilesystemImportStaging($this->root . '/occupied/staging'))->stage(42, ImportKind::Template, 'bytes'))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Unable to stage the upload.');
    }, message: 'An upload was staged under a regular file.');
    expect(file_get_contents($this->root . '/occupied'))->toBe('not a directory');
});

test('an unwritable directory refuses to stage', function (): void {
    mkdir($this->directory, 0500);
    if (is_writable($this->directory)) {
        chmod($this->directory, 0700);
        $this->markTestSkipped('Permissions are not enforced for this user.');
    }
    try {
        $this->expectExceptionObject(new \RuntimeException('Unable to stage the upload.'));
        (new FilesystemImportStaging($this->directory))->stage(42, ImportKind::Template, 'bytes');
    } finally {
        chmod($this->directory, 0700);
    }
});
