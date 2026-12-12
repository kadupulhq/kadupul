<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Runs the shipped address validators from their own files: the library
 * function and the ping class method. The address contract class is loaded by
 * the first call, so a non-scalar value is refused before and after it.
 */

$root = $argv[1];

require $root . '/include/global_constants.php';
require $root . '/lib/functions.php';
require $root . '/lib/ping.php';

$ping = new Net_Ping();
$result = array();

// The first call loads the address contract, and each validator loads it on
// its own when it is the first caller, so each order runs in its own process.
if ($argv[2] === 'ping-first') {
    $result['ping_array_before_load'] = $ping->is_ipaddress(array('127.0.0.1'));
    $result['ping_zone'] = $ping->is_ipaddress('fe80::1%eth0');
    $result['ping_object'] = $ping->is_ipaddress(new stdClass());
} else {
    $result['library_zone'] = is_ipaddress('fe80::1%eth0');
    $result['library_array'] = is_ipaddress(array('127.0.0.1'));
    $result['library_null'] = is_ipaddress(null);
    $result['library_bad_zone'] = is_ipaddress('192.0.2.1%eth0');
}

echo json_encode($result, JSON_THROW_ON_ERROR);
