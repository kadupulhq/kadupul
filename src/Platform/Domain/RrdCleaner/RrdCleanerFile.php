<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\RrdCleaner;

/** One RRD file the last scan found and no data source uses. */
final readonly class RrdCleanerFile
{
    public function __construct(
        public int $id,
        public string $name,
        public string $dataSourceName,
        public int $localDataId,
        public int $dataTemplateId,
        public ?string $dataTemplateName,
        public string $lastModified,
        public int $bytes,
    ) {}

    /** Kibibytes rounded to two places, the legacy "Size [KB]" column. */
    public function kibibytes(): float
    {
        return round($this->bytes / 1024, 2);
    }
}
