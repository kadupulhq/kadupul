<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions;

/** Binds the Plugin Management worker coverage to its producer and inputs. */
final class PluginManagementCoverageRegistration
{
    public const string PRODUCER = 'tests/Fixtures/plugin-management-coverage.php';
    public const array MARKERS = ['native-plugin-management-worker-completed'];
    public const string RUNTIME = 'src/Extensions/Infrastructure/Legacy/PluginManagementRuntime.php';
    public const array WORKERS = ['bin/legacy-plugin-list.php', 'bin/legacy-plugin-action.php'];
    public const array SOURCES = [
        'composer.lock', 'tests/composer.lock', 'cacti.sql', self::PRODUCER,
        'tests/Symfony/Extensions/PluginManagementCoverageRegistration.php', 'tests/Symfony/Extensions/PluginManagementNativeTest.php',
        'tests/Fixtures/browser-realm-denial-global.php', 'tests/Fixtures/browser-realm-denial-session.php',
        'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php',
        'include/auth.php', 'bin/legacy-console-handoff.php', 'lib/auth.php', 'lib/database.php', 'lib/functions.php', 'lib/plugins.php',
        'lib/html_utility.php', 'include/cacti_version', self::RUNTIME, ...self::WORKERS,
    ];
}
