<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\TemplateExchange;

/** templates_export.php's output_format radio values. */
enum ExportFormat: string
{
    case Page = '1';
    case RawXml = '2';
    case Download = '3';

    public function label(): string
    {
        return match ($this) {
            self::Page => 'Output to the Browser (within Kadupul)',
            self::RawXml => 'Output to the Browser (raw XML)',
            self::Download => 'Save File Locally',
        };
    }
}
