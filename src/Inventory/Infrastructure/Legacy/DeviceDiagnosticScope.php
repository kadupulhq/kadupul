<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

/** Ephemeral collector-boundary redaction; records the credentials actually used. */
final class DeviceDiagnosticScope
{
    /** @var ?array<string, array<string, mixed>> */
    private static ?array $hosts = null;

    /**
     * Starts collecting the credentials that must be redacted from diagnostic output.
     */
    public static function begin(): void
    {
        self::$hosts = [];
    }

    /**
     * Adds a device's SNMP credentials to the set to redact.
     * Ignored when no scope has been started.
     *
     * @param array<string, mixed> $host A device row; only its credential fields are kept.
     * @throws \RuntimeException When more than 512 distinct credential sets are collected.
     */
    public static function remember(#[\SensitiveParameter] array $host): void
    {
        if (self::$hosts === null) {
            return;
        }
        $credentials = array_intersect_key($host, \Kadupul\Inventory\Domain\DeviceSnmpConfiguration::CREDENTIAL_DEFAULTS);
        $key = hash('sha256', json_encode($credentials, JSON_THROW_ON_ERROR));
        self::$hosts[$key] = $credentials;
        if (count(self::$hosts) > 512) {
            throw new \RuntimeException('Diagnostic credential scope exceeded');
        }
    }

    /**
     * Redacts the collected credentials from every string in the payload and ends the scope.
     *
     * @param array<int|string, mixed> $payload Diagnostic output, possibly nested.
     * @return array<int|string, mixed> The payload with strings cleaned.
     * @throws \LogicException When no scope was started.
     */
    public static function finish(array $payload): array
    {
        try {
            if (self::$hosts === null) {
                throw new \LogicException('Diagnostic scope unavailable');
            }
            return self::cleanArray($payload, array_values(self::$hosts));
        } finally {
            self::discard();
        }
    }

    /**
     * @param array<int|string, mixed> $values
     * @param list<array<string, mixed>> $hosts
     * @return array<int|string, mixed>
     */
    private static function cleanArray(array $values, #[\SensitiveParameter] array $hosts): array
    {
        $cleaned = [];
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $cleaned[$key] = self::cleanArray($value, $hosts);
            } elseif (is_string($value)) {
                $cleaned[$key] = DeviceDiagnosticText::clean($value, ...$hosts);
            } else {
                $cleaned[$key] = $value;
            }
        }
        return $cleaned;
    }

    /**
     * Ends the scope and forgets the collected credentials.
     */
    public static function discard(): void
    {
        self::$hosts = null;
    }
}
