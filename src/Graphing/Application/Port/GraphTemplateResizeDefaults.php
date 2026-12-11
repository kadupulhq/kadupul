<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

/** The size and image format the Change Settings confirmation starts from: the installation's defaults for new graph templates. */
interface GraphTemplateResizeDefaults
{
    /**
     * @return array{width: string, height: string, image_format: string} the settings default_graph_width, default_graph_height and default_image_format
     * @throws \Throwable when the settings cannot be read
     */
    public function read(): array;
}
