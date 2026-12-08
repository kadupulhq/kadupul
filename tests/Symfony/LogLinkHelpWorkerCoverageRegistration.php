<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

/** Binds the log, link and help worker coverage to its producer and inputs. */
final class LogLinkHelpWorkerCoverageRegistration
{
    public const string PRODUCER = 'tests/Fixtures/log-link-help-worker-coverage.php';
    public const array MARKERS = ['native-log-link-help-worker-completed'];
    public const array RUNTIMES = [
        'src/Platform/Infrastructure/Legacy/LogViewRuntime.php',
        'src/Platform/Infrastructure/Legacy/LogPatternBudget.php',
        'src/Platform/Infrastructure/Legacy/LogPurgeRuntime.php',
        'src/Platform/Infrastructure/Legacy/HelpErrorRuntime.php',
        'src/Navigation/Infrastructure/Legacy/ExternalLinkContentRuntime.php',
    ];
    public const array WORKERS = ['bin/legacy-log-view.php', 'bin/legacy-log-purge.php', 'bin/legacy-help-error.php', 'bin/legacy-external-link.php'];
    public const array SOURCES = [
        'composer.lock', 'tests/composer.lock', 'cacti.sql', self::PRODUCER,
        'tests/Symfony/LogLinkHelpWorkerCoverageRegistration.php', 'tests/Symfony/LogLinkHelpWorkerNativeTest.php',
        'tests/Fixtures/log-link-help-runtime-config.php', 'tests/Fixtures/browser-realm-denial-session.php',
        'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php',
        'include/auth.php', 'include/global.php', 'bin/legacy-console-handoff.php', 'lib/auth.php', 'lib/clog_webapi.php', 'lib/database.php', 'lib/functions.php',
        'lib/html_utility.php', 'include/cacti_version', ...self::RUNTIMES, ...self::WORKERS,
    ];
}
