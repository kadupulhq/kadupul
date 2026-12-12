<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Runs one bin/legacy-settings.php command after include/auth.php has built
 * $settings and $tabs: binds SettingsRuntime to the legacy database, hook and
 * mail functions. Only data is returned: never HTML, and never a stored secret.
 *
 * @param array{operation: string, tab: ?string, fields: array<mixed>} $command
 * @return array<string, mixed>
 */
function settings_worker_run(array $command): array
{
    $backend = new class implements \Kadupul\Platform\Infrastructure\Legacy\SettingsBackend {
        public function stored(string $name, bool $local): ?string
        {
            $row = db_fetch_row_prepared('SELECT value FROM settings WHERE name = ?', [$name], true, $local ? $GLOBALS['local_db_cnn_id'] : false);

            return is_array($row) && array_key_exists('value', $row) ? (string) $row['value'] : null;
        }

        public function rows(string $sql): array
        {
            $rows = db_fetch_assoc($sql);

            return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
        }

        public function languages(): array
        {
            $locales = get_installed_locales();

            return array_combine(array_map(strval(...), array_keys($locales)), array_map(strval(...), array_values($locales)));
        }

        public function colors(): array
        {
            $colors = [];
            foreach (db_fetch_assoc('SELECT id, hex FROM colors ORDER BY SUBSTRING(hex, 0, 2), SUBSTRING(hex, 2, 2), SUBSTRING(hex, 4, 2)') ?: [] as $row) {
                $colors[(int) $row['id']] = (string) $row['hex'];
            }

            return $colors;
        }

        public function treeBranches(int $treeId): array
        {
            $branches = [];
            foreach (db_fetch_assoc_prepared('SELECT id, title FROM graph_tree_items WHERE graph_tree_id = ? AND host_id = 0 AND local_graph_id = 0 ORDER BY parent, position', [$treeId]) ?: [] as $row) {
                $branches[(int) $row['id']] = (string) $row['title'];
            }

            return $branches;
        }

        public function usableRegex(string $expression): bool
        {
            return is_usable_regex($expression, '');
        }

        public function collectors(): int
        {
            return (int) db_fetch_cell("SELECT COUNT(*) FROM poller WHERE disabled = ''");
        }

        public function save(\Kadupul\Platform\Domain\Settings\SettingsChange $change): void
        {
            // One statement per database: the rows go in together, in submission order.
            [$main, $local] = self::replace($change->writes);
            db_begin_transaction();
            try {
                if ($main !== null) {
                    db_execute_prepared($main['sql'], $main['parameters']);
                }
                if ($change->templateUser !== null) {
                    // The template account only supplies new users' settings; it never signs in.
                    db_execute_prepared("UPDATE user_auth SET enabled = '' WHERE id = ?", [$change->templateUser]);
                }
                db_commit_transaction();
            } catch (\Throwable $error) {
                db_rollback_transaction();
                throw $error;
            }
            if ($local !== null) {
                db_execute_prepared($local['sql'], $local['parameters'], true, $GLOBALS['local_db_cnn_id']);
            }
            if ($change->clearAuthCache) {
                db_execute('TRUNCATE TABLE user_auth_cache');
            }
        }

        public function afterSave(): void
        {
            snmpagent_global_settings_update();
            api_plugin_hook_function('global_settings_update');
        }

        public function replicate(array $rows): array
        {
            $gone = (int) read_config_option('poller_interval') * 2;
            $collectors = db_fetch_assoc("SELECT id, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) AS last_polled
                FROM poller WHERE id > 1 AND disabled = ''");
            $collectors = is_array($collectors) ? array_values(array_filter($collectors, 'is_array')) : [];
            $sql = 'INSERT INTO settings (name, value) VALUES ' . implode(', ', array_fill(0, count($rows), '(?, ?)'))
                . ' ON DUPLICATE KEY UPDATE value = VALUES(value)';
            $parameters = array_merge(...array_map(static fn(array $row): array => [$row['name'], $row['value']], $rows));
            $outcome = static function (array $collector) use ($gone, $sql, $parameters): string {
                if ((int) $collector['last_polled'] > $gone) {
                    return 'skipped';
                }
                try {
                    $connection = poller_connect_to_remote((int) $collector['id']);

                    return $connection && db_execute_prepared($sql, $parameters, false, $connection) !== false ? 'replicated' : 'failed';
                } catch (\Throwable) {
                    return 'failed';
                }
            };

            return array_combine(array_map(static fn(array $collector): int => (int) $collector['id'], $collectors), array_map($outcome, $collectors));
        }

        /**
         * @param list<array{name: string, value: string, local: bool}> $writes
         * @return array{0: ?array{sql: string, parameters: list<string>}, 1: ?array{sql: string, parameters: list<string>}}
         */
        private static function replace(array $writes): array
        {
            $statement = static function (bool $local) use ($writes): ?array {
                $rows = array_values(array_filter($writes, static fn(array $write): bool => $write['local'] === $local));

                return $rows === [] ? null : [
                    'sql' => 'REPLACE INTO settings (name, value) VALUES ' . implode(', ', array_fill(0, count($rows), '(?, ?)')),
                    'parameters' => array_merge(...array_map(static fn(array $write): array => [$write['name'], $write['value']], $rows)),
                ];
            };

            return [$statement(false), $statement(true)];
        }

        public function forgetCachedSettings(): void
        {
            kill_session_var('sess_config_array');
        }

        public function phrases(string $tabLabel): array
        {
            return [
                'title' => __('Kadupul Settings (%s)%s', $tabLabel, ''),
                'save' => __('Save'),
                'test_email' => __('Send a Test Email'),
                'test_email_results' => __('Test Email Results'),
                'local_paths' => __('NOTE: Path Settings on this Tab are only saved locally!'),
                'interval' => __('Poller Interval must be less than Cron Interval'),
            ];
        }

        public function translate(string $message, int|string ...$arguments): string
        {
            return (string) __($message, ...$arguments);
        }
    };
    $config = $GLOBALS['config'];
    $runtime = new \Kadupul\Platform\Infrastructure\Legacy\SettingsRuntime($backend, (int) $config['poller_id'], ($GLOBALS['disable_log_rotation'] ?? false) == true);
    $settings = is_array($GLOBALS['settings'] ?? null) ? $GLOBALS['settings'] : [];
    $tabs = is_array($GLOBALS['tabs'] ?? null) ? $GLOBALS['tabs'] : [];
    $spikeTemplates = static function (): array {
        // A long query on large systems, so the session keeps it as settings.php did.
        if (!is_array($_SESSION['sk_templates'] ?? null)) {
            $_SESSION['sk_templates'] = array_rekey(db_fetch_assoc('SELECT DISTINCT gt.id, gt.name
                FROM graph_templates AS gt
                INNER JOIN graph_templates_item AS gti ON gt.id = gti.graph_template_id
                INNER JOIN data_template_rrd AS dtr ON gti.task_item_id = dtr.id
                WHERE gti.local_graph_id = 0 AND data_source_type_id IN (3, 2)
                ORDER BY name'), 'id', 'name');
        }

        return $_SESSION['sk_templates'];
    };

    if ($command['operation'] === 'test_mail') {
        ob_start();
        email_test();

        $lines = \Kadupul\Platform\Infrastructure\Legacy\SettingsRuntime::textLines((string) ob_get_clean());

        // The caller is a POST, which may not start a second (read) worker, so the Mail tab comes back here.
        return ['lines' => $lines, 'page' => $runtime->page($settings, $tabs, 'mail', $spikeTemplates)->toArray()];
    }
    if ($command['operation'] === 'page') {
        $tab = \Kadupul\Platform\Infrastructure\Legacy\SettingsRuntime::chooseTab($tabs, $command['tab'], $_SESSION['sess_settings_tab'] ?? null);
        $_SESSION['sess_settings_tab'] = $tab;

        return ['page' => $runtime->page($settings, $tabs, $tab, $spikeTemplates)->toArray()];
    }
    if (!array_key_exists($command['tab'], $tabs)) {
        return ['result' => ['status' => 'not_found', 'messages' => [], 'invalid' => [], 'followup' => false]];
    }
    $posted = [];
    foreach ($command['fields'] as $name => $value) {
        if (!\Kadupul\Platform\Domain\Settings\SettingsField::isName($name)
            || !is_string($value) && (!is_array($value) || !array_is_list($value) || array_any($value, static fn(mixed $item): bool => !is_string($item)))) {
            throw new InvalidArgumentException('Invalid settings field.');
        }
        $posted[$name] = $value;
    }
    // global_settings_update hooks read the submitted tab as settings.php's request.
    $_POST = $_REQUEST = $posted + ['tab' => $command['tab'], 'action' => 'save'];
    $paths = new class implements \Kadupul\Platform\Domain\Settings\SettingsPaths {
        public function isDirectory(string $path): bool
        {
            return is_dir($path);
        }

        public function exists(string $path): bool
        {
            return file_exists($path);
        }
    };

    $result = $runtime->save($settings, $command['tab'], $posted, $paths, $spikeTemplates);
    // The caller is a POST, which may not start a second (read) worker, so the
    // tab as now stored comes back with the result. settings.php redirected to it.
    $_SESSION['sess_settings_tab'] = $command['tab'];

    return ['result' => $result, 'page' => $runtime->page($settings, $tabs, $command['tab'], $spikeTemplates)->toArray()];
}
