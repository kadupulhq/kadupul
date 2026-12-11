<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Domain;

/**
 * The addresses and host names pollers.php compared with the other
 * collectors before saving a hostname or database host. Every value is data
 * for a bound query; none is ever part of SQL text.
 */
final readonly class CollectorAddresses
{
    /**
     * @param list<string> $addresses compared whole
     * @param list<string> $hostnames compared whole and by their first label
     */
    public function __construct(
        public array $addresses,
        public array $hostnames,
    ) {}

    /** True for an IPv4 or IPv6 address, ignoring an IPv6 zone index as is_ipaddress() does. */
    public static function isAddress(string $value): bool
    {
        return filter_var(explode('%', $value, 2)[0], FILTER_VALIDATE_IP) !== false;
    }

    /**
     * Builds the candidates as poller_check_duplicate_poller_id() did.
     *
     * @param \Closure(string): string $reverse gethostbyaddr(), returning the input when unresolved
     * @param \Closure(string): string $forward gethostbyname(), returning the input when unresolved
     * @param \Closure(string): list<array<string, mixed>> $records dns_get_record()
     */
    public static function of(string $host, \Closure $reverse, \Closure $forward, \Closure $records): self
    {
        $addresses = [];
        $hostnames = [];
        if (self::isAddress($host)) {
            $name = $reverse($host);
            if ($name !== $host) {
                $hostnames[$name] = $name;
            } else {
                $addresses[$name] = $name;
            }
            $addresses[$host] = $host;
        } elseif (str_contains($host, '.')) {
            $ip = $forward($host);
            if ($ip !== $host) {
                $addresses[$ip] = $ip;
            }
            $hostnames[$host] = $host;
            foreach ($records($host) as $record) {
                // Legacy added the record's host twice, for 'target' and for 'host'.
                if (is_string($record['host'] ?? null)) {
                    $hostnames[$record['host']] = $record['host'];
                }
                if (is_string($record['ip'] ?? null)) {
                    $addresses[$record['ip']] = $record['ip'];
                }
            }
        } else {
            // pollers.php meant to compare the short name too, but stored it in a
            // misspelt variable, so an unresolved short name matched every other
            // collector. The name is compared here as intended.
            $hostnames[$host] = $host;
            $ip = $forward($host);
            if ($ip !== $host) {
                $addresses[$ip] = $ip;
            }
        }
        return new self(array_values(array_map('strval', $addresses)), array_values(array_map('strval', $hostnames)));
    }
}
