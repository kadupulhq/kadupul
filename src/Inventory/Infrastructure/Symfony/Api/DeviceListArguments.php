<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiProperty;
use Kadupul\Platform\Contract\Api\PageArguments;

/** The arguments of the list_devices tool. */
final class DeviceListArguments extends PageArguments
{
    #[ApiProperty(description: 'Text in the display name, hostname, location or external ID, or a device ID.', jsonSchemaContext: ['maxLength' => 200])]
    public ?string $query = null;

    #[ApiProperty(description: 'Only enabled devices in this state.', jsonSchemaContext: ['enum' => ['DOWN', 'RECOVERING', 'UP', 'ERROR', null]])]
    public ?string $state = null;

    #[ApiProperty(description: 'Only devices that are disabled, or only those that are not.')]
    public ?bool $disabled = null;

    #[ApiProperty(description: 'Only devices of this site, such as sites/3.', jsonSchemaContext: ['pattern' => '^sites/[1-9][0-9]*$'])]
    public ?string $site = null;
}
