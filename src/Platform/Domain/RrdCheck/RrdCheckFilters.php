<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\RrdCheck;

use Kadupul\Platform\Domain\Listing\AgedListFilters;

final readonly class RrdCheckFilters extends AgedListFilters
{
    public const array SORTS = ['description', 'name_cache', 'local_data_id', 'message', 'test_date'];
    // Seconds. Zero lists problems recorded in the last two hours; any other
    // value lists problems at least that old, as the legacy page did.
    public const array AGES = [0, 14400, 43200, 86400, 259200, 604800];
    protected const string DEFAULT_SORT = 'test_date';
    protected const string ERROR = 'Invalid RRD check filters.';
}
