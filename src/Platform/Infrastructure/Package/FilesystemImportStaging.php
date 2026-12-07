<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Package;

use Kadupul\Platform\Application\Port\ImportStaging;
use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps uploads in a private directory under var/, one file per upload named
 * by kind, account and a random token. Only names this class generates are
 * read or removed, and only regular files, never links.
 */
#[AsAlias(ImportStaging::class)]
final readonly class FilesystemImportStaging implements ImportStaging
{
    private const string TOKEN = '/\A[0-9a-f]{32}\z/D';
    private const string STAGED = 'upload';
    private const string CLAIMED = 'claimed';
    /** A claim outlives the worker's five-minute limit before the sweep may remove it. */
    private const int CLAIM_GRACE_SECONDS = 600;

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/import-staging')]
        private string $directory,
        private int $lifetime = self::LIFETIME_SECONDS,
    ) {}

    #[\Override]
    public function stage(int $actorId, ImportKind $kind, string $bytes): string
    {
        $directory = $this->directory();
        $this->expire($directory);
        $token = bin2hex(random_bytes(16));
        $path = $directory . '/' . self::name($actorId, $kind, $token);
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new \RuntimeException('Unable to stage the upload.');
        }
        try {
            if (!chmod($path, 0600)) {
                throw new \RuntimeException('Unable to stage the upload.');
            }
            $written = 0;
            $length = strlen($bytes);
            while ($written < $length) {
                $chunk = fwrite($handle, substr($bytes, $written));
                if ($chunk === false || $chunk === 0) {
                    throw new \RuntimeException('Unable to stage the upload.');
                }
                $written += $chunk;
            }
            if (!fflush($handle)) {
                throw new \RuntimeException('Unable to stage the upload.');
            }
        } catch (\Throwable $error) {
            fclose($handle);
            @unlink($path);
            throw $error;
        }
        fclose($handle);

        return $token;
    }

    #[\Override]
    public function path(int $actorId, ImportKind $kind, string $token): ?string
    {
        if ($actorId < 1 || preg_match(self::TOKEN, $token) !== 1 || !is_dir($this->directory) || is_link($this->directory)) {
            return null;
        }
        $path = $this->directory . '/' . self::name($actorId, $kind, $token);
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $modified = filemtime($path);

        return $modified !== false && $modified >= time() - $this->lifetime ? $path : null;
    }

    #[\Override]
    public function claim(int $actorId, ImportKind $kind, string $token): ?string
    {
        $path = $this->path($actorId, $kind, $token);
        if ($path === null) {
            return null;
        }
        $claimed = $this->directory . '/' . self::name($actorId, $kind, $token, self::CLAIMED);
        // rename() is atomic within the directory: a second claim finds no staged file.
        if (!@rename($path, $claimed)) {
            return null;
        }
        clearstatcache(true, $claimed);

        return is_link($claimed) || !is_file($claimed) ? null : $claimed;
    }

    #[\Override]
    public function release(int $actorId, ImportKind $kind, string $token): void
    {
        $claimed = $this->claimed($actorId, $kind, $token);
        if ($claimed !== null) {
            @rename($claimed, $this->directory . '/' . self::name($actorId, $kind, $token));
        }
    }

    #[\Override]
    public function discard(int $actorId, ImportKind $kind, string $token): void
    {
        foreach ([$this->path($actorId, $kind, $token), $this->claimed($actorId, $kind, $token)] as $path) {
            if ($path !== null) {
                @unlink($path);
            }
        }
    }

    private function claimed(int $actorId, ImportKind $kind, string $token): ?string
    {
        if ($actorId < 1 || preg_match(self::TOKEN, $token) !== 1 || !is_dir($this->directory) || is_link($this->directory)) {
            return null;
        }
        $path = $this->directory . '/' . self::name($actorId, $kind, $token, self::CLAIMED);
        clearstatcache(true, $path);

        return is_link($path) || !is_file($path) ? null : $path;
    }

    private static function name(int $actorId, ImportKind $kind, string $token, string $state = self::STAGED): string
    {
        return sprintf('%s-%d-%s.%s', $kind->value, $actorId, $token, $state);
    }

    private function directory(): string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Unable to stage the upload.');
        }
        if (is_link($this->directory) || !is_writable($this->directory)) {
            throw new \RuntimeException('Unable to stage the upload.');
        }

        return $this->directory;
    }

    /** Removes this class's expired uploads and abandoned claims; nothing else in the directory is touched. */
    private function expire(string $directory): void
    {
        // The name pattern below selects the files; GLOB_BRACE is not defined by every libc (musl has none).
        $paths = glob($directory . '/*');
        foreach ($paths === false ? [] : $paths as $path) {
            if (preg_match('/\A(template|package)-[1-9][0-9]*-[0-9a-f]{32}\.(upload|claimed)\z/D', basename($path), $match) !== 1 || is_link($path) || !is_file($path)) {
                continue;
            }
            $modified = filemtime($path);
            $lifetime = $this->lifetime + ($match[2] === self::CLAIMED ? self::CLAIM_GRACE_SECONDS : 0);
            if ($modified !== false && $modified < time() - $lifetime) {
                @unlink($path);
            }
        }
    }
}
