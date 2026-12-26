<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\NetworkAddress;

use Kadupul\Platform\Contract\NetworkAddress;

dataset('addresses', function (): iterable {
    yield 'IPv4' => ['192.0.2.1', '192.0.2.1', null, false];
    yield 'IPv6' => ['2001:db8::1', '2001:db8::1', null, true];
    yield 'IPv4-mapped IPv6' => ['::ffff:192.0.2.1', '::ffff:192.0.2.1', null, true];
    yield 'link-local with interface' => ['fe80::1%eth0', 'fe80::1', 'eth0', true];
    yield 'link-local with index' => ['fe80::1%2', 'fe80::1', '2', true];
    yield 'link-local with VLAN interface' => ['fe80::1%en0.100', 'fe80::1', 'en0.100', true];
});

test('accepts addresses', function (string $value, string $host, ?string $zone, bool $ipv6): void {
    $address = NetworkAddress::ip($value);

    expect($address->host)->toBe($host)
        ->and($address->zone)->toBe($zone)
        ->and($address->isIpv6())->toBe($ipv6)
        ->and($address->toString())->toBe($value);
})->with('addresses');

dataset('invalid addresses', function (): iterable {
    yield 'empty' => [''];
    yield 'host name' => ['host.example'];
    yield 'IPv4 with zone' => ['192.0.2.1%eth0'];
    yield 'empty zone' => ['fe80::1%'];
    yield 'zone without address' => ['%eth0'];
    yield 'space in zone' => ['fe80::1%eth0 x'];
    yield 'quote in zone' => ["fe80::1%eth0'"];
    yield 'second separator' => ['fe80::1%eth0%x'];
    yield 'line break in zone' => ["fe80::1%eth0\n"];
    yield 'zone over 64 characters' => ['fe80::1%' . str_repeat('a', 65)];
    yield 'bracketed' => ['[::1]'];
    yield 'with port' => ['192.0.2.1:161'];
    yield 'leading zero octet' => ['01.2.3.4'];
});

test('refuses anything else as an address', function (string $value): void {
    expect(NetworkAddress::tryIp($value))->toBeNull();

    $this->expectException(\InvalidArgumentException::class);
    NetworkAddress::ip($value);
})->with('invalid addresses');

dataset('host names', function (): iterable {
    yield 'single label' => ['localhost'];
    yield 'dotted' => ['poller-1.example.org'];
    yield 'leading digit' => ['3com.example'];
    yield 'longest label' => [str_repeat('a', 63) . '.example'];
});

test('accepts host names', function (string $value): void {
    $name = NetworkAddress::hostName($value);

    expect($name->toString())->toBe($value)
        ->and($name->isIp)->toBeFalse()
        ->and($name->isIpv6())->toBeFalse();
})->with('host names');

dataset('invalid host names', function (): iterable {
    yield 'empty' => [''];
    yield 'leading hyphen' => ['-host'];
    yield 'trailing hyphen' => ['host-.example'];
    yield 'empty label' => ['host..example'];
    yield 'underscore' => ['host_name'];
    yield 'space' => ['host name'];
    yield 'label over 63 characters' => [str_repeat('a', 64) . '.example'];
    yield 'name over 253 characters' => [implode('.', array_fill(0, 64, 'abc'))];
    yield 'line break' => ["host\n"];
    yield 'IPv6' => ['::1'];
});

test('refuses invalid host names', function (string $value): void {
    expect(NetworkAddress::tryHostName($value))->toBeNull();

    $this->expectException(\InvalidArgumentException::class);
    NetworkAddress::hostName($value);
})->with('invalid host names');
