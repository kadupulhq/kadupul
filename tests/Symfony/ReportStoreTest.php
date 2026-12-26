<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Reporting\Domain\ReportChanged;
use Kadupul\Reporting\Domain\ReportNameTooLong;
use Kadupul\Reporting\Domain\ReportOperation;
use Kadupul\Reporting\Infrastructure\Persistence\DbalReportStore;

/** DbalReportStore against SQLite; ReportStoreNativeTest repeats it on the shipped MySQL tables. */
require_once __DIR__ . '/ReportStoreFixture.php';

pest()->extend(ReportStoreFixture::class);

registerReportStoreTest();
