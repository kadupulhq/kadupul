<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Reads and saves one Configuration > Settings tab. The worker presents
// settings.php (realm 15) to include/auth.php, so $settings and $tabs hold every
// config_settings plugin addition and labels use the session's language. Only
// data crosses back: never HTML, and never a stored password or secret.
$consoleHandoff = [
    'page' => 'settings.php',
    'path' => 'page_path',
    'suffix' => '/settings.php',
    'keys' => ['operation', 'tab', 'fields'],
    'valid' => static fn(array $command): bool => in_array($command['operation'] ?? null, ['page', 'save', 'test_mail'], true)
        && array_key_exists('tab', $command)
        // The autoloader is not loaded yet; this is SettingsPage::isTab().
        && ($command['tab'] === null && $command['operation'] !== 'save' || is_string($command['tab']) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $command['tab']) === 1)
        && is_array($command['fields'] ?? null) && ($command['operation'] === 'save' || $command['fields'] === []),
    'realm' => 15,
    'run' => static function (array $command): array {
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
                $languages = [];
                foreach (get_installed_locales() as $key => $label) {
                    $languages[(string) $key] = (string) $label;
                }

                return $languages;
            }

            public function collectors(): int
            {
                return (int) db_fetch_cell("SELECT COUNT(*) FROM poller WHERE disabled = ''");
            }

            public function save(\Kadupul\Platform\Domain\Settings\SettingsChange $change): void
            {
                db_begin_transaction();
                try {
                    foreach ($change->writes as $write) {
                        if (!$write['local']) {
                            db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', [$write['name'], $write['value']]);
                        }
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
                foreach ($change->writes as $write) {
                    if ($write['local']) {
                        db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', [$write['name'], $write['value']], true, $GLOBALS['local_db_cnn_id']);
                    }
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
                $sql = 'INSERT INTO settings (name, value) VALUES ' . implode(', ', array_fill(0, count($rows), '(?, ?)'))
                    . ' ON DUPLICATE KEY UPDATE value = VALUES(value)';
                $parameters = array_merge(...array_map(static fn(array $row): array => [$row['name'], $row['value']], $rows));
                $outcomes = [];
                foreach (is_array($collectors) ? $collectors : [] as $collector) {
                    $id = (int) $collector['id'];
                    if ((int) $collector['last_polled'] > $gone) {
                        $outcomes[$id] = 'skipped';
                        continue;
                    }
                    try {
                        $connection = poller_connect_to_remote($id);
                        $outcomes[$id] = $connection && db_execute_prepared($sql, $parameters, false, $connection) !== false ? 'replicated' : 'failed';
                    } catch (\Throwable) {
                        $outcomes[$id] = 'failed';
                    }
                }

                return $outcomes;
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

            return ['lines' => \Kadupul\Platform\Infrastructure\Legacy\SettingsRuntime::textLines((string) ob_get_clean())];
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

        return ['result' => $runtime->save($settings, $command['tab'], $posted, $paths, $spikeTemplates)];
    },
    'json' => JSON_INVALID_UTF8_SUBSTITUTE,
    'input_limit' => 1048576,
];
require __DIR__ . '/legacy-console-handoff.php';
