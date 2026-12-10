<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * FilesystemImportStaging calls these filesystem functions unqualified, so PHP
 * looks in its namespace first. Each one here passes straight through to PHP's
 * own function unless FilesystemImportStagingTest asked for its next call to
 * fail, the way a full, read-only or vanished volume makes it fail.
 */

namespace Kadupul\Platform\Infrastructure\Package;

/** The one call a test asked to fail, and how. */
final class ImportStagingFault
{
    public static ?string $function = null;
    public static int|false $result = false;

    /** Whether the next call of this function fails; the request is used up by it. */
    public static function take(string $function): bool
    {
        if (self::$function !== $function) {
            return false;
        }
        self::$function = null;

        return true;
    }
}

/**
 * @param resource|null $context
 *
 * @return resource|false
 */
function fopen(string $filename, string $mode, bool $use_include_path = false, $context = null)
{
    return ImportStagingFault::take('fopen') ? false : \fopen($filename, $mode, $use_include_path, $context);
}

function chmod(string $filename, int $permissions): bool
{
    return ImportStagingFault::take('chmod') ? false : \chmod($filename, $permissions);
}

/** @param resource $stream */
function fwrite($stream, string $data): int|false
{
    if (!ImportStagingFault::take('fwrite')) {
        return \fwrite($stream, $data);
    }

    // A positive result is a short write: that many bytes reach the file and the caller must send the rest.
    return is_int(ImportStagingFault::$result) && ImportStagingFault::$result > 0 ? \fwrite($stream, substr($data, 0, ImportStagingFault::$result)) : ImportStagingFault::$result;
}

/** @param resource $stream */
function fflush($stream): bool
{
    return ImportStagingFault::take('fflush') ? false : \fflush($stream);
}

function rename(string $from, string $to): bool
{
    return ImportStagingFault::take('rename') ? false : \rename($from, $to);
}
