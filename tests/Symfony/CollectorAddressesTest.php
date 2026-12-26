<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CollectorAddresses;

use Kadupul\Collection\Domain\CollectorAddresses;

test('an address with a reverse name is compared by name and address', function (): void {
    $addresses = CollectorAddresses::of('192.0.2.10', static fn(string $ip): string => 'edge.example.net', unexpected(...), unexpected(...));
    expect($addresses->addresses)->toBe(['192.0.2.10'])
        ->and($addresses->hostnames)->toBe(['edge.example.net']);
});

test('an unresolved address is compared only as an address', function (): void {
    $addresses = CollectorAddresses::of('fe80::1%eth0', static fn(string $ip): string => $ip, unexpected(...), unexpected(...));
    expect($addresses->addresses)->toBe(['fe80::1%eth0'])
        ->and($addresses->hostnames)->toBe([]);
});

test('a qualified name adds its forward address and dns records', function (): void {
    $addresses = CollectorAddresses::of(
        'edge.example.net',
        unexpected(...),
        static fn(string $name): string => '192.0.2.10',
        static fn(string $name): array => [
            ['host' => 'edge.example.net', 'ip' => '192.0.2.10'],
            ['host' => 'alias.example.net', 'ip' => '192.0.2.11'],
            ['host' => ['not', 'a', 'string'], 'ipv6' => '2001:db8::1'],
        ],
    );
    expect($addresses->addresses)->toBe(['192.0.2.10', '192.0.2.11'])
        ->and($addresses->hostnames)->toBe(['edge.example.net', 'alias.example.net']);
});

test('an unresolved qualified name is compared only by name', function (): void {
    $addresses = CollectorAddresses::of("edge.example.net' OR '1'='1", unexpected(...), static fn(string $name): string => $name, static fn(string $name): array => []);
    expect($addresses->addresses)->toBe([])
        ->and($addresses->hostnames)->toBe(["edge.example.net' OR '1'='1"]);
});

test('a short name is compared by name and its forward address', function (): void {
    $resolved = CollectorAddresses::of('edge', unexpected(...), static fn(string $name): string => '192.0.2.10', unexpected(...));
    expect($resolved->addresses)->toBe(['192.0.2.10'])
        ->and($resolved->hostnames)->toBe(['edge']);

    $unresolved = CollectorAddresses::of('edge', unexpected(...), static fn(string $name): string => $name, unexpected(...));
    expect($unresolved->addresses)->toBe([])
        ->and($unresolved->hostnames)->toBe(['edge']);
});

function unexpected(string $value): never
{
    throw new \LogicException('Unexpected lookup of ' . $value);
}
