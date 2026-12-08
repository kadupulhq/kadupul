<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Network;

use Kadupul\Collection\Application\Port\CollectorAddressResolver;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** The resolver functions pollers.php called, with their warnings suppressed as it did. */
#[AsAlias(CollectorAddressResolver::class)]
final readonly class PhpCollectorAddressResolver implements CollectorAddressResolver
{
    /** @param (\Closure(string): (list<array<mixed>>|false))|null $lookup dns_get_record() unless a test replaces the network */
    public function __construct(private ?\Closure $lookup = null) {}

    public function reverse(string $address): string
    {
        $name = @gethostbyaddr($address);
        return is_string($name) ? $name : $address;
    }

    public function forward(string $name): string
    {
        return @gethostbyname($name);
    }

    public function records(string $name): array
    {
        $records = @($this->lookup ?? dns_get_record(...))($name);
        if (!is_array($records)) {
            return [];
        }
        $found = [];
        foreach ($records as $record) {
            $found[] = array_filter($record, 'is_string', ARRAY_FILTER_USE_KEY);
        }
        return $found;
    }
}
