<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace IpAddressZoneTest;

/*
 * is_ipaddress() and Net_Ping::is_ipaddress() check the whole string: an IPv6
 * zone index must name an interface, and an IPv4 address takes no zone.
 */

require_once dirname(__DIR__, 4) . '/include/global_constants.php';
require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

eval('namespace IpAddressZoneTest; ' . \test_php_function_source((string) file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php'), 'is_ipaddress'));
eval('namespace IpAddressZoneTest; ' . preg_replace('/^<\?php\s*/', '', (string) file_get_contents(dirname(__DIR__, 4) . '/lib/ping.php')));

function zone_check(string $copy, $value): bool
{
	return $copy === 'Net_Ping' ? (new Net_Ping())->is_ipaddress($value) : is_ipaddress($value);
}

\dataset('ip_zone_checks', array('lib/functions.php', 'Net_Ping'));

test('addresses and interface zones are accepted', function (string $copy, string $address) {
	expect(zone_check($copy, $address))->toBeTrue();
})->with('ip_zone_checks')->with(array(
	'IPv4'               => '192.0.2.1',
	'IPv6'               => '2001:db8::1',
	'link-local zone'    => 'fe80::1%eth0',
	'numeric zone'       => 'fe80::1%12',
	'VLAN zone'          => 'fe80::1%en0.100',
	'bridge zone'        => 'fe80::1%br-ab_1',
));

test('zones that do not name an interface are rejected', function (string $copy, $address) {
	expect(zone_check($copy, $address))->toBeFalse();
})->with('ip_zone_checks')->with(array(
	'IPv4 with a zone'   => '192.0.2.1%eth0',
	'empty zone'         => 'fe80::1%',
	'second separator'   => 'fe80::1%eth0%eth1',
	'space in zone'      => 'fe80::1%eth 0',
	'quote in zone'      => "fe80::1%eth0'",
	'zone too long'      => 'fe80::1%' . str_repeat('a', 65),
	'host name'          => 'not-an-address',
	'empty'              => '',
	'null'               => null,
));
