<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

/** Binds the RRD Cleaner and spike removal worker coverage to its producer and inputs. */
final class RrdCleanerWorkerCoverageRegistration
{
    public const string PRODUCER = 'tests/Fixtures/rrd-cleaner-worker-coverage.php';
    public const array MARKERS = ['native-rrd-cleaner-worker-completed'];
    public const array WORKERS = ['bin/legacy-rrd-file-list.php', 'bin/legacy-spike-removal.php'];
    public const array SOURCES = [
        'composer.lock', 'tests/composer.lock', 'cacti.sql', self::PRODUCER,
        'tests/Symfony/RrdCleanerWorkerCoverageRegistration.php', 'tests/Symfony/NativeLegacyInstallation.php',
        'tests/Symfony/RrdFileListWorkerNativeTest.php', 'tests/Symfony/SpikeRemovalWorkerNativeTest.php',
        'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php',
        'tests/Fixtures/rrd-fake-proxy.php', 'tests/Helpers/RrdFakeProxy.php',
        'include/cli_check.php', 'include/global.php', 'bin/worker-io.php', 'lib/auth.php', 'lib/database.php', 'lib/functions.php',
        'lib/rrd.php', 'lib/spikekill.php', 'include/cacti_version', ...self::WORKERS,
    ];
}
