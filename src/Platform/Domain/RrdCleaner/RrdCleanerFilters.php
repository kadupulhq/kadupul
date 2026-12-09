<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\RrdCleaner;

use Kadupul\Platform\Domain\Listing\AgedListFilters;

/** The RRD Cleaner list's filters, validated from query strings or remembered preferences. */
final readonly class RrdCleanerFilters extends AgedListFilters
{
    public const array SORTS = ['name', 'name_cache', 'local_data_id', 'data_template_id', 'data_template_name', 'last_mod', 'size'];
    // Seconds. Zero lists files modified in the last week; any other value
    // lists files last modified at least that long ago, as rrdcleaner.php did.
    public const array AGES = [0, 604800, 1209600, 1814400, 2628000, 5256000, 10512000, 15768000, 31536000];
    // A page never shows more files than one confirmation accepts, so every
    // listed file can be selected at once. Larger rows values, from older
    // links, saved filters or the default page size, still parse and are
    // shown as this many.
    public const int MAX_ROWS = 100;
    protected const string DEFAULT_SORT = 'name';
    protected const string ERROR = 'Invalid RRD Cleaner filters.';
    // The age buckets reach 31536000 seconds, eight digits.
    protected const int DIGITS = 8;
}
