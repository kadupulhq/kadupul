<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\ReadModel;

final readonly class GraphSummary
{
    /**
     * @param ?int $deviceId null for a graph without a device
     * @param ?string $templateName null for a graph without a template
     */
    public function __construct(
        public int $id,
        public string $title,
        public ?int $deviceId,
        public ?string $templateName,
        public int $width,
        public int $height,
    ) {}
}
