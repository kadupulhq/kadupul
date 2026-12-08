<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

ob_start();
$guest_account = true;
$auth_text = true;
include('./include/auth.php');
include_once('./lib/rrd.php');

require_once __DIR__ . '/include/vendor/autoload.php';
require_once __DIR__ . '/lib/graph_media.php';
graph_media_serve(false, $config);
