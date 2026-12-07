<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Contract;

/**
 * An IP address, with an optional IPv6 zone index, or an RFC 1123 host name.
 *
 * Callers pass an accepted value on whole to SQL, commands and sockets, so the
 * whole string is validated: a zone index is an interface name or number and
 * only follows an IPv6 address. Acceptance is not encoding; each sink still
 * binds or escapes the value.
 */
final readonly class NetworkAddress
{
    private const ZONE = '/\A[A-Za-z0-9_.-]{1,64}\z/';

    private const HOST_NAME = '/\A(?=.{1,253}\z)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\z/';

    private function __construct(
        public string $host,
        public ?string $zone,
        public bool $isIp,
    ) {}

    /**
     * @throws \InvalidArgumentException when $value is not an IP address
     */
    public static function ip(string $value): self
    {
        return self::tryIp($value) ?? throw new \InvalidArgumentException('Enter an IPv4 or IPv6 address.');
    }

    /** Return the IP address in $value, or null when $value is anything else. */
    public static function tryIp(string $value): ?self
    {
        $zone = null;
        if (str_contains($value, '%')) {
            [$value, $zone] = explode('%', $value, 2);
        }

        if (filter_var($value, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        if ($zone !== null && (!str_contains($value, ':') || preg_match(self::ZONE, $zone) !== 1)) {
            return null;
        }

        return new self($value, $zone, true);
    }

    /**
     * @throws \InvalidArgumentException when $value is not an RFC 1123 host name
     */
    public static function hostName(string $value): self
    {
        return self::tryHostName($value) ?? throw new \InvalidArgumentException('Enter a host name.');
    }

    /** Return the RFC 1123 host name in $value, or null when it is not one. */
    public static function tryHostName(string $value): ?self
    {
        return preg_match(self::HOST_NAME, $value) === 1 ? new self($value, null, false) : null;
    }

    public function isIpv6(): bool
    {
        return $this->isIp && str_contains($this->host, ':');
    }

    /** The address as accepted, including any zone index. */
    public function toString(): string
    {
        return $this->zone === null ? $this->host : $this->host . '%' . $this->zone;
    }
}
