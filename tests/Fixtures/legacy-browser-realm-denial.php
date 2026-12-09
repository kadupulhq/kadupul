<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Fixed private fixture descriptor. No command field selects the script or mode.
// The test environment may name an extra realm other than the page's realm 1.
$consoleHandoff=[
    'page'=>'user_group_admin.php','path'=>'page_path','suffix'=>'/user_group_admin.php',
    'keys'=>[], 'valid'=>static fn(array $command):bool=>true, 'realm'=>(int) (getenv('KADUPUL_BROWSER_DENIAL_REALM') ?: 1),
    'run'=>static fn(array $command):array=>['outcome'=>'admitted'], 'json'=>0,
    'realm_denial'=>getenv('KADUPUL_BROWSER_DENIAL_OPT_IN')==='1',
];
require __DIR__.'/legacy-console-handoff.php';
