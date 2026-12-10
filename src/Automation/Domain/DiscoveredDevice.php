<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Domain;

/** An automation_devices row a discovery found and has not yet added. */
final readonly class DiscoveredDevice
{
    public const array REVISION_COLUMNS = ['id', 'network_id', 'hostname', 'ip', 'snmp_version', 'snmp_port', 'sysName', 'sysDescr', 'os', 'snmp', 'up', 'time'];

    public function __construct(public int $id, public int $networkId, public string $hostname, public string $ip, public string $revision) {}

    /** The confirmation's label, as automation_devices.php built it. */
    public function label(): string
    {
        return ($this->hostname !== '' ? $this->hostname : 'unknown') . ' (' . $this->ip . ')';
    }

    /** @param array<string, mixed> $row */
    public static function revisionOf(array $row): string
    {
        $values = [];
        foreach (self::REVISION_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            $values[] = $value === null ? null : (is_scalar($value) ? (string) $value : '');
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
