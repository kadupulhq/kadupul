<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiProperty;
use Kadupul\Platform\Contract\Api\PageArguments;

/** The arguments of the list_incidents tool. */
final class IncidentListArguments extends PageArguments
{
    #[ApiProperty(description: 'Only incidents that have not ended, or only those that have.')]
    public ?bool $active = null;
}
