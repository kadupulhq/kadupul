<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

// worker-io.php refuses a non-CLI request before anything else runs.
require_once __DIR__ . '/worker-io.php';

// The System Utilities maintenance actions, moved from utilities.php with
// their bodies unchanged. Started by LegacyUtilityMaintenance for a POST whose
// CSRF token Symfony has checked; the handoff resumes the session and include/auth.php
// rechecks the account and realm 15 before anything below runs.
define('CACTI_LINK_SYNC_PERMISSIONS', true);
$consoleHandoff = [
    'page' => 'utilities.php',
    'path' => 'page_path',
    'suffix' => '/utilities.php',
    'keys' => ['operation'],
    'valid' => static fn(array $command): bool => in_array($command['operation'] ?? null, ['poller-cache', 'resource-cache', 'data-source-statistics', 'snmp-agent-cache', 'user-log', 'snmp-notifications'], true),
    'realm' => 15,
    'run' => static fn(array $command): array => kadupul_utilities_maintain($command['operation']),
    'json' => 0,
    'realm_denial' => true,
];
require __DIR__ . '/legacy-console-handoff.php';

/** @return array{outcome: string} */
function kadupul_utilities_maintain(string $operation): array
{
    switch ($operation) {
        case 'poller-cache':
            require_once __DIR__ . '/../lib/api_data_source.php';
            require_once __DIR__ . '/../lib/poller.php';
            require_once __DIR__ . '/../lib/utility.php';
            /* obtain timeout settings */
            $max_execution = ini_get('max_execution_time');
            ini_set('max_execution_time', '0');
            repopulate_poller_cache();
            ini_set('max_execution_time', $max_execution);

            break;
        case 'resource-cache':
            db_execute('DELETE FROM settings WHERE name LIKE "md5dirsum%"');
            db_execute('TRUNCATE TABLE poller_resource_cache');

            raise_message('resource_cache_rebuild');

            cacti_log('NOTE: Poller Resource Cache scheduled for rebuild by user ' . get_username($_SESSION['sess_user_id']), false, 'WEBUI');

            break;
        case 'data-source-statistics':
            $tables = array(
                'data_source_stats_daily',
                'data_source_stats_hourly',
                'data_source_stats_hourly_cache',
                'data_source_stats_hourly_last',
                'data_source_stats_monthly',
                'data_source_stats_weekly',
                'data_source_stats_yearly'
            );

            foreach ($tables as $table) {
                db_execute('TRUNCATE TABLE ' . $table);
            }

            cacti_log('NOTE: Kadupul DS Stats purged by user ' . get_username($_SESSION['sess_user_id']), false, 'WEBUI');
            raise_message('purge_dss', __('Data Source Statistics Purged.'), MESSAGE_LEVEL_INFO);

            break;
        case 'snmp-agent-cache':
            require_once __DIR__ . '/../lib/snmpagent.php';
            snmpagent_cache_rebuilt();

            break;
        case 'user-log':
            kadupul_utilities_clear_user_log();

            break;
        case 'snmp-notifications':
            db_execute('TRUNCATE table snmpagent_notifications_log');

            break;
    }

    return ['outcome' => 'done'];
}

/** utilities_clear_user_log() from utilities.php. */
function kadupul_utilities_clear_user_log(): void
{
    $users = db_fetch_assoc('SELECT id, username FROM user_auth');

    if (cacti_sizeof($users)) {
        /* remove active users */
        foreach ($users as $user) {
            $total_login_rows = db_fetch_cell_prepared(
                'SELECT COUNT(username)
                FROM user_log
                WHERE user_id = ?
                AND username = ?
                AND result IN (1)',
                array($user['id'], $user['username'])
            );

            $total_token_rows = db_fetch_cell_prepared(
                'SELECT COUNT(username)
                FROM user_log
                WHERE user_id = ?
                AND username = ?
                AND result IN (2)',
                array($user['id'], $user['username'])
            );

            if ($total_login_rows > 1) {
                db_execute_prepared(
                    'DELETE
                    FROM user_log
                    WHERE user_id = ?
                    AND username = ?
                    AND result IN(1)
                    ORDER BY time LIMIT ' . ((int) $total_login_rows - 1),
                    array($user['id'], $user['username'])
                );
            }

            if ($total_token_rows > 1) {
                db_execute_prepared(
                    'DELETE
                    FROM user_log
                    WHERE user_id = ?
                    AND username = ?
                    AND result IN(2)
                    ORDER BY time
                    LIMIT ' . ((int) $total_token_rows - 1),
                    array($user['id'], $user['username'])
                );
            }

            db_execute_prepared(
                'DELETE
                FROM user_log
                WHERE user_id = ?
                AND username = ?
                AND result = 0',
                array($user['id'], $user['username'])
            );
        }
    }

    /* delete inactive users, including when no accounts remain */
    db_execute('DELETE
            FROM user_log
            WHERE NOT EXISTS (
                SELECT 1 FROM user_auth
                WHERE user_auth.id = user_log.user_id
                AND user_auth.username = user_log.username
            )');
}
