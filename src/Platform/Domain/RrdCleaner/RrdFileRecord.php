<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\RrdCleaner;

/** One RRD file a scan found: its name relative to the RRA directory, size in bytes and modification time. */
final readonly class RrdFileRecord
{
    /** data_source_purge_temp.name and data_source_purge_action.name are varchar(128). */
    public const int MAX_NAME_BYTES = 128;

    public function __construct(public string $name, public int $bytes, public int $modified)
    {
        if ($name === '' || strlen($name) > self::MAX_NAME_BYTES || $bytes < 0 || $modified < 0) {
            throw new \InvalidArgumentException('Invalid RRD file record.');
        }
    }
}
