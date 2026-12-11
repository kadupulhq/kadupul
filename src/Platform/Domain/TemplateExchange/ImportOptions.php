<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\TemplateExchange;

/**
 * The import overrides both legacy import pages offered. A null profile is
 * "Create New from Template" (the legacy value 0).
 */
final readonly class ImportOptions
{
    public const array IMAGE_FORMATS = [1 => 'PNG', 3 => 'SVG'];
    public const int MAX_GRAPH_SIZE = 99999;

    public function __construct(
        public ?int $profileId,
        public bool $removeOrphans,
        public bool $replaceSuggestedValues,
        public int $imageFormat,
        public int $graphWidth,
        public int $graphHeight,
    ) {
        if ($profileId !== null && $profileId < 1) {
            throw new \InvalidArgumentException('Invalid Data Source Profile.');
        }
        if (!isset(self::IMAGE_FORMATS[$imageFormat])) {
            throw new \InvalidArgumentException('Invalid image format.');
        }
        foreach ([$graphWidth, $graphHeight] as $size) {
            if ($size < 1 || $size > self::MAX_GRAPH_SIZE) {
                throw new \InvalidArgumentException('Invalid graph size.');
            }
        }
    }
}
