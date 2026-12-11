<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Diagnostics;

enum DiagnosticScreen: string
{
    case Menu = 'menu';
    case Summary = 'summary';
    case Database = 'database';
    case DatabaseSettings = 'database-settings';
    case DatabaseStatus = 'database-status';
    case Php = 'php';
    case Changelog = 'changelog';
    case Boost = 'boost';
    case PollerCache = 'poller-cache';
    case DataQueryCache = 'data-query-cache';

    public function title(): string
    {
        return match ($this) {
            self::Menu => 'System Utilities', self::Summary => 'Technical Support',
            self::Database => 'Database Tables', self::DatabaseSettings => 'Database Settings',
            self::DatabaseStatus => 'Database Status', self::Php => 'PHP Information',
            self::Changelog => 'ChangeLog', self::Boost => 'Boost Status',
            self::PollerCache => 'Poller Cache', self::DataQueryCache => 'Data Query Cache',
        };
    }

    /** The view_tech tab of utilities.php this view replaced, for the screens that had one. */
    public function technicalSupportTab(): ?string
    {
        return match ($this) {
            self::Summary => 'summary', self::Database => 'database',
            self::DatabaseSettings => 'dbsettings', self::DatabaseStatus => 'dbstatus',
            self::Php => 'phpinfo', self::Changelog => 'changelog',
            default => null,
        };
    }

    public static function fromTechnicalSupportTab(string $tab): ?self
    {
        return array_find(self::cases(), static fn(self $screen): bool => $screen->technicalSupportTab() === $tab);
    }
}
