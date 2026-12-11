<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

/** Binds the settings worker coverage to its producer and inputs. */
final class SettingsWorkerCoverageRegistration
{
    public const string PRODUCER = 'tests/Fixtures/settings-worker-coverage.php';
    public const array MARKERS = ['native-settings-worker-completed'];
    /** The worker body and the settings rules it runs, measured in place. */
    public const array RUNTIME = [
        'lib/settings_worker.php',
        'src/Platform/Infrastructure/Legacy/SettingsRuntime.php',
        'src/Platform/Domain/Settings/SettingsField.php',
        'src/Platform/Domain/Settings/SettingsPage.php',
        'src/Platform/Domain/Settings/SettingsSubmission.php',
        'src/Platform/Domain/Settings/SettingsChange.php',
    ];
    public const array WORKERS = ['bin/legacy-settings.php'];
    public const array SOURCES = [
        'composer.lock', 'tests/composer.lock', 'cacti.sql', self::PRODUCER,
        'tests/Symfony/SettingsWorkerCoverageRegistration.php', 'tests/Symfony/SettingsWorkerNativeTest.php',
        'tests/Fixtures/settings-worker-native-global.php',
        'tests/Fixtures/browser-realm-denial-global.php', 'tests/Fixtures/browser-realm-denial-session.php',
        'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php',
        'include/auth.php', 'include/global_settings.php', 'bin/legacy-console-handoff.php', 'bin/worker-io.php', 'lib/auth.php', 'lib/database.php',
        'lib/functions.php', 'lib/plugins.php', 'lib/mib_cache.php', 'lib/poller.php', 'lib/snmpagent.php', 'lib/html_utility.php', 'include/cacti_version',
        ...self::RUNTIME, ...self::WORKERS,
    ];
}
