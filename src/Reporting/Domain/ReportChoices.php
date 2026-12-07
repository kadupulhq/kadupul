<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Domain;

/** The fixed choice lists of the legacy report and report item forms (include/global_arrays.php, lib/html_reports.php). */
final class ReportChoices
{
    public const int ITEM_GRAPH = 1;
    public const int ITEM_TEXT = 2;
    public const int ITEM_TREE = 3;
    public const int ITEM_RULE = 4;
    public const int ITEM_DEVICE = 5;

    public const array FONT_SIZES = [7, 8, 10, 12, 14, 16, 18, 20, 24, 28, 32];
    public const array GRAPH_COLUMNS = [1, 2, 3, 4, 5];
    public const array GRAPH_WIDTHS = [100, 150, 200, 250, 300, 350, 400, 500, 600, 700, 800, 900, 1000];
    public const array GRAPH_HEIGHTS = [75, 100, 125, 150, 175, 200, 250, 300];

    /** @var array<int, string> */
    public const array ALIGNMENTS = [1 => 'left', 2 => 'center', 3 => 'right'];

    /** @var array<int, string> */
    public const array INTERVALS = [10 => 'Minute(s)', 11 => 'Hour(s)', 1 => 'Day(s)', 2 => 'Week(s)', 3 => 'Month(s), Day of Month', 4 => 'Month(s), Day of Week', 5 => 'Year(s)'];

    /** @var array<int, string> */
    public const array ITEM_TYPES = [self::ITEM_TEXT => 'Text', self::ITEM_TREE => 'Tree', self::ITEM_GRAPH => 'Graph', self::ITEM_DEVICE => 'Device', self::ITEM_RULE => 'Horizontal Rule'];

    /** @var array<int, string> */
    public const array TIMESPANS = [
        1 => 'Last Half Hour', 2 => 'Last Hour', 3 => 'Last 2 Hours', 4 => 'Last 4 Hours', 5 => 'Last 6 Hours', 6 => 'Last 12 Hours',
        7 => 'Last Day', 8 => 'Last 2 Days', 9 => 'Last 3 Days', 10 => 'Last 4 Days', 11 => 'Last Week', 12 => 'Last 2 Weeks',
        13 => 'Last Month', 14 => 'Last 2 Months', 15 => 'Last 3 Months', 16 => 'Last 4 Months', 17 => 'Last 6 Months',
        18 => 'Last Year', 19 => 'Last 2 Years', 20 => 'Day Shift', 21 => 'This Day', 22 => 'This Week', 23 => 'This Month',
        24 => 'This Year', 25 => 'Previous Day', 26 => 'Previous Week', 27 => 'Previous Month', 28 => 'Previous Year',
    ];

    /** Inline PNG; also the fallback for an unknown attachment type. */
    public const int ATTACH_INLINE_PNG = 1;

    /**
     * The attachment types the installation offers: JPEG and GIF need GD, and
     * the LN styles need the reports_allow_ln setting.
     *
     * @return array<int, string>
     */
    public static function attachmentTypes(bool $gd, bool $lnStyle): array
    {
        $types = [self::ATTACH_INLINE_PNG => 'Inline PNG Image'];
        if ($gd) {
            $types += [2 => 'Inline JPEG Image', 3 => 'Inline GIF Image'];
        }
        $types[11] = 'Attached PNG Image';
        if ($gd) {
            $types += [12 => 'Attached JPEG Image', 13 => 'Attached GIF Image'];
        }
        if ($lnStyle) {
            $types[91] = 'Inline PNG Image, LN Style';
            if ($gd) {
                $types += [92 => 'Inline JPEG Image, LN Style', 93 => 'Inline GIF Image, LN Style'];
            }
        }
        return $types;
    }

    /** Every type the save accepted, whether or not this installation offers it. */
    public const array KNOWN_ATTACHMENT_TYPES = [1, 2, 3, 11, 12, 13, 91, 92, 93];
}
