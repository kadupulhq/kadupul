<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/**
 * A directory only the current account can write, for state a poller script
 * keeps between runs, and the reads and writes of the files in it.
 *
 * On POSIX systems the directory sits directly in the temporary directory and
 * carries the user id in its name. Every directory above it must be writable
 * by its owner only or carry the sticky bit, and the directory must be owned
 * by this user and closed to everyone else. On Windows, where a service
 * account's temporary directory can be shared, it is a kadupul folder under
 * the account's LOCALAPPDATA. Anything else is refused rather than repaired,
 * and a caller without a directory keeps no state.
 */
final class PrivateStateStore
{
    /** @var \Closure(string): (int|false) */
    private \Closure $owner;

    private ?string $refusal = null;

    /**
     * @param \Closure(string): (int|false)|null $owner the id files created in a directory get;
     *                                                    by default the effective user id
     */
    public function __construct(
        private readonly string $osFamily,
        private readonly string $temporaryDirectory,
        private readonly ?string $localAppData,
        ?\Closure $owner = null,
    ) {
        $this->owner = $owner ?? static fn(string $directory): int|false => function_exists('posix_geteuid')
            ? posix_geteuid()
            : self::probeOwner($directory);
    }

    public static function fromEnvironment(): self
    {
        $local = getenv('LOCALAPPDATA');

        return new self(PHP_OS_FAMILY, sys_get_temp_dir(), is_string($local) && $local !== '' ? $local : null);
    }

    /** The owner of a file created in $directory, which is the account this process runs as. */
    public static function probeOwner(string $directory): int|false
    {
        $probe = @tempnam($directory, 'kadupul-uid-');

        /* tempnam() falls back to the system directory when it can not use the one given */
        $owner = is_string($probe) && realpath(dirname($probe)) === realpath($directory) ? @fileowner($probe) : false;

        if (is_string($probe)) {
            @unlink($probe);
        }

        return $owner;
    }

    /** The private state directory for $name, or null when there is none that is private. */
    public function directory(string $name): ?string
    {
        $this->refusal = null;
        $windows       = $this->osFamily === 'Windows';
        $base          = $windows ? $this->localAppData : $this->temporaryDirectory;
        $base          = $base !== null && $base !== '' ? realpath($base) : false;

        if ($base === false) {
            return $this->refuse('there is no usable ' . ($windows ? 'LOCALAPPDATA' : 'temporary') . ' directory');
        }

        $owner = ($this->owner)($base);

        if ($owner === false) {
            return $this->refuse('the account that owns new files in ' . $base . ' could not be determined');
        }

        if (!$windows && !$this->ancestorsAreSafe($base)) {
            return $this->refuse('a directory above ' . $base . ' can be changed by other accounts');
        }

        $path = $base . DIRECTORY_SEPARATOR . ($windows ? 'kadupul' . DIRECTORY_SEPARATOR : '') . basename($name) . '-' . $owner;

        if (!file_exists($path) && !is_link($path)) {
            @mkdir($path, 0700, $windows);
        }

        clearstatcache(true, $path);
        $stat = @lstat($path);

        if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || $stat['uid'] !== $owner) {
            return $this->refuse($path . ' is missing, is not a plain directory, or is owned by another account');
        }

        if ($windows) {
            /* POSIX modes mean nothing there; a junction resolves elsewhere. */
            return realpath($path) === $path && ($this->owner)($path) === $owner ? $path : $this->refuse($path . ' resolves to another location');
        }

        return ($stat['mode'] & 0077) === 0 ? $path : $this->refuse($path . ' is accessible to other accounts');
    }

    /** Why the last directory() call returned null, or null when it returned a directory. */
    public function refusalReason(): ?string
    {
        return $this->refusal;
    }

    /**
     * Log, at most once an $interval, that $script keeps no state because the
     * directory was refused. The caller supplies the logger and the timestamp
     * of the last report, which it keeps wherever it keeps settings.
     *
     * @param \Closure(string): void $log
     * @param \Closure(): int        $lastReported   seconds since the epoch of the last report, 0 for none
     * @param \Closure(int): void    $recordReported
     */
    public function reportRefusal(string $script, \Closure $log, \Closure $lastReported, \Closure $recordReported, int $interval = 3600, ?int $now = null): bool
    {
        $now ??= time();

        if ($this->refusal === null || $now - $lastReported() < $interval) {
            return false;
        }

        $recordReported($now);
        $log('WARNING: ' . $script . ' keeps no previous sample, so its rate graphs stay empty: ' . $this->refusal . '.');

        return true;
    }

    private function refuse(string $reason): null
    {
        $this->refusal = $reason;

        return null;
    }

    /**
     * The contents of a state file, or null unless the opened file is a regular
     * file, reached without a link, owned by this account and with no other hard link.
     */
    public function read(string $path): ?string
    {
        clearstatcache(true, $path);

        if (is_link($path) || !is_file($path)) {
            return null;
        }

        $owner  = ($this->owner)(dirname($path));
        $handle = @fopen($path, 'rb');

        if ($owner === false || $handle === false) {
            return null;
        }

        /* check the file that was opened, not the name, which could change meanwhile */
        $stat     = fstat($handle);
        $contents = false;

        if ($stat !== false && ($stat['mode'] & 0170000) === 0100000 && $stat['nlink'] === 1 && $stat['uid'] === $owner
            && ($this->osFamily !== 'Windows' || realpath($path) === $path)) {
            $contents = stream_get_contents($handle);
        }

        fclose($handle);

        return $contents === false ? null : $contents;
    }

    /**
     * Replace a state file through a new temporary file in the same directory,
     * so a reader never sees a partial write and whatever was at the name is
     * replaced rather than written through.
     */
    public function write(string $path, string $data): bool
    {
        $temporary = @tempnam(dirname($path), 'state');

        if ($temporary === false || realpath(dirname($temporary)) !== realpath(dirname($path))) {
            /* tempnam() falls back to the system directory when it can not use the one given */
            if ($temporary !== false) {
                @unlink($temporary);
            }

            return false;
        }

        if (@file_put_contents($temporary, $data) !== strlen($data) || !@rename($temporary, $path)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    private function ancestorsAreSafe(string $directory): bool
    {
        for ($parent = $directory; ; $parent = dirname($parent)) {
            $stat = @stat($parent);

            if ($stat === false || (($stat['mode'] & 0022) !== 0 && ($stat['mode'] & 01000) === 0)) {
                return false;
            }

            if (dirname($parent) === $parent) {
                return true;
            }
        }
    }
}
