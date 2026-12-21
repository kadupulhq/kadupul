<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2004-2026 The Cacti Group
// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-2.0-or-later

namespace Kadupul\Platform\Infrastructure\Legacy;

/** Shared native legacy plugin ordering and pruning; callers own upgrade failure policy. */
final class LegacyUpgradePluginLifecycle
{
    /**
     * Retain the legacy locals visible to setup.php and includes/database.php.
     * @param list<string>|null $preorder
     * @param-out list<string> $preorder
     * @return list<string>
     */
    public static function orderedDirectories(?array &$preorder, mixed &$p): array
    {
        global $config;

        $basePath = is_array($config) && is_string($config['base_path'] ?? null) ? $config['base_path'] : '';

        // Upgrade plugins now
        $plugins = glob($basePath . '/plugins/*', GLOB_ONLYDIR);

        // Do syslog and thold first if found
        $preorder ??= [];
        $preorder[] = $basePath . '/plugins/thold';
        $preorder[] = $basePath . '/plugins/syslog';

        foreach ($plugins === false ? [] : $plugins as $p) {
            if (str_contains($p, 'thold')) {
                // Skip, upgrading this first
            } elseif (str_contains($p, 'syslog')) {
                // Skip, upgrading this second
            } else {
                $preorder[] = $p;
            }
        }

        return $preorder;
    }

    public static function prune(): void
    {
        global $config;

        $basePath = is_array($config) && is_string($config['base_path'] ?? null) ? $config['base_path'] : '';

        // Unregister plugins that no longer exist
        // We keep legacy tables due to potential
        // issues.

        print '---------------------------------------------------------------------------------------------' . PHP_EOL;
        cacti_log('NOTE: Pruning invalid and deprecated plugins while preserving tables', true, 'UPGRADE');

        $plugins = db_fetch_assoc('SELECT directory FROM plugin_config');
        if (is_array($plugins) && cacti_sizeof($plugins) > 0) {
            foreach ($plugins as $p) {
                if (!is_array($p) || !is_scalar($p['directory'] ?? null)) {
                    continue;
                }
                $pname = (string) $p['directory'];

                if (!file_exists($basePath . '/plugins/' . $pname . '/INFO')) {
                    if (file_exists($basePath . '/plugins/' . $pname . '/setup.php')) {
                        cacti_log("NOTE: Uninstalling Plugin $pname which is not supported.  Preserving tables.", true, 'UPGRADE');

                        api_plugin_uninstall($pname, false);
                    } else {
                        cacti_log("NOTE: Uninstalling Plugin $pname which is not supported and setup.php not found.  Preserving tables.", true, 'UPGRADE');
                        db_execute_prepared('DELETE FROM plugin_config WHERE directory = ?', array($pname));
                        db_execute_prepared('DELETE FROM plugin_db_changes WHERE plugin = ?', array($pname));
                        db_execute_prepared('DELETE FROM plugin_hooks WHERE name = ?', array($pname));
                        db_execute_prepared('DELETE FROM plugin_realms WHERE plugin = ?', array($pname));
                    }
                }
            }
        }
        print '---------------------------------------------------------------------------------------------' . PHP_EOL;
    }
}
