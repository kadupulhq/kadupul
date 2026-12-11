<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Domain\TemplateExchange\ExportType;

/** Choices for the export and import forms. */
interface TemplateExchangeCatalog
{
    /** @return array<int, string> id => name, ordered by name */
    public function exportItems(ExportType $type): array;

    /** @return array<int, string> Data Source Profile id => name, ordered by name */
    public function dataSourceProfiles(): array;

    /** The default profile, else the lowest id, else null. */
    public function defaultProfile(): ?int;

    /** @return array{image_format: int, graph_width: int, graph_height: int} the configured graph defaults */
    public function graphDefaults(): array;
}
