<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Collection\Domain\CollectorAddresses;
use PHPUnit\Framework\TestCase;

final class CollectorAddressesTest extends TestCase
{
    public function testAnAddressWithAReverseNameIsComparedByNameAndAddress(): void
    {
        $addresses = CollectorAddresses::of('192.0.2.10', static fn(string $ip): string => 'edge.example.net', self::unexpected(...), self::unexpected(...));
        self::assertSame(['192.0.2.10'], $addresses->addresses);
        self::assertSame(['edge.example.net'], $addresses->hostnames);
    }

    public function testAnUnresolvedAddressIsComparedOnlyAsAnAddress(): void
    {
        $addresses = CollectorAddresses::of('fe80::1%eth0', static fn(string $ip): string => $ip, self::unexpected(...), self::unexpected(...));
        self::assertSame(['fe80::1%eth0'], $addresses->addresses);
        self::assertSame([], $addresses->hostnames);
    }

    public function testAQualifiedNameAddsItsForwardAddressAndDnsRecords(): void
    {
        $addresses = CollectorAddresses::of(
            'edge.example.net',
            self::unexpected(...),
            static fn(string $name): string => '192.0.2.10',
            static fn(string $name): array => [
                ['host' => 'edge.example.net', 'ip' => '192.0.2.10'],
                ['host' => 'alias.example.net', 'ip' => '192.0.2.11'],
                ['host' => ['not', 'a', 'string'], 'ipv6' => '2001:db8::1'],
            ],
        );
        self::assertSame(['192.0.2.10', '192.0.2.11'], $addresses->addresses);
        self::assertSame(['edge.example.net', 'alias.example.net'], $addresses->hostnames);
    }

    public function testAnUnresolvedQualifiedNameIsComparedOnlyByName(): void
    {
        $addresses = CollectorAddresses::of("edge.example.net' OR '1'='1", self::unexpected(...), static fn(string $name): string => $name, static fn(string $name): array => []);
        self::assertSame([], $addresses->addresses);
        self::assertSame(["edge.example.net' OR '1'='1"], $addresses->hostnames);
    }

    public function testAShortNameIsComparedByNameAndItsForwardAddress(): void
    {
        $resolved = CollectorAddresses::of('edge', self::unexpected(...), static fn(string $name): string => '192.0.2.10', self::unexpected(...));
        self::assertSame(['192.0.2.10'], $resolved->addresses);
        self::assertSame(['edge'], $resolved->hostnames);

        $unresolved = CollectorAddresses::of('edge', self::unexpected(...), static fn(string $name): string => $name, self::unexpected(...));
        self::assertSame([], $unresolved->addresses);
        self::assertSame(['edge'], $unresolved->hostnames);
    }

    private static function unexpected(string $value): never
    {
        throw new \LogicException('Unexpected lookup of ' . $value);
    }
}
