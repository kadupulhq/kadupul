<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiProperty;
use Kadupul\Platform\Contract\Api\PageArguments;

/** The arguments of the list_sites tool. */
final class SiteListArguments extends PageArguments
{
    #[ApiProperty(description: 'Text in the display name, city, region or country.', jsonSchemaContext: ['maxLength' => 200])]
    public ?string $query = null;
}
