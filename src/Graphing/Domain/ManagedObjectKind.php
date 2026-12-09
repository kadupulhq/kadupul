<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * Console objects whose visibility follows the management graph and device
 * policies. The cases keep the rules of get_allowed_management_selection():
 * a graph needs its own graph permission and, unless it has no device, its
 * device's; a data source needs its device's or no device; a data source
 * debug check needs a permitted device, since a check without one has no
 * owner to scope it to.
 */
enum ManagedObjectKind: string
{
    case Graph = 'graph';
    case DataSource = 'data_source';
    case DebugDataSource = 'debug_data_source';
    case Device = 'device';

    /** The Symfony Security attribute the managed object voter decides. */
    public function securityAttribute(): string
    {
        return 'KADUPUL_MANAGE_' . strtoupper($this->value);
    }

    public static function fromSecurityAttribute(string $attribute): ?self
    {
        return array_find(self::cases(), static fn(self $kind): bool => $kind->securityAttribute() === $attribute);
    }

    /** The table that owns the object's id. */
    public function table(): string
    {
        return match ($this) {
            self::Graph => 'graph_local',
            self::DataSource, self::DebugDataSource => 'data_local',
            self::Device => 'host',
        };
    }
}
