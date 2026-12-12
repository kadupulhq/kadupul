<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Security\IpAddressZone;

use RuntimeException;

/*
 * Callers hand an accepted address on whole, so the IPv6 zone index must be
 * an interface name or number, and an IPv4 address takes none. Both shipped
 * validators run: the library function and the ping class method.
 */

$root = dirname(__DIR__, 3);

require_once $root . '/tests/Helpers/PhpSource.php';
require_once $root . '/src/Platform/Contract/NetworkAddress.php';

foreach (array('lib/functions.php' => 'function', 'lib/ping.php' => 'method') as $file => $kind) {
    $source = file_get_contents($root . '/' . $file);
    if (!is_string($source)) {
        throw new RuntimeException('Unreadable ' . $file);
    }
    $function = \test_php_function_source($source, 'is_ipaddress');
    // nosemgrep: php.lang.security.eval-use.eval-use
    eval('namespace ' . __NAMESPACE__ . '; ' . ($kind === 'function' ? $function : 'final class PingValidator { ' . $function . ' }'));
}

function validators(): array
{
    return array(
        'library' => static fn(string $address): bool => is_ipaddress($address),
        'ping' => static fn(string $address): bool => (new PingValidator())->is_ipaddress($address),
    );
}

test('addresses with an interface zone are accepted', function (string $address) {
    foreach (validators() as $name => $validate) {
        expect($validate($address))->toBeTrue($name);
    }
})->with(array('fe80::1%eth0', 'fe80::1%2', 'fe80::1%en0.100', 'fe80::1%vlan_1-a', '192.0.2.1', '2001:db8::1'));

test('zones that are not an interface name, or that follow IPv4, are refused', function (string $address) {
    foreach (validators() as $name => $validate) {
        expect($validate($address))->toBeFalse($name);
    }
})->with(array(
    'IPv4 with zone' => '192.0.2.1%eth0',
    'empty zone' => 'fe80::1%',
    'space in zone' => 'fe80::1%eth0 x',
    'quote in zone' => "fe80::1%eth0'",
    'second percent' => 'fe80::1%eth0%x',
    'newline in zone' => "fe80::1%eth0\n",
    'zone too long' => 'fe80::1%' . str_repeat('a', 65),
    'no address' => '%eth0',
));
