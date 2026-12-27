<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\Graphing\Infrastructure\Legacy\NativeGraphMedia;

ob_start();
$guest_account = true;
$auth_text = true;
include('./include/auth.php');
include_once('./lib/rrd.php');

require_once __DIR__ . '/include/vendor/autoload.php';
(new NativeGraphMedia(static fn(): string => __('The Kadupul Poller has not run yet.')))->serve(false, $config['poller_id'] == 1, $config['url_path']);
