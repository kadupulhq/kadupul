<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\TwoFactorKeyFile;

use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;
use Kadupul\IdentityAccess\Infrastructure\Crypto\SodiumSecretCipher;
use Kadupul\IdentityAccess\Infrastructure\Crypto\TwoFactorKeyFile;
use Kadupul\IdentityAccess\Infrastructure\Legacy\TwoFactorKeyProvisioning;
use Symfony\Component\Filesystem\Filesystem;

use function Kadupul\Tests\isolated;

// The dedicated key file and the authenticated encryption of stored secrets.

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/two-factor-key-' . bin2hex(random_bytes(6));
    mkdir($this->directory, 0o700);
    $this->root = dirname(__DIR__, 3);
});

afterEach(function (): void {
    (new Filesystem())->remove($this->directory);
});

test('generate creates a private key once and never replaces it', function (): void {
    $file = new TwoFactorKeyFile($this->directory . '/keys/two-factor.key', $this->root);

    expect($file->generate())->toBeTrue()
        ->and(fileperms($this->directory . '/keys') & 0o777)->toBe(0o700)
        ->and(fileperms($file->path()) & 0o777)->toBe(0o600);
    $contents = (string) file_get_contents($file->path());
    expect($contents)->toMatch('#\Akadupul-two-factor-key v1 [A-Za-z0-9+/]{43}=\n\z#')
        ->and($file->generate())->toBeFalse()
        ->and(file_get_contents($file->path()))->toBe($contents)
        ->and(glob($this->directory . '/keys/{,.}*two-factor*', GLOB_BRACE))->toBe([$file->path()], 'no temporary file is left');
});

test('a missing unreadable or invalid key fails closed', function (): void {
    $path = $this->directory . '/two-factor.key';
    $cipher = new SodiumSecretCipher(new TwoFactorKeyFile($path, $this->root));
    assertUnavailable(static fn() => $cipher->encrypt('secret', 1), 'missing or unreadable');

    file_put_contents($path, 'kadupul-two-factor-key v1 ' . base64_encode(random_bytes(32)) . "\n");
    chmod($path, 0o604);
    assertUnavailable(static fn() => $cipher->encrypt('secret', 1), 'accessible to other users');
    chmod($path, 0o640);
    assertUnavailable(static fn() => $cipher->encrypt('secret', 1), 'or its group');

    chmod($path, 0o600);
    file_put_contents($path, 'kadupul-two-factor-key v1 ' . base64_encode(random_bytes(16)) . "\n");
    assertUnavailable(static fn() => $cipher->encrypt('secret', 1), 'does not hold a valid key');

    file_put_contents($path, base64_encode(random_bytes(32)));
    assertUnavailable(static fn() => $cipher->encrypt('secret', 1), 'not a key file');
});

test('a key inside the installation or document root or a relative path is refused', function (): void {
    assertUnavailable(fn() => (new TwoFactorKeyFile($this->root . '/include/two-factor.key', $this->root))->generate(), 'outside the installation');
    assertUnavailable(fn() => (new TwoFactorKeyFile($this->directory . '/web/x/two-factor.key', '/nonexistent', $this->directory . '/web'))->generate(), 'outside the installation');
    assertUnavailable(fn() => (new TwoFactorKeyFile('two-factor.key', $this->root))->generate(), 'absolute path');
    assertUnavailable(fn() => (new TwoFactorKeyFile($this->directory . '/new/../../' . basename($this->root) . '/x/two-factor.key', $this->root))->generate(), '. or .. components');
    expect($this->directory . '/new')->not->toBeDirectory()
        ->and($this->root . '/include/two-factor.key')->not->toBeFile();

    // A symbolic link in a parent that does not exist yet is resolved first.
    symlink($this->root, $this->directory . '/into-root');
    assertUnavailable(fn() => (new TwoFactorKeyFile($this->directory . '/into-root/new-directory/two-factor.key', $this->root))->generate(), 'outside the installation');
    expect($this->root . '/new-directory')->not->toBeDirectory();

    // A symbolic link that resolves into the installation is refused when read.
    $file = new TwoFactorKeyFile($this->directory . '/link.key', $this->root);
    symlink($this->root . '/include/config.php.dist', $this->directory . '/link.key');
    assertUnavailable(static fn() => $file->keys(), 'outside the installation');
});

test('secrets are bound to their account and to the key', function (): void {
    $file = new TwoFactorKeyFile($this->directory . '/two-factor.key', $this->root);
    $file->generate();
    $cipher = new SodiumSecretCipher($file);

    $first = $cipher->encrypt('0123456789abcdefghij', 7);
    expect($cipher->encrypt('0123456789abcdefghij', 7))->not->toBe($first, 'a fresh nonce each time')
        ->and($first)->not->toContain('0123456789abcdefghij')
        ->and($cipher->decrypt($first, 7))->toBe('0123456789abcdefghij')
        ->and($cipher->isCurrent($first))->toBeTrue();
    assertUnavailable(static fn() => $cipher->decrypt($first, 8), 'did not decrypt for its account');
    $tampered = $first;
    $tampered[strlen($tampered) - 1] = chr(ord($tampered[strlen($tampered) - 1]) ^ 1);
    assertUnavailable(static fn() => $cipher->decrypt($tampered, 7), 'did not decrypt');
    assertUnavailable(static fn() => $cipher->decrypt('short', 7), 'malformed');

    // Another key cannot read it, and says so rather than returning garbage.
    rename($file->path(), $this->directory . '/old.key');
    $file->generate();
    $file->reload();
    assertUnavailable(static fn() => $cipher->decrypt($first, 7), 'not in the key file');
});

test('a rotation encrypts with the next key and reads both until it completes', function (): void {
    $file = new TwoFactorKeyFile($this->directory . '/two-factor.key', $this->root);
    $file->generate();
    $cipher = new SodiumSecretCipher($file);
    $old = $cipher->encrypt('secret-under-the-old-key', 3);

    $file->prepareRotation();
    expect($file->rotationInProgress())->toBeTrue()
        ->and(fileperms($file->path() . TwoFactorKeyFile::NEXT_SUFFIX) & 0o777)->toBe(0o600);
    $new = $cipher->encrypt('secret-under-the-new-key', 4);
    expect($cipher->isCurrent($old))->toBeFalse()
        ->and($cipher->isCurrent($new))->toBeTrue()
        ->and($cipher->decrypt($old, 3))->toBe('secret-under-the-old-key');

    $next = (string) file_get_contents($file->path() . TwoFactorKeyFile::NEXT_SUFFIX);
    $file->prepareRotation();
    expect(file_get_contents($file->path() . TwoFactorKeyFile::NEXT_SUFFIX))->toBe($next, 'a resumed rotation keeps its next key');

    $file->completeRotation();
    expect($file->rotationInProgress())->toBeFalse()
        ->and(file_get_contents($file->path()))->toBe($next)
        ->and($cipher->decrypt($new, 4))->toBe('secret-under-the-new-key');
    assertUnavailable(static fn() => $cipher->decrypt($old, 3), 'not in the key file');
});

test('a rotation that cannot replace the old key keeps it and can be completed later', function (): void {
    requireFilePermissions();
    $file = new TwoFactorKeyFile($this->directory . '/keys/two-factor.key', $this->root);
    $file->generate();
    $old = (string) file_get_contents($file->path());
    $file->prepareRotation();
    $next = (string) file_get_contents($file->path() . TwoFactorKeyFile::NEXT_SUFFIX);

    chmod($this->directory . '/keys', 0o500);
    try {
        assertUnavailable(static fn() => $file->completeRotation(), 'the old key is unchanged');
    } finally {
        chmod($this->directory . '/keys', 0o700);
    }

    expect(file_get_contents($file->path()))->toBe($old)
        ->and($file->rotationInProgress())->toBeTrue();
    $file->completeRotation();
    expect(file_get_contents($file->path()))->toBe($next);
});

test('a key is not created in a directory that cannot be written', function (): void {
    requireFilePermissions();
    mkdir($this->directory . '/read-only', 0o500);
    $file = new TwoFactorKeyFile($this->directory . '/read-only/two-factor.key', $this->root);

    assertUnavailable(static fn() => $file->generate(), 'could not be written in');
    expect($file->path())->not->toBeFile();

    $nested = new TwoFactorKeyFile($this->directory . '/read-only/keys/two-factor.key', $this->root);
    assertUnavailable(static fn() => $nested->generate(), 'could not be created');
    expect($this->directory . '/read-only/keys')->not->toBeDirectory();
});

test('a short write leaves no key and no temporary file', function (): void {
    isolated(function (): void {
        // A full disk, as the file size limit makes every write to the new file fail.
        [$soft, $hard] = [posix_getrlimit()['soft filesize'], posix_getrlimit()['hard filesize']];
        pcntl_signal(SIGXFSZ, SIG_IGN);
        expect(posix_setrlimit(POSIX_RLIMIT_FSIZE, 0, $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard))->toBeTrue();
        $file = new TwoFactorKeyFile($this->directory . '/two-factor.key', $this->root);
        try {
            assertUnavailable(static fn() => $file->generate(), 'could not be written in');
        } finally {
            posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $soft, $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard);
        }

        expect(glob($this->directory . '/{,.}*two-factor*', GLOB_BRACE))->toBe([]);
    });
});

test('a rotation refuses a next key path that is a link', function (): void {
    $file = new TwoFactorKeyFile($this->directory . '/two-factor.key', $this->root);
    $file->generate();
    // A dangling link is not a key, and a new key is never written through it.
    symlink($this->directory . '/elsewhere.key', $file->path() . TwoFactorKeyFile::NEXT_SUFFIX);

    assertUnavailable(static fn() => $file->prepareRotation(), 'could not be stored at');
    expect($this->directory . '/elsewhere.key')->not->toBeFile()
        ->and(glob($this->directory . '/{,.}*two-factor*', GLOB_BRACE))->toBe([$file->path(), $file->path() . TwoFactorKeyFile::NEXT_SUFFIX]);
});

function requireFilePermissions(): void
{
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        test()->markTestSkipped('Directory permissions do not restrict root.');
    }
}

test('a key root creates is reported and one another account creates is not', function (): void {
    $message = TwoFactorKeyProvisioning::provision($this->directory . '/root.key', $this->root, 0);
    expect($message)->toContain('was created by root')
        ->toContain($this->directory . '/root.key');
    // Nothing was created the second time, so there is nothing to warn about.
    expect(TwoFactorKeyProvisioning::provision($this->directory . '/root.key', $this->root, 0))->toBe('')
        ->and(TwoFactorKeyProvisioning::provision($this->directory . '/web.key', $this->root, 33))->toBe('')
        ->and(TwoFactorKeyFile::runsAsRoot(0))->toBeTrue()
        ->and(TwoFactorKeyFile::runsAsRoot(33))->toBeFalse();
});

test('installation provisioning creates the key or reports how to', function (): void {
    expect(TwoFactorKeyProvisioning::provision($this->directory . '/provisioned.key', $this->root))->toBe('')
        ->and(fileperms($this->directory . '/provisioned.key') & 0o777)->toBe(0o600)
        ->and(TwoFactorKeyProvisioning::provision($this->directory . '/provisioned.key', $this->root))->toBe('');

    $message = TwoFactorKeyProvisioning::provision($this->root . '/two-factor.key', $this->root);
    expect($message)->toContain('kadupul:security:two-factor-key generate')
        ->and($this->root . '/two-factor.key')->not->toBeFile()
        ->and(TwoFactorKeyFile::configuredPath(null))->toBe(TwoFactorKeyFile::DEFAULT_PATH)
        ->and(TwoFactorKeyFile::configuredPath('  '))->toBe(TwoFactorKeyFile::DEFAULT_PATH);
});

test('installation provisioning reads config php and skips collectors', function (): void {
    $key = $this->directory . '/from-config.key';
    $installation = $this->directory . '/installation';
    mkdir($installation, 0o700);
    expect(TwoFactorKeyProvisioning::forInstallation($installation))->toContain('include/config.php could not be read');

    mkdir($installation . '/include', 0o700, true);
    file_put_contents($installation . '/include/config.php', "<?php\n\$poller_id = 2;\n\$path_two_factor_key = " . var_export($key, true) . ";\n");
    expect(TwoFactorKeyProvisioning::forInstallation($installation))->toBe('')
        ->and($key)->not->toBeFile('a remote collector receives the primary key; it never creates one');

    file_put_contents($installation . '/include/config.php', "<?php\n\$poller_id = 'remote';\n\$path_two_factor_key = " . var_export($key, true) . ";\n");
    expect(TwoFactorKeyProvisioning::forInstallation($installation))->toBe('')
        ->and($key)->not->toBeFile('global.php treats a non-numeric collector ID as a collector too');

    file_put_contents($installation . '/include/config.php', "<?php\n\$poller_id = 1;\n\$path_two_factor_key = " . var_export($key, true) . ";\n");
    expect(TwoFactorKeyProvisioning::forInstallation($installation))->toBe('')
        ->and(fileperms($key) & 0o777)->toBe(0o600);
});

/** @param \Closure(): mixed $operation */
function assertUnavailable(\Closure $operation, string $message): void
{
    expect(fn() => $operation())->toThrow(function (TwoFactorUnavailable $error) use (&$message): void {
        expect($error->getMessage())->toContain($message);
    }, message: 'Expected the second factor to be unavailable: ' . $message);
}
