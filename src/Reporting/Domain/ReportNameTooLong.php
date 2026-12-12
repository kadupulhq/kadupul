<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Domain;

/** A generated report name would not fit the reports.name column. */
final class ReportNameTooLong extends \RuntimeException
{
    /** reports.name is varchar(100). */
    public const int LIMIT = 100;
}
