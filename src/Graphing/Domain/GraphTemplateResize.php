<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * The size and image format Change Settings applies to the selected graph templates and
 * to their graphs. Width and height are stored in a signed mediumint; a graph has at least one pixel.
 */
final readonly class GraphTemplateResize
{
    public const int SIZE_MAX = 8388607;
    /** graph_templates_graph.image_format_id is a tinyint unsigned. */
    public const int FORMAT_MAX = 255;

    /** @throws GraphTemplateRejected when a value is outside what the columns hold */
    public function __construct(public int $width, public int $height, public int $imageFormat)
    {
        foreach (['graph_width' => $width, 'graph_height' => $height] as $field => $value) {
            if ($value < 1 || $value > self::SIZE_MAX) {
                throw new GraphTemplateRejected('Enter a whole number from %min% to %max%.', ['%min%' => '1', '%max%' => (string) self::SIZE_MAX], $field);
            }
        }
        if ($imageFormat < 0 || $imageFormat > self::FORMAT_MAX) {
            throw new GraphTemplateRejected('Choose one of the offered values.', [], 'image_format_id');
        }
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        if (array_diff(array_keys($data), ['width', 'height', 'image_format']) !== [] || !is_int($data['width'] ?? null) || !is_int($data['height'] ?? null) || !is_int($data['image_format'] ?? null)) {
            throw new GraphTemplateRejected('Invalid command.');
        }

        return new self($data['width'], $data['height'], $data['image_format']);
    }

    /** @return array{width: int, height: int, image_format: int} */
    public function toArray(): array
    {
        return ['width' => $this->width, 'height' => $this->height, 'image_format' => $this->imageFormat];
    }
}
