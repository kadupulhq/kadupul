<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\TemplateExchange;

/** A template XML file (templates_import.php) or a signed package (package_import.php). */
enum ImportKind: string
{
    case Template = 'template';
    case Package = 'package';

    /**
     * Upload size cap. Templates are plain XML; packages are compressed and expand up to 32 MiB.
     *
     * @return positive-int
     */
    public function maxUploadBytes(): int
    {
        return match ($this) {
            self::Template => 16 * 1024 * 1024,
            self::Package => 8 * 1024 * 1024,
        };
    }

    /**
     * MIME types finfo reports for an acceptable upload. Package files are
     * gzip; plain XML is reported as XML or, without a declaration, as text.
     *
     * @return list<string>
     */
    public function mimeTypes(): array
    {
        return match ($this) {
            self::Template => ['text/xml', 'application/xml', 'text/plain'],
            self::Package => ['application/gzip', 'application/x-gzip'],
        };
    }
}
