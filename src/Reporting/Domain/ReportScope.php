<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Domain;

/**
 * The two report pages: reports_admin.php (realm 21) and reports_user.php
 * (realm 22). Both edit the same tables; the realm admits the page and the
 * ownership check admits each report.
 */
enum ReportScope: string
{
    case Admin = 'admin';
    case User = 'user';

    public function realm(): int
    {
        return $this === self::Admin ? 21 : 22;
    }

    public function legacyScript(): string
    {
        return $this === self::Admin ? 'reports_admin.php' : 'reports_user.php';
    }

    /** The existing native report list for this page. */
    public function listRoute(): string
    {
        return $this === self::Admin ? 'reporting_reports_admin' : 'reporting_reports_user';
    }
}
