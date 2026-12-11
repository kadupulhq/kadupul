<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Rendering capabilities supplied only by the admitted physical graph page. */
#[Exclude]
final readonly class GraphMediaRequest
{
    /**
     * @param \Closure(): mixed $renderLocal
     * @param \Closure(): bool $mayForward
     * @param \Closure(): mixed $renderRemote
     * @param \Closure(): array{image: string, image_width?: float, image_height?: float} $errorImage
     */
    public function __construct(
        public bool $json,
        public int|string|null $graphId,
        public int|string|null $archiveId,
        public string $format,
        public bool $local,
        public \Closure $renderLocal,
        public \Closure $mayForward,
        public \Closure $renderRemote,
        public \Closure $errorImage,
    ) {}
}
