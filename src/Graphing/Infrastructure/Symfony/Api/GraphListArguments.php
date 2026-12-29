<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiProperty;
use Kadupul\Platform\Contract\Api\PageArguments;

/** The arguments of the list_graphs tool. */
final class GraphListArguments extends PageArguments
{
    #[ApiProperty(description: 'Text in the display name.', jsonSchemaContext: ['maxLength' => 200])]
    public ?string $query = null;

    #[ApiProperty(description: 'Only graphs of this device, such as devices/7.', jsonSchemaContext: ['pattern' => '^devices/[1-9][0-9]*$'])]
    public ?string $device = null;
}
