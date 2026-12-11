<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

/** Binds the report worker coverage to its producer and inputs. */
final class ReportWorkerCoverageRegistration
{
    public const string PRODUCER = 'tests/Fixtures/report-worker-coverage.php';
    public const array MARKERS = ['native-report-worker-completed'];
    public const string RUNTIME = 'src/Reporting/Infrastructure/Legacy/ReportWorkerRuntime.php';
    public const array WORKERS = ['bin/legacy-report-admin.php', 'bin/legacy-report-user.php'];
    public const array SOURCES = [
        'composer.lock', 'tests/composer.lock', 'cacti.sql', self::PRODUCER,
        'tests/Symfony/ReportWorkerCoverageRegistration.php', 'tests/Symfony/ReportWorkerNativeTest.php',
        'tests/Fixtures/browser-realm-denial-session.php', 'tests/Fixtures/report-runtime-config.php', 'tests/Fixtures/report-sendmail.php',
        'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php',
        'include/global.php', 'include/auth.php', 'bin/legacy-console-handoff.php', 'bin/worker-io.php', 'lib/auth.php', 'lib/database.php', 'lib/functions.php',
        'lib/reports.php', 'lib/html_reports.php', 'include/cacti_version', self::RUNTIME, ...self::WORKERS,
    ];
}
