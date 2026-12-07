#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// A sendmail stand-in for ReportWorkerNativeTest. It never delivers: it keeps
// the message in the test's own directory, or refuses it when asked to.
$spool = getenv('KADUPUL_REPORT_MAIL_SPOOL');
if (!is_string($spool) || !is_dir($spool)) {
    exit(75);
}
if (is_file($spool . '/refuse')) {
    exit(75);
}
$message = stream_get_contents(STDIN);
exit(file_put_contents($spool . '/' . bin2hex(random_bytes(8)) . '.eml', (string) $message) === false ? 74 : 0);
