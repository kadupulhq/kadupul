<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform;

use Kadupul\Platform\Contract\NetworkAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NetworkAddressTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?string, bool}> */
    public static function addresses(): iterable
    {
        yield 'IPv4' => ['192.0.2.1', '192.0.2.1', null, false];
        yield 'IPv6' => ['2001:db8::1', '2001:db8::1', null, true];
        yield 'IPv4-mapped IPv6' => ['::ffff:192.0.2.1', '::ffff:192.0.2.1', null, true];
        yield 'link-local with interface' => ['fe80::1%eth0', 'fe80::1', 'eth0', true];
        yield 'link-local with index' => ['fe80::1%2', 'fe80::1', '2', true];
        yield 'link-local with VLAN interface' => ['fe80::1%en0.100', 'fe80::1', 'en0.100', true];
    }

    #[DataProvider('addresses')]
    public function testAcceptsAddresses(string $value, string $host, ?string $zone, bool $ipv6): void
    {
        $address = NetworkAddress::ip($value);

        self::assertSame($host, $address->host);
        self::assertSame($zone, $address->zone);
        self::assertSame($ipv6, $address->isIpv6());
        self::assertSame($value, $address->toString());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidAddresses(): iterable
    {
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
    }

    #[DataProvider('invalidAddresses')]
    public function testRefusesAnythingElseAsAnAddress(string $value): void
    {
        self::assertNull(NetworkAddress::tryIp($value));

        $this->expectException(\InvalidArgumentException::class);
        NetworkAddress::ip($value);
    }

    /** @return iterable<string, array{string}> */
    public static function hostNames(): iterable
    {
        yield 'single label' => ['localhost'];
        yield 'dotted' => ['poller-1.example.org'];
        yield 'leading digit' => ['3com.example'];
        yield 'longest label' => [str_repeat('a', 63) . '.example'];
    }

    #[DataProvider('hostNames')]
    public function testAcceptsHostNames(string $value): void
    {
        $name = NetworkAddress::hostName($value);

        self::assertSame($value, $name->toString());
        self::assertFalse($name->isIp);
        self::assertFalse($name->isIpv6());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidHostNames(): iterable
    {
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
    }

    #[DataProvider('invalidHostNames')]
    public function testRefusesInvalidHostNames(string $value): void
    {
        self::assertNull(NetworkAddress::tryHostName($value));

        $this->expectException(\InvalidArgumentException::class);
        NetworkAddress::hostName($value);
    }
}
