<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Application\Port;

/** The DNS lookups pollers.php used to find another collector with the same address. */
interface CollectorAddressResolver
{
    /** gethostbyaddr(): the name, or the address itself when unresolved. */
    public function reverse(string $address): string;

    /** gethostbyname(): the IPv4 address, or the name itself when unresolved. */
    public function forward(string $name): string;

    /** @return list<array<string, mixed>> dns_get_record() records, or none */
    public function records(string $name): array;
}
