<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Utilities;

/** The System Utilities maintenance actions, each one a POST that utilities.php accepted. */
enum UtilityOperation: string
{
    case PollerCache = 'poller-cache';
    case ResourceCache = 'resource-cache';
    case DataSourceStatistics = 'data-source-statistics';
    case SnmpAgentCache = 'snmp-agent-cache';
    case UserLog = 'user-log';
    case SnmpNotifications = 'snmp-notifications';

    /** The menu link the worker gives this operation, relative to the installation root. */
    public const string LINK_PREFIX = 'app.php/utilities/maintenance/';

    /** The utilities.php action that ran this operation; the notification purge was a flag on its log view. */
    public function legacyAction(): string
    {
        return match ($this) {
            self::PollerCache => 'clear_poller_cache',
            self::ResourceCache => 'rebuild_resource_cache',
            self::DataSourceStatistics => 'purge_data_source_statistics',
            self::SnmpAgentCache => 'rebuild_snmpagent_cache',
            self::UserLog => 'clear_user_log',
            self::SnmpNotifications => 'view_snmpagent_events',
        };
    }

    /** Seconds the worker may run. A poller cache rebuild reads every data source. */
    public function timeout(): float
    {
        return $this === self::PollerCache ? 3600.0 : 300.0;
    }

    public static function fromLink(string $link): ?self
    {
        return str_starts_with($link, self::LINK_PREFIX) ? self::tryFrom(substr($link, strlen(self::LINK_PREFIX))) : null;
    }
}
