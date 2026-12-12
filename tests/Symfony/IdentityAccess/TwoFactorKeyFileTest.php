<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;
use Kadupul\IdentityAccess\Infrastructure\Crypto\SodiumSecretCipher;
use Kadupul\IdentityAccess\Infrastructure\Crypto\TwoFactorKeyFile;
use Kadupul\IdentityAccess\Infrastructure\Legacy\TwoFactorKeyProvisioning;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** The dedicated key file and the authenticated encryption of stored secrets. */
final class TwoFactorKeyFileTest extends TestCase
{
    private string $directory;
    private string $root;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/two-factor-key-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
        $this->root = dirname(__DIR__, 3);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testGenerateCreatesAPrivateKeyOnceAndNeverReplacesIt(): void
    {
        $file = new TwoFactorKeyFile($this->directory . '/keys/two-factor.key', $this->root);

        self::assertTrue($file->generate());
        self::assertSame(0o700, fileperms($this->directory . '/keys') & 0o777);
        self::assertSame(0o600, fileperms($file->path()) & 0o777);
        $contents = (string) file_get_contents($file->path());
        self::assertMatchesRegularExpression('#\Akadupul-two-factor-key v1 [A-Za-z0-9+/]{43}=\n\z#', $contents);
        self::assertFalse($file->generate());
        self::assertSame($contents, file_get_contents($file->path()));
        self::assertSame([$file->path()], glob($this->directory . '/keys/{,.}*two-factor*', GLOB_BRACE), 'no temporary file is left');
    }

    public function testAMissingUnreadableOrInvalidKeyFailsClosed(): void
    {
        $path = $this->directory . '/two-factor.key';
        $cipher = new SodiumSecretCipher(new TwoFactorKeyFile($path, $this->root));
        $this->assertUnavailable(static fn() => $cipher->encrypt('secret', 1), 'missing or unreadable');

        file_put_contents($path, 'kadupul-two-factor-key v1 ' . base64_encode(random_bytes(32)) . "\n");
        chmod($path, 0o604);
        $this->assertUnavailable(static fn() => $cipher->encrypt('secret', 1), 'accessible to other users');
        chmod($path, 0o640);
        $this->assertUnavailable(static fn() => $cipher->encrypt('secret', 1), 'or its group');

        chmod($path, 0o600);
        file_put_contents($path, 'kadupul-two-factor-key v1 ' . base64_encode(random_bytes(16)) . "\n");
        $this->assertUnavailable(static fn() => $cipher->encrypt('secret', 1), 'does not hold a valid key');

        file_put_contents($path, base64_encode(random_bytes(32)));
        $this->assertUnavailable(static fn() => $cipher->encrypt('secret', 1), 'not a key file');
    }

    public function testAKeyInsideTheInstallationOrDocumentRootOrARelativePathIsRefused(): void
    {
        $this->assertUnavailable(fn() => (new TwoFactorKeyFile($this->root . '/include/two-factor.key', $this->root))->generate(), 'outside the installation');
        $this->assertUnavailable(fn() => (new TwoFactorKeyFile($this->directory . '/web/x/two-factor.key', '/nonexistent', $this->directory . '/web'))->generate(), 'outside the installation');
        $this->assertUnavailable(fn() => (new TwoFactorKeyFile('two-factor.key', $this->root))->generate(), 'absolute path');
        $this->assertUnavailable(fn() => (new TwoFactorKeyFile($this->directory . '/new/../../' . basename($this->root) . '/x/two-factor.key', $this->root))->generate(), '. or .. components');
        self::assertDirectoryDoesNotExist($this->directory . '/new');
        self::assertFileDoesNotExist($this->root . '/include/two-factor.key');

        // A symbolic link in a parent that does not exist yet is resolved first.
        symlink($this->root, $this->directory . '/into-root');
        $this->assertUnavailable(fn() => (new TwoFactorKeyFile($this->directory . '/into-root/new-directory/two-factor.key', $this->root))->generate(), 'outside the installation');
        self::assertDirectoryDoesNotExist($this->root . '/new-directory');

        // A symbolic link that resolves into the installation is refused when read.
        $file = new TwoFactorKeyFile($this->directory . '/link.key', $this->root);
        symlink($this->root . '/include/config.php.dist', $this->directory . '/link.key');
        $this->assertUnavailable(static fn() => $file->keys(), 'outside the installation');
    }

    public function testSecretsAreBoundToTheirAccountAndToTheKey(): void
    {
        $file = new TwoFactorKeyFile($this->directory . '/two-factor.key', $this->root);
        $file->generate();
        $cipher = new SodiumSecretCipher($file);

        $first = $cipher->encrypt('0123456789abcdefghij', 7);
        self::assertNotSame($first, $cipher->encrypt('0123456789abcdefghij', 7), 'a fresh nonce each time');
        self::assertStringNotContainsString('0123456789abcdefghij', $first);
        self::assertSame('0123456789abcdefghij', $cipher->decrypt($first, 7));
        self::assertTrue($cipher->isCurrent($first));
        $this->assertUnavailable(static fn() => $cipher->decrypt($first, 8), 'did not decrypt for its account');
        $tampered = $first;
        $tampered[strlen($tampered) - 1] = chr(ord($tampered[strlen($tampered) - 1]) ^ 1);
        $this->assertUnavailable(static fn() => $cipher->decrypt($tampered, 7), 'did not decrypt');
        $this->assertUnavailable(static fn() => $cipher->decrypt('short', 7), 'malformed');

        // Another key cannot read it, and says so rather than returning garbage.
        rename($file->path(), $this->directory . '/old.key');
        $file->generate();
        $file->reload();
        $this->assertUnavailable(static fn() => $cipher->decrypt($first, 7), 'not in the key file');
    }

    public function testARotationEncryptsWithTheNextKeyAndReadsBothUntilItCompletes(): void
    {
        $file = new TwoFactorKeyFile($this->directory . '/two-factor.key', $this->root);
        $file->generate();
        $cipher = new SodiumSecretCipher($file);
        $old = $cipher->encrypt('secret-under-the-old-key', 3);

        $file->prepareRotation();
        self::assertTrue($file->rotationInProgress());
        self::assertSame(0o600, fileperms($file->path() . TwoFactorKeyFile::NEXT_SUFFIX) & 0o777);
        $new = $cipher->encrypt('secret-under-the-new-key', 4);
        self::assertFalse($cipher->isCurrent($old));
        self::assertTrue($cipher->isCurrent($new));
        self::assertSame('secret-under-the-old-key', $cipher->decrypt($old, 3));

        $next = (string) file_get_contents($file->path() . TwoFactorKeyFile::NEXT_SUFFIX);
        $file->prepareRotation();
        self::assertSame($next, file_get_contents($file->path() . TwoFactorKeyFile::NEXT_SUFFIX), 'a resumed rotation keeps its next key');

        $file->completeRotation();
        self::assertFalse($file->rotationInProgress());
        self::assertSame($next, file_get_contents($file->path()));
        self::assertSame('secret-under-the-new-key', $cipher->decrypt($new, 4));
        $this->assertUnavailable(static fn() => $cipher->decrypt($old, 3), 'not in the key file');
    }

    public function testARotationThatCannotReplaceTheOldKeyKeepsItAndCanBeCompletedLater(): void
    {
        $this->requireFilePermissions();
        $file = new TwoFactorKeyFile($this->directory . '/keys/two-factor.key', $this->root);
        $file->generate();
        $old = (string) file_get_contents($file->path());
        $file->prepareRotation();
        $next = (string) file_get_contents($file->path() . TwoFactorKeyFile::NEXT_SUFFIX);

        chmod($this->directory . '/keys', 0o500);
        try {
            $this->assertUnavailable(static fn() => $file->completeRotation(), 'the old key is unchanged');
        } finally {
            chmod($this->directory . '/keys', 0o700);
        }

        self::assertSame($old, file_get_contents($file->path()));
        self::assertTrue($file->rotationInProgress());
        $file->completeRotation();
        self::assertSame($next, file_get_contents($file->path()));
    }

    public function testAKeyIsNotCreatedInADirectoryThatCannotBeWritten(): void
    {
        $this->requireFilePermissions();
        mkdir($this->directory . '/read-only', 0o500);
        $file = new TwoFactorKeyFile($this->directory . '/read-only/two-factor.key', $this->root);

        $this->assertUnavailable(static fn() => $file->generate(), 'could not be written in');
        self::assertFileDoesNotExist($file->path());

        $nested = new TwoFactorKeyFile($this->directory . '/read-only/keys/two-factor.key', $this->root);
        $this->assertUnavailable(static fn() => $nested->generate(), 'could not be created');
        self::assertDirectoryDoesNotExist($this->directory . '/read-only/keys');
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testAShortWriteLeavesNoKeyAndNoTemporaryFile(): void
    {
        // A full disk, as the file size limit makes every write to the new file fail.
        [$soft, $hard] = [posix_getrlimit()['soft filesize'], posix_getrlimit()['hard filesize']];
        pcntl_signal(SIGXFSZ, SIG_IGN);
        self::assertTrue(posix_setrlimit(POSIX_RLIMIT_FSIZE, 0, $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard));
        $file = new TwoFactorKeyFile($this->directory . '/two-factor.key', $this->root);
        try {
            $this->assertUnavailable(static fn() => $file->generate(), 'could not be written in');
        } finally {
            posix_setrlimit(POSIX_RLIMIT_FSIZE, $soft === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $soft, $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard);
        }

        self::assertSame([], glob($this->directory . '/{,.}*two-factor*', GLOB_BRACE));
    }

    public function testARotationRefusesANextKeyPathThatIsALink(): void
    {
        $file = new TwoFactorKeyFile($this->directory . '/two-factor.key', $this->root);
        $file->generate();
        // A dangling link is not a key, and a new key is never written through it.
        symlink($this->directory . '/elsewhere.key', $file->path() . TwoFactorKeyFile::NEXT_SUFFIX);

        $this->assertUnavailable(static fn() => $file->prepareRotation(), 'could not be stored at');
        self::assertFileDoesNotExist($this->directory . '/elsewhere.key');
        self::assertSame([$file->path(), $file->path() . TwoFactorKeyFile::NEXT_SUFFIX], glob($this->directory . '/{,.}*two-factor*', GLOB_BRACE));
    }

    private function requireFilePermissions(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not restrict root.');
        }
    }

    public function testAKeyRootCreatesIsReportedAndOneAnotherAccountCreatesIsNot(): void
    {
        $message = TwoFactorKeyProvisioning::provision($this->directory . '/root.key', $this->root, 0);
        self::assertStringContainsString('was created by root', $message);
        self::assertStringContainsString($this->directory . '/root.key', $message);
        // Nothing was created the second time, so there is nothing to warn about.
        self::assertSame('', TwoFactorKeyProvisioning::provision($this->directory . '/root.key', $this->root, 0));
        self::assertSame('', TwoFactorKeyProvisioning::provision($this->directory . '/web.key', $this->root, 33));
        self::assertTrue(TwoFactorKeyFile::runsAsRoot(0));
        self::assertFalse(TwoFactorKeyFile::runsAsRoot(33));
    }

    public function testInstallationProvisioningCreatesTheKeyOrReportsHowTo(): void
    {
        self::assertSame('', TwoFactorKeyProvisioning::provision($this->directory . '/provisioned.key', $this->root));
        self::assertSame(0o600, fileperms($this->directory . '/provisioned.key') & 0o777);
        self::assertSame('', TwoFactorKeyProvisioning::provision($this->directory . '/provisioned.key', $this->root));

        $message = TwoFactorKeyProvisioning::provision($this->root . '/two-factor.key', $this->root);
        self::assertStringContainsString('kadupul:security:two-factor-key generate', $message);
        self::assertFileDoesNotExist($this->root . '/two-factor.key');
        self::assertSame(TwoFactorKeyFile::DEFAULT_PATH, TwoFactorKeyFile::configuredPath(null));
        self::assertSame(TwoFactorKeyFile::DEFAULT_PATH, TwoFactorKeyFile::configuredPath('  '));
    }

    public function testInstallationProvisioningReadsConfigPhpAndSkipsCollectors(): void
    {
        $key = $this->directory . '/from-config.key';
        $installation = $this->directory . '/installation';
        mkdir($installation, 0o700);
        self::assertStringContainsString('include/config.php could not be read', TwoFactorKeyProvisioning::forInstallation($installation));

        mkdir($installation . '/include', 0o700, true);
        file_put_contents($installation . '/include/config.php', "<?php\n\$poller_id = 2;\n\$path_two_factor_key = " . var_export($key, true) . ";\n");
        self::assertSame('', TwoFactorKeyProvisioning::forInstallation($installation));
        self::assertFileDoesNotExist($key, 'a remote collector receives the primary key; it never creates one');

        file_put_contents($installation . '/include/config.php', "<?php\n\$poller_id = 'remote';\n\$path_two_factor_key = " . var_export($key, true) . ";\n");
        self::assertSame('', TwoFactorKeyProvisioning::forInstallation($installation));
        self::assertFileDoesNotExist($key, 'global.php treats a non-numeric collector ID as a collector too');

        file_put_contents($installation . '/include/config.php', "<?php\n\$poller_id = 1;\n\$path_two_factor_key = " . var_export($key, true) . ";\n");
        self::assertSame('', TwoFactorKeyProvisioning::forInstallation($installation));
        self::assertSame(0o600, fileperms($key) & 0o777);
    }

    /** @param \Closure(): mixed $operation */
    private function assertUnavailable(\Closure $operation, string $message): void
    {
        try {
            $operation();
            self::fail('Expected the second factor to be unavailable: ' . $message);
        } catch (TwoFactorUnavailable $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }
}
