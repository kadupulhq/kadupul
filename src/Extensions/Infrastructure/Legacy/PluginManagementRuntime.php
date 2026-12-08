<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Infrastructure\Legacy;

/**
 * Runs the plugins.php list and its plugin changes inside the authenticated
 * browser worker, where lib/plugins.php and the plugins' own setup.php code
 * load as they did on the legacy page. Plugins remain trusted in-process code:
 * nothing here isolates them.
 */
final class PluginManagementRuntime
{
    /** The list filters plugins.php stored under sess_plugins_*, with its defaults. */
    private const array FILTERS = [
        'rows' => ['filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => '-1'],
        'page' => ['filter' => FILTER_VALIDATE_INT, 'default' => '1'],
        'filter' => ['filter' => FILTER_DEFAULT, 'pageset' => true, 'default' => ''],
        'sort_column' => ['filter' => FILTER_CALLBACK, 'default' => 'name', 'options' => ['options' => 'sanitize_search_string']],
        'sort_direction' => ['filter' => FILTER_CALLBACK, 'default' => 'ASC', 'options' => ['options' => 'sanitize_search_string']],
        'state' => ['filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => '-99'],
    ];
    private const string UNEXPECTED = 'Unexpected legacy plugin state.';

    /**
     * Applies and remembers the list filters, then returns every plugin row
     * plugins_load_temp_table() built, with the facts plugin_actions() and
     * format_plugin_row() looked up per row.
     *
     * @param array<string, string> $filters validated by PluginListFilters
     * @return array<string, mixed>
     */
    public function catalog(array $filters, bool $clear): array
    {
        $this->load();
        if ($clear) {
            \set_request_var('clear', '1');
        }
        foreach ($filters as $name => $value) {
            \set_request_var($name, $value);
        }
        // plugins.php removed hooks, table records and realms of plugins that
        // are no longer recorded every time the list was shown.
        \plugin_clean_old_plugin_info();
        \validate_store_request_vars(self::FILTERS, 'sess_plugins');

        $integrated = self::integrated();
        $collector = self::collector();
        $rows = [];
        $nextId = 0;
        foreach (self::rows(\db_fetch_assoc('SELECT id, directory, name, status, author, webpage, version FROM plugin_config ORDER BY id')) as $row) {
            $directory = self::text($row['directory'] ?? null);
            $id = self::number($row['id'] ?? null);
            $rows[$directory] = [
                'id' => $id, 'directory' => $directory, 'name' => self::text($row['name'] ?? null),
                'status' => self::number($row['status'] ?? null), 'remote_status' => 0, 'capabilities' => null,
                'author' => self::text($row['author'] ?? null), 'webpage' => self::text($row['webpage'] ?? null),
                'version' => self::text($row['version'] ?? null), 'requires' => '', 'infoname' => '',
            ];
            $nextId = max($nextId, $id);
        }
        if ($collector) {
            foreach (self::rows(\db_fetch_assoc('SELECT directory, status FROM plugin_config', false, $GLOBALS['local_db_cnn_id'] ?? false)) as $local) {
                $directory = self::text($local['directory'] ?? null);
                if (isset($rows[$directory])) {
                    $rows[$directory]['capabilities'] = self::text(\api_plugin_remote_capabilities($directory));
                    $rows[$directory]['remote_status'] = self::number($local['status'] ?? null);
                }
            }
        }

        $path = self::basePath() . '/plugins/';
        $found = [];
        $handle = is_dir($path) ? opendir($path) : false;
        if ($handle !== false) {
            while (($file = readdir($handle)) !== false) {
                if (!is_dir($path . $file) || !file_exists($path . $file . '/setup.php') || in_array($file, $integrated, true)) {
                    continue;
                }
                $infoFile = $path . $file . '/INFO';
                // Only a directory without INFO reads as the defaults. An INFO
                // file that does not parse leaves every field empty, so the row
                // reads as missing below, as plugins.php showed it.
                if (file_exists($infoFile)) {
                    $info = \plugin_load_info_file($infoFile);
                    $info = is_array($info) ? $info : [];
                } else {
                    $info = \plugin_load_info_defaults($infoFile, false);
                    $info = is_array($info) ? $info : throw new \RuntimeException(self::UNEXPECTED);
                }
                // plugins.php inserted an unrecorded directory with its INFO
                // fields; an INFO without them put NULLs into NOT NULL columns,
                // which failed under the strict session mode, so it was not listed.
                if (!isset($rows[$file]) && !isset($info['status'])) {
                    continue;
                }
                $found[$file] = true;
                $name = self::text($info['name'] ?? null);
                $infoname = $name === strtolower($name) ? ucfirst($name) : $name;
                if (!isset($rows[$file])) {
                    $rows[$file] = [
                        'id' => ++$nextId, 'directory' => $file, 'name' => self::text($info['longname'] ?? null),
                        'status' => self::number($info['status'] ?? null), 'remote_status' => 0, 'capabilities' => null,
                        'author' => self::text($info['author'] ?? null), 'webpage' => self::text($info['homepage'] ?? null),
                        'version' => self::text($info['version'] ?? null), 'requires' => self::text($info['requires'] ?? null), 'infoname' => $infoname,
                    ];
                } else {
                    $rows[$file]['infoname'] = $infoname;
                    $rows[$file]['requires'] = self::text($info['requires'] ?? null);
                }
            }
            closedir($handle);
        }

        $list = [];
        foreach ($rows as $row) {
            $directory = $row['directory'];
            if (!isset($found[$directory])) {
                $row['status'] = -5;
            }
            // format_plugin_row(): a recorded plugin without INFO reads as missing.
            if ($row['infoname'] === '') {
                $row['infoname'] = ucfirst($directory);
                $row['status'] = -5;
            }
            $row['install_blocker'] = null;
            if ($row['status'] === 0) {
                $blocker = '';
                \api_plugin_can_install($directory, $blocker);
                $blocker = self::text($blocker);
                $row['install_blocker'] = trim($blocker) === '' ? null : $blocker;
            }
            $compatibility = $row['status'] === -1 || $row['remote_status'] === -1 ? \plugin_is_compatible($directory) : null;
            $row['compatibility'] = is_array($compatibility) ? self::text($compatibility['requires'] ?? null) : null;
            $row['has_setup'] = file_exists($path . $directory . '/setup.php');
            $row['has_info'] = file_exists($path . $directory . '/INFO');
            $list[] = $row;
        }

        $stored = [];
        foreach (array_keys(self::FILTERS) as $name) {
            $stored[$name] = self::text(\get_request_var($name));
        }

        $defaultRows = \read_config_option('num_rows_table');

        return [
            'rows' => $list,
            'collector' => $collector,
            'integrated' => $integrated,
            // An unset page size reads as the 30 rows Kadupul installs with.
            'default_rows' => is_numeric($defaultRows) && (int) $defaultRows > 0 ? (int) $defaultRows : 30,
            'filters' => $stored,
        ];
    }

    /**
     * Runs one plugins.php mode with the checks and lib/plugins.php call that
     * mode made, and reports what it changed instead of redirecting.
     *
     * @return array{outcome: string, plugin_status: int|null, show_installed: bool, messages: list<array{level: int, text: string}>}
     */
    public function apply(string $action, string $directory): array
    {
        $this->load();
        $integrated = self::integrated();
        // retrieve_plugin_list() compared directory names exactly, as in_array() does.
        $recorded = in_array($directory, array_map(static fn(array $row): string => self::text($row['directory'] ?? null), self::rows(\db_fetch_assoc_prepared('SELECT directory FROM plugin_config WHERE directory = ?', [$directory]))), true);
        $session = &self::session();
        $before = $session['sess_messages'] ?? [];
        unset($session['sess_messages']);
        $showInstalled = false;
        $outcome = 'done';

        if ($action === 'install') {
            // Install did not require a recorded plugin; it installs a directory
            // found under plugins/. api_plugin_install() returns false without a
            // message on the CLI, so its dependency check runs here first.
            if (!in_array($directory, $integrated, true)) {
                $blocker = '';
                if (\api_plugin_can_install($directory, $blocker) !== true) {
                    // plugins.php raised this reason as an error; the result page
                    // translates it as 'Unable to Install Plugin: %reason%'.
                    \raise_message('dependency_check', ucfirst(trim(self::text($blocker))), 3);
                    $outcome = 'refused';
                } elseif (\api_plugin_install($directory) === false) {
                    // api_plugin_install() defines IN_CACTI_INSTALL and
                    // IN_PLUGIN_INSTALL itself; plugins.php defined the latter
                    // only afterwards. It returns false when the plugin's
                    // version or install function is missing or its install fails.
                    $outcome = 'failed';
                }
            }
            if (!defined('IN_PLUGIN_INSTALL')) {
                define('IN_PLUGIN_INSTALL', 1);
            }
            $showInstalled = self::number($session['sess_plugins_state'] ?? '-99') >= 0;
        } elseif (!$recorded) {
            // Every other mode ignored a directory plugin_config did not hold.
            $outcome = 'unknown';
        } elseif ($action === 'uninstall') {
            if (!defined('IN_PLUGIN_INSTALL')) {
                define('IN_PLUGIN_INSTALL', 1);
            }
            \api_plugin_uninstall($directory);
        } elseif ($action === 'disable') {
            \api_plugin_disable($directory);
        } elseif ($action === 'enable') {
            if (!in_array($directory, $integrated, true)) {
                \api_plugin_enable($directory);
            }
        } elseif (in_array($directory, $integrated, true)) {
            $outcome = 'integrated';
        } elseif ($action === 'moveup') {
            \api_plugin_moveup($directory);
        } elseif ($action === 'movedown') {
            \api_plugin_movedown($directory);
        } elseif ($action === 'remote_enable' || $action === 'remote_disable') {
            if (self::collector()) {
                // Writes only this collector's own plugin_config, with no
                // propagation, as plugins.php did.
                \db_execute_prepared('UPDATE plugin_config SET status = ? WHERE directory = ?', [$action === 'remote_enable' ? 1 : 4, $directory], false, $GLOBALS['local_db_cnn_id'] ?? false);
            } else {
                // plugins.php ignored the request on the main poller.
                $outcome = 'not_collector';
            }
        } else {
            throw new \InvalidArgumentException('Unknown plugin action.');
        }

        $status = \db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory = ?', [$directory]);
        $raised = $session['sess_messages'] ?? [];
        $messages = [];
        foreach (is_array($raised) ? $raised : [] as $message) {
            if (is_array($message)) {
                // Messages are HTML for the legacy message area; this page shows text.
                $html = str_replace(['<br>', '<br/>', '<br />'], ' ', self::text($message['message'] ?? null));
                $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($text !== '') {
                    $messages[] = ['level' => self::number($message['level'] ?? 0), 'text' => $text];
                }
            }
        }
        // An error raised during an action that otherwise returned is a failure.
        if ($outcome === 'done' && in_array(3, array_column($messages, 'level'), true)) {
            $outcome = 'failed';
        }
        // Messages raised before this action stay for the next legacy page.
        $session['sess_messages'] = $before;
        if ($before === []) {
            unset($session['sess_messages']);
        }

        return [
            'outcome' => $outcome,
            // The handoff envelope owns 'status'.
            'plugin_status' => is_int($status) || (is_string($status) && is_numeric($status)) ? (int) $status : null,
            'show_installed' => $showInstalled,
            'messages' => $messages,
        ];
    }

    private function load(): void
    {
        if (\is_realm_allowed(101) !== true) {
            throw new \RuntimeException('Plugin management was revoked.');
        }
        require_once self::basePath() . '/lib/plugins.php';
    }

    /** @return array<mixed> */
    private static function &session(): array
    {
        if (!isset($_SESSION)) {
            throw new \RuntimeException(self::UNEXPECTED);
        }

        return $_SESSION;
    }

    private static function basePath(): string
    {
        $config = $GLOBALS['config'] ?? null;

        return is_array($config) ? self::text($config['base_path'] ?? null) : throw new \RuntimeException(self::UNEXPECTED);
    }

    private static function collector(): bool
    {
        $config = $GLOBALS['config'] ?? null;

        return is_array($config) && self::number($config['poller_id'] ?? 1) > 1;
    }

    /** @return list<string> */
    private static function integrated(): array
    {
        $integrated = $GLOBALS['plugins_integrated'] ?? null;

        return is_array($integrated) ? array_values(array_map(self::text(...), $integrated)) : throw new \RuntimeException(self::UNEXPECTED);
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $rows): array
    {
        if ($rows === false || $rows === null) {
            return [];
        }
        if (!is_array($rows)) {
            throw new \RuntimeException(self::UNEXPECTED);
        }

        return array_values(array_filter($rows, is_array(...)));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) || $value === null ? (string) $value : throw new \RuntimeException(self::UNEXPECTED);
    }

    private static function number(mixed $value): int
    {
        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : throw new \RuntimeException(self::UNEXPECTED);
    }
}
