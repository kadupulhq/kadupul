<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Crypto;

use Kadupul\IdentityAccess\Application\Port\TwoFactorKeyRing;
use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;

/**
 * The dedicated key file for second-factor secrets (ADR 0015, decision 8).
 *
 * It is never derived from APP_SECRET. $path_two_factor_key in
 * include/config.php names it (default DEFAULT_PATH); web, CLI and remote
 * collectors read the same path, so the operator copies the primary's file to
 * every collector that serves the web interface. The file must lie outside the
 * installation and the document root, must not be accessible to other users
 * (it is created 0600) and holds one 32-byte key. A missing or unusable file
 * makes the second factor unavailable, which fails sign-in closed for every
 * account that needs it.
 *
 * During a rotation PATH.next holds the new key; both keys decrypt until
 * completeRotation() renames it over PATH.
 */
final class TwoFactorKeyFile implements TwoFactorKeyRing
{
    public const string DEFAULT_PATH = '/etc/kadupul/two-factor.key';
    public const string NEXT_SUFFIX = '.next';
    private const string PREFIX = 'kadupul-two-factor-key v1 ';
    public const int KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;

    /** @var array{string, ?string}|null current and next key, read once per instance */
    private ?array $keys = null;

    public function __construct(
        private readonly string $path,
        private readonly string $installationRoot,
        private readonly ?string $documentRoot = null,
    ) {}

    /** The configured path, or the default when $path_two_factor_key is unset or blank. */
    public static function configuredPath(mixed $configured): string
    {
        return is_string($configured) && trim($configured) !== '' ? $configured : self::DEFAULT_PATH;
    }

    /**
     * Whether this process runs as root, whose key file the web server could
     * not read. The effective user is looked up unless the caller knows it.
     */
    public static function runsAsRoot(?int $effectiveUser = null): bool
    {
        $effectiveUser ??= function_exists('posix_geteuid') ? posix_geteuid() : null;

        return $effectiveUser === 0;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * The key new secrets are encrypted with (the next key during a rotation)
     * and every key that may decrypt, by identifier.
     *
     * @return array{string, array<string, string>}
     * @throws TwoFactorUnavailable
     */
    public function keys(): array
    {
        [$current, $next] = $this->keys ??= [$this->read($this->path), is_file($this->path . self::NEXT_SUFFIX) ? $this->read($this->path . self::NEXT_SUFFIX) : null];
        $all = [self::identifier($current) => $current];
        if ($next !== null) {
            $all[self::identifier($next)] = $next;
        }

        return [$next ?? $current, $all];
    }

    /** Read the files again, after another process rotated the key. */
    public function reload(): void
    {
        $this->keys = null;
    }

    /** An eight-byte identifier that names a key without revealing it. */
    public static function identifier(#[\SensitiveParameter] string $key): string
    {
        return substr(sodium_crypto_generichash('kadupul-two-factor-key-id', $key, 16), 0, 8);
    }

    #[\Override]
    public function generate(): bool
    {
        $this->checkLocation($this->path);
        if (file_exists($this->path) || is_link($this->path)) {
            return false;
        }

        return $this->create($this->path);
    }

    #[\Override]
    public function prepareRotation(): void
    {
        $this->read($this->path);
        if (!file_exists($this->path . self::NEXT_SUFFIX)) {
            $this->create($this->path . self::NEXT_SUFFIX);
        }
        $this->keys = null;
    }

    #[\Override]
    public function rotationInProgress(): bool
    {
        return file_exists($this->path . self::NEXT_SUFFIX);
    }

    #[\Override]
    public function completeRotation(): void
    {
        $next = $this->path . self::NEXT_SUFFIX;
        $this->read($next);
        if (!@rename($next, $this->path)) {
            throw new TwoFactorUnavailable('The new second-factor key could not replace the old one; the old key is unchanged and the rotation can be completed again.');
        }
        $this->keys = null;
    }

    /** @throws TwoFactorUnavailable */
    private function read(string $path): string
    {
        $this->checkLocation($path);
        clearstatcache(true, $path);
        $real = realpath($path);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            throw new TwoFactorUnavailable(sprintf('The second-factor key file %s is missing or unreadable.', $path));
        }
        $this->checkLocation($real);
        $mode = fileperms($real);
        if ($mode === false || ($mode & 0o077) !== 0) {
            throw new TwoFactorUnavailable(sprintf('The second-factor key file %s is accessible to other users or its group; make it 0600.', $path));
        }
        $contents = @file_get_contents($real, false, null, 0, 256);
        if (!is_string($contents) || !str_starts_with($contents, self::PREFIX)) {
            throw new TwoFactorUnavailable(sprintf('The second-factor key file %s is not a key file.', $path));
        }
        $key = base64_decode(trim(substr($contents, strlen(self::PREFIX))), true);
        if (!is_string($key) || strlen($key) !== self::KEY_BYTES) {
            throw new TwoFactorUnavailable(sprintf('The second-factor key file %s does not hold a valid key.', $path));
        }

        return $key;
    }

    /**
     * Write a new key to a private temporary file in the same directory, then
     * link it into place, which fails rather than replace a key another
     * process created meanwhile.
     */
    private function create(string $path): bool
    {
        $this->checkLocation($path);
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0o700) && !is_dir($directory)) {
            throw new TwoFactorUnavailable(sprintf('The directory %s for the second-factor key could not be created.', $directory));
        }
        $temporary = $directory . '/.' . basename($path) . '.' . bin2hex(random_bytes(8));
        $previous = umask(0o077);
        try {
            $handle = @fopen($temporary, 'x');
            if ($handle === false) {
                throw new TwoFactorUnavailable(sprintf('The second-factor key could not be written in %s.', $directory));
            }
            $contents = self::PREFIX . base64_encode(random_bytes(self::KEY_BYTES)) . "\n";
            $written = @fwrite($handle, $contents);
            $flushed = @fflush($handle);
            @fclose($handle);
            if ($written !== strlen($contents) || !$flushed || !@chmod($temporary, 0o600)) {
                throw new TwoFactorUnavailable(sprintf('The second-factor key could not be written in %s.', $directory));
            }
            // Another process may have created the key meanwhile: that is not a failure, only not this process's key.
            $linked = @link($temporary, $path);
            if (!$linked && !file_exists($path)) {
                throw new TwoFactorUnavailable(sprintf('The second-factor key could not be stored at %s.', $path));
            }

            return $linked;
        } finally {
            umask($previous);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** The key may not be served: refuse a path inside the installation or the document root. */
    private function checkLocation(string $path): void
    {
        if (!str_starts_with($path, '/') && preg_match('#\A[A-Za-z]:[\\\\/]#', $path) !== 1) {
            throw new TwoFactorUnavailable('$path_two_factor_key must be an absolute path.');
        }
        if (preg_match('#(?:\A|[\\\\/])\.\.?(?:[\\\\/]|\z)#', $path) === 1) {
            throw new TwoFactorUnavailable('$path_two_factor_key must not contain . or .. components.');
        }
        $candidate = self::resolve(dirname($path));
        foreach ([$this->installationRoot, $this->documentRoot] as $root) {
            if ($root === null || $root === '') {
                continue;
            }
            if (str_starts_with($candidate, self::resolve($root))) {
                throw new TwoFactorUnavailable(sprintf('The second-factor key %s must be outside the installation and the document root.', $path));
            }
        }
    }

    /**
     * The path with its deepest existing directory resolved and a trailing
     * slash, so a symbolic link in a parent that is not created yet cannot
     * lead into a served root.
     */
    private static function resolve(string $directory): string
    {
        $missing = '';
        while (realpath($directory) === false && dirname($directory) !== $directory) {
            $missing = '/' . basename($directory) . $missing;
            $directory = dirname($directory);
        }
        $resolved = realpath($directory);

        return rtrim($resolved === false ? $directory : $resolved, '/') . $missing . '/';
    }
}
