<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Api;

use Kadupul\Graphing\Application\ReadModel\GraphSummary;

/** A graph. */
final readonly class Graph
{
    /**
     * @param string $name the resource name, such as graphs/7
     * @param ?string $device the resource name of its device, such as devices/3
     * @param int $width in pixels
     * @param int $height in pixels
     */
    public function __construct(
        public string $name,
        public string $displayName,
        public ?string $device,
        public ?string $graphTemplateDisplayName,
        public int $width,
        public int $height,
    ) {}

    public static function from(GraphSummary $graph): self
    {
        return new self(
            'graphs/' . $graph->id,
            $graph->title,
            $graph->deviceId === null ? null : 'devices/' . $graph->deviceId,
            $graph->templateName,
            $graph->width,
            $graph->height,
        );
    }
}
