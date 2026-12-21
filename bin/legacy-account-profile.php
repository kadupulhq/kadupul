<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\IdentityAccess\Domain\AccountProfileRejected;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

const ACCOUNT_PROFILE_MARKER = 'KADUPUL_ACCOUNT_PROFILE_RESULT';

require_once __DIR__ . '/worker-io.php';

try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 131_072, 16);
} catch (Throwable) {
    echo ACCOUNT_PROFILE_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
    exit(1);
}

if (!is_array($command)
    || !is_int($command['actor'] ?? null)
    || $command['actor'] < 1
    || !is_string($command['action'] ?? null)
    || !in_array($command['action'], ['find', 'save', 'reset_all', 'reset_setting', 'update_setting', 'logout_everywhere'], true)
    || !is_array($command['payload'] ?? null)) {
    echo ACCOUNT_PROFILE_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
    exit(1);
}

$useMain = ($command['database'] ?? 'web') === 'main';
if ($useMain) {
    define('KADUPUL_WORKER_USE_REMOTE_MAIN_DB', true);
}

$forwardedServer = is_array($command['server'] ?? null) ? $command['server'] : [];
foreach (['HTTPS', 'REMOTE_ADDR', 'HTTP_USER_AGENT'] as $serverKey) {
    if (is_string($forwardedServer[$serverKey] ?? null) && !str_contains($forwardedServer[$serverKey], "\0")) {
        $_SERVER[$serverKey] = $forwardedServer[$serverKey];
    }
}
if (array_key_exists('https', $command['payload'])) {
    $_SERVER['HTTPS'] = !empty($command['payload']['https']) ? 'on' : 'off';
}

$no_http_headers = true;
ob_start();
require __DIR__ . '/../include/global.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/auth_profile.php';

if ($useMain && isset($rdatabase_hostname) && $rdatabase_hostname !== '' && ($config['poller_id'] ?? 1) > 1) {
    if (($config['connection'] ?? 'online') !== 'online') {
        \Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...));
        echo ACCOUNT_PROFILE_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
        exit(1);
    }
    $remote = is_object($remote_db_cnn_id ?? null)
        ? $remote_db_cnn_id
        : db_connect_real(
            $rdatabase_hostname,
            $rdatabase_username,
            $rdatabase_password,
            $rdatabase_default,
            $rdatabase_type,
            $rdatabase_port,
            $rdatabase_retries ?? 2,
            $rdatabase_ssl,
            $rdatabase_ssl_key,
            $rdatabase_ssl_cert,
            $rdatabase_ssl_ca,
        );
    if (!is_object($remote)) {
        \Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...));
        echo ACCOUNT_PROFILE_MARKER . '=' . json_encode(['status' => 'failed'], JSON_THROW_ON_ERROR) . "\n";
        exit(1);
    }
    $database_default = $rdatabase_default;
    $database_hostname = $rdatabase_hostname;
    $database_username = $rdatabase_username;
    $database_password = $rdatabase_password;
    $database_port = $rdatabase_port;
    $database_ssl = $rdatabase_ssl;
    $database_ssl_key = $rdatabase_ssl_key;
    $database_ssl_cert = $rdatabase_ssl_cert;
    $database_ssl_ca = $rdatabase_ssl_ca;
    $database_sessions["$database_hostname:$database_port:$database_default"] = $remote;
}

$actorId = $command['actor'];
$payload = $command['payload'];
$workerSessionOpen = false;
$workerDbSession = false;
$workerSessionId = is_string($command['session_id'] ?? null) ? $command['session_id'] : '';
if ($useMain
    && $command['action'] !== 'logout_everywhere'
    && $workerSessionId !== ''
    && preg_match('/\A[a-zA-Z0-9,-]{22,256}\z/D', $workerSessionId) === 1
    && session_status() === PHP_SESSION_NONE) {
    $sessionBackendReady = true;
    if (!empty($cacti_db_session)) {
        if (db_table_exists('sessions') && ($config['connection'] ?? 'online') === 'online') {
            defined('KADUPUL_BROWSER_COMPATIBILITY') || define('KADUPUL_BROWSER_COMPATIBILITY', true);
            require_once __DIR__ . '/../include/session.php';
            $workerDbSession = true;
            if (!isset($_SERVER['HTTP_USER_AGENT']) || !isset($_SERVER['REMOTE_ADDR'])) {
                $existingSessionMeta = db_fetch_row_prepared('SELECT user_agent, remote_addr FROM sessions WHERE id = ?', [$workerSessionId]);
                if (!isset($_SERVER['HTTP_USER_AGENT']) && is_string($existingSessionMeta['user_agent'] ?? null) && $existingSessionMeta['user_agent'] !== '') {
                    $_SERVER['HTTP_USER_AGENT'] = $existingSessionMeta['user_agent'];
                }
                if (!isset($_SERVER['REMOTE_ADDR']) && is_string($existingSessionMeta['remote_addr'] ?? null) && $existingSessionMeta['remote_addr'] !== '') {
                    $_SERVER['REMOTE_ADDR'] = $existingSessionMeta['remote_addr'];
                }
            }
        } else {
            $sessionBackendReady = false;
        }
    } elseif (is_string($command['session_path'] ?? null) && $command['session_path'] !== '') {
        session_save_path($command['session_path']);
    }
    if ($sessionBackendReady) {
        session_name($cacti_session_name ?? 'Cacti');
        session_id($workerSessionId);
        if (@session_start(['use_strict_mode' => false, 'use_cookies' => false])) {
            if ((int) ($_SESSION['sess_user_id'] ?? 0) === $actorId) {
                $workerSessionOpen = true;
            } else {
                session_abort();
            }
        }
    }
}
$_SESSION['sess_user_id'] = $actorId;
$pendingMessages = is_array($_SESSION['sess_messages'] ?? null) ? $_SESSION['sess_messages'] : [];

$status = 'failed';
$result = [];

try {
    if ($workerSessionId !== '' && !$workerSessionOpen) {
        throw new RuntimeException('Account session could not be resumed.');
    }
    $guestId = (int) get_guest_account();
    $userRow = db_fetch_row_prepared(
        'SELECT id, username, full_name, email_address, realm, enabled, locked FROM user_auth WHERE id = ?',
        [$actorId],
    );
    if (!cacti_sizeof($userRow)
        || ($guestId > 0 && $actorId === $guestId)
        || ($userRow['enabled'] ?? '') !== 'on'
        || ($userRow['locked'] ?? '') === 'on'
        || !is_realm_allowed(20, $actorId)) {
        throw new RuntimeException('Access denied.');
    }

    $requestedTab = is_string($payload['tab'] ?? null) && preg_match('/\A[a-zA-Z_]{1,40}\z/', $payload['tab']) === 1
        ? $payload['tab']
        : 'general';

    $rawTabs = [
        'general' => [
            'display' => __('General'),
            'url' => ($config['url_path'] ?? '/') . 'app.php/account/profile?tab=general',
        ],
    ];
    $rawTabs = api_plugin_hook_function('auth_profile_tabs', $rawTabs);
    $tabs = [];
    if (is_array($rawTabs)) {
        foreach ($rawTabs as $tabKey => $tabMeta) {
            if (is_string($tabKey) && preg_match('/\A[a-zA-Z_]{1,40}\z/', $tabKey) === 1) {
                $display = is_array($tabMeta) && is_scalar($tabMeta['display'] ?? null)
                    ? (string) $tabMeta['display']
                    : (is_scalar($tabMeta) ? (string) $tabMeta : $tabKey);
                $tabs[$tabKey] = $display;
            }
        }
    }
    if ($tabs === []) {
        $tabs = ['general' => __('General')];
    }
    $currentTab = isset($tabs[$requestedTab]) ? $requestedTab : 'general';

    if ($command['action'] === 'find') {
        $settings_user = is_array($settings_user ?? null) ? $settings_user : [];
        $canEditGraphSettings = (bool) is_view_allowed('graph_settings');
        $authMethod = (int) read_config_option('auth_method');
        $canLogoutEverywhere = read_config_option('auth_cache_enabled') === 'on' && $authMethod !== 2;

        if (read_config_option('client_timezone_support') == '0') {
            unset($settings_user['client_timezone_support']);
        }

        $graphViews = [];
        if (is_view_allowed('show_tree')) {
            $graphViews['1'] = __('Tree View');
        }
        if (is_view_allowed('show_list')) {
            $graphViews['2'] = __('List View');
        }
        if (is_view_allowed('show_preview')) {
            $graphViews['3'] = __('Preview View');
        }
        if ($graphViews !== []) {
            $settings_user['general']['default_view_mode']['array'] = $graphViews;
        } else {
            unset($settings_user['general']['default_view_mode']);
        }

        if ($authMethod !== 0 && isset($settings_user['tree']['default_tree_id'])) {
            $settings_user['tree']['default_tree_id']['sql'] = get_allowed_trees(false, true);
        }

        $storedSettings = [];
        foreach (db_fetch_assoc_prepared('SELECT name, value FROM settings_user WHERE user_id = ?', [$actorId]) as $sRow) {
            if (is_string($sRow['name'] ?? null) && $sRow['name'] !== 'auth_credential_generation') {
                $storedSettings[$sRow['name']] = (string) ($sRow['value'] ?? '');
            }
        }

        $fontMethod = (int) read_config_option('font_method');
        $sections = [];
        if ($currentTab === 'general' && $canEditGraphSettings && $authMethod !== 0 && is_array($settings_user ?? null)) {
            foreach ($settings_user as $sectionKey => $tabFields) {
                if (!is_string($sectionKey) || !is_array($tabFields)) {
                    continue;
                }
                if ($sectionKey === 'fonts' && $fontMethod === 1) {
                    continue;
                }
                $sectionFields = [];
                foreach ($tabFields as $fieldName => $def) {
                    if (!is_string($fieldName) || $fieldName === 'auth_credential_generation' || !is_array($def)) {
                        continue;
                    }
                    $method = is_string($def['method'] ?? null) ? $def['method'] : 'textbox';
                    if ($method === 'spacer' || $method === 'hidden') {
                        continue;
                    }
                    $defaultVal = is_scalar($def['default'] ?? null) ? (string) $def['default'] : '';
                    $userSet = array_key_exists($fieldName, $storedSettings);
                    $currentVal = $userSet ? $storedSettings[$fieldName] : $defaultVal;
                    $choices = [];
                    $items = [];
                    $kind = 'text';

                    if ($method === 'checkbox') {
                        $kind = 'checkbox';
                    } elseif ($method === 'checkbox_group' && is_array($def['items'] ?? null)) {
                        $kind = 'checkbox_group';
                        foreach ($def['items'] as $subName => $subDef) {
                            if (!is_string($subName) || !is_array($subDef)) {
                                continue;
                            }
                            $subDefault = is_scalar($subDef['default'] ?? null) ? (string) $subDef['default'] : '';
                            $subSet = array_key_exists($subName, $storedSettings);
                            $subVal = $subSet ? $storedSettings[$subName] : $subDefault;
                            $items[] = [
                                'name' => $subName,
                                'label' => is_scalar($subDef['friendly_name'] ?? null) ? (string) $subDef['friendly_name'] : $subName,
                                'checked' => $subVal === 'on',
                                'user_set' => $subSet,
                            ];
                        }
                    } elseif ($method === 'drop_array' && is_array($def['array'] ?? null)) {
                        $kind = 'select';
                        if (isset($def['none_value']) && is_scalar($def['none_value'])) {
                            $choices['0'] = (string) $def['none_value'];
                        }
                        foreach ($def['array'] as $ck => $cv) {
                            if (is_scalar($cv)) {
                                $choices[(string) $ck] = (string) $cv;
                            }
                        }
                    } elseif ($method === 'drop_sql' && is_string($def['sql'] ?? null) && $def['sql'] !== '') {
                        $kind = 'select';
                        if (isset($def['none_value']) && is_scalar($def['none_value'])) {
                            $choices['0'] = (string) $def['none_value'];
                        }
                        foreach (db_fetch_assoc($def['sql']) as $optRow) {
                            if (isset($optRow['id'], $optRow['name']) && is_scalar($optRow['id']) && is_scalar($optRow['name'])) {
                                $choices[(string) $optRow['id']] = (string) $optRow['name'];
                            }
                        }
                    } elseif ($method === 'drop_language') {
                        $kind = 'select';
                        foreach (get_installed_locales() as $lk => $lv) {
                            if (is_scalar($lv)) {
                                $choices[(string) $lk] = (string) $lv;
                            }
                        }
                    } elseif ($method === 'drop_color') {
                        $kind = 'select';
                        $choices['0'] = __('None');
                        foreach (db_fetch_assoc('SELECT id, name, hex FROM colors ORDER BY hex') as $cRow) {
                            $cLabel = trim((string) ($cRow['name'] ?? '')) !== ''
                                ? (string) $cRow['name'] . ' (#' . (string) $cRow['hex'] . ')'
                                : '#' . (string) ($cRow['hex'] ?? '');
                            $choices[(string) $cRow['id']] = $cLabel;
                        }
                    }

                    $sectionFields[] = [
                        'name' => $fieldName,
                        'label' => is_scalar($def['friendly_name'] ?? null) ? (string) $def['friendly_name'] : $fieldName,
                        'description' => is_scalar($def['description'] ?? null) ? strip_tags((string) $def['description']) : '',
                        'kind' => $kind,
                        'value' => $currentVal,
                        'default' => $defaultVal,
                        'user_set' => $userSet,
                        'max_length' => is_numeric($def['max_length'] ?? null) && (int) $def['max_length'] > 0 ? (int) $def['max_length'] : 255,
                        'choices' => $choices,
                        'items' => $items,
                    ];
                }
                if ($sectionFields !== []) {
                    $sectionTitle = is_array($tabs_graphs ?? null) && is_scalar($tabs_graphs[$sectionKey] ?? null)
                        ? (string) $tabs_graphs[$sectionKey]
                        : ucfirst($sectionKey);
                    $sections[] = [
                        'key' => $sectionKey,
                        'title' => $sectionTitle,
                        'fields' => $sectionFields,
                    ];
                }
            }
        }

        $pluginHtml = null;
        $pluginCsrfToken = null;
        if ($currentTab !== 'general') {
            if (!$workerSessionOpen) {
                throw new RuntimeException('Plugin profile tab requires an active user session.');
            }
            require_once __DIR__ . '/../include/csrf.php';
            $pluginCsrfToken = kadupul_csrf_token();
            ob_start();
            api_plugin_hook_function('auth_profile_run_action', $currentTab);
            $pluginHtml = (string) ob_get_clean();
        }

        $status = 'ok';
        $result = [
            'user_id' => $actorId,
            'username' => (string) ($userRow['username'] ?? ''),
            'full_name' => (string) ($userRow['full_name'] ?? ''),
            'email_address' => (string) ($userRow['email_address'] ?? ''),
            'current_tab' => $currentTab,
            'tabs' => $tabs,
            'can_edit_graph_settings' => $canEditGraphSettings,
            'can_logout_everywhere' => $canLogoutEverywhere,
            'is_local_account' => (int) ($userRow['realm'] ?? 0) === 0,
            'sections' => $sections,
            'plugin_html' => $pluginHtml,
            'plugin_csrf_token' => $pluginCsrfToken,
        ];
    } elseif ($command['action'] === 'save') {
        $settings_user = is_array($settings_user ?? null) ? $settings_user : [];
        $fullName = is_string($payload['full_name'] ?? null) ? $payload['full_name'] : '';
        $emailAddress = is_string($payload['email_address'] ?? null) ? $payload['email_address'] : '';
        $submittedSettings = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];

        if (read_config_option('auth_method') != 0 && isset($settings_user['tree']['default_tree_id'])) {
            $settings_user['tree']['default_tree_id']['sql'] = get_allowed_trees(false, true);
        }
        $graphViews = [];
        if (is_view_allowed('show_tree')) {
            $graphViews['1'] = __('Tree View');
        }
        if (is_view_allowed('show_list')) {
            $graphViews['2'] = __('List View');
        }
        if (is_view_allowed('show_preview')) {
            $graphViews['3'] = __('Preview View');
        }
        if ($graphViews !== []) {
            $settings_user['general']['default_view_mode']['array'] = $graphViews;
        } else {
            unset($settings_user['general']['default_view_mode']);
        }

        if (read_config_option('client_timezone_support') == '0') {
            unset($settings_user['client_timezone_support']);
        }
        if ((int) read_config_option('font_method') === 1) {
            unset($settings_user['fonts']);
        }

        $checkboxNames = [];
        if (is_array($settings_user ?? null)) {
            foreach ($settings_user as $tabFields) {
                if (!is_array($tabFields)) {
                    continue;
                }
                foreach ($tabFields as $fName => $fDef) {
                    if (!is_string($fName) || !is_array($fDef)) {
                        continue;
                    }
                    $fMethod = $fDef['method'] ?? '';
                    if ($fMethod === 'checkbox') {
                        $checkboxNames[$fName] = true;
                    } elseif ($fMethod === 'checkbox_group' && is_array($fDef['items'] ?? null)) {
                        foreach (array_keys($fDef['items']) as $subKey) {
                            if (is_string($subKey)) {
                                $checkboxNames[$subKey] = true;
                            }
                        }
                    }
                }
            }
        }

        $_POST = [
            'tab' => $currentTab,
            'full_name' => $fullName,
            'email_address' => $emailAddress,
        ];
        foreach ($submittedSettings as $sk => $sv) {
            if (!is_string($sk) || $sk === 'auth_credential_generation' || !is_scalar($sv)) {
                continue;
            }
            $strVal = (string) $sv;
            if (isset($checkboxNames[$sk])) {
                if ($strVal === 'on') {
                    $_POST[$sk] = 'on';
                }
            } else {
                $_POST[$sk] = $strVal;
            }
        }
        $_REQUEST = $_POST;
        $_SESSION['sess_error_fields'] = [];
        api_auth_profile_form_save();

        if (!empty($_SESSION['sess_error_fields']) && is_array($_SESSION['sess_error_fields'])) {
            $firstField = array_key_first($_SESSION['sess_error_fields']);
            throw new AccountProfileRejected(
                'One or more User Settings contain invalid values.',
                is_string($firstField) ? $firstField : null,
            );
        }
        $status = 'ok';
    } elseif ($command['action'] === 'reset_all') {
        $_POST = ['tab' => $currentTab];
        $_REQUEST = $_POST;
        api_auth_clear_user_settings();
        $status = 'ok';
    } elseif ($command['action'] === 'reset_setting') {
        $name = is_string($payload['name'] ?? null) ? $payload['name'] : '';
        $_POST = ['tab' => $currentTab, 'name' => $name];
        $_REQUEST = $_POST;
        ob_start();
        api_auth_clear_user_setting($name);
        ob_end_clean();
        $status = 'ok';
    } elseif ($command['action'] === 'update_setting') {
        $name = is_string($payload['name'] ?? null) ? $payload['name'] : '';
        $val = is_scalar($payload['value'] ?? null) ? (string) $payload['value'] : '';
        $_POST = ['tab' => $currentTab, 'name' => $name, 'value' => $val];
        $_REQUEST = $_POST;
        api_auth_profile_update_tab($currentTab, $name, $val);
        $status = 'ok';
    } elseif ($command['action'] === 'logout_everywhere') {
        $credential = is_string($payload['credential'] ?? null) ? $payload['credential'] : null;
        $revoked = auth_logout_everywhere($actorId, $credential);
        if ($revoked) {
            cacti_log('NOTE: All sessions revoked for user ' . $actorId, false, 'AUTH');
        } else {
            cacti_log('ERROR: Logout Everywhere could not be committed for user ' . $actorId, false, 'AUTH');
        }
        $status = 'ok';
        $result = ['revoked' => $revoked];
    }
} catch (AccountProfileRejected $error) {
    $status = 'rejected';
    $result = ['message' => $error->getMessage(), 'field' => $error->field, 'parameters' => $error->parameters];
} catch (Throwable) {
    $status = 'failed';
}

if ($workerSessionOpen && session_status() === PHP_SESSION_ACTIVE) {
    if ($status === 'ok') {
        try {
            if ($command['action'] !== 'find') {
                unset($_SESSION['sess_user_language'], $_SESSION['sess_user_config_array'], $_SESSION['selected_theme']);
                // The Symfony page reports a save (1) or reset (37) itself. Left in the session, the same
                // message would open a dialog on the next legacy page.
                foreach ([1, 37] as $reported) {
                    if (!isset($pendingMessages[$reported])) {
                        unset($_SESSION['sess_messages'][$reported]);
                    }
                }
                if (($_SESSION['sess_messages'] ?? null) === []) {
                    unset($_SESSION['sess_messages']);
                }
            }
            if (!class_exists(\Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerSession::class)) {
                require_once __DIR__ . '/../src/Platform/Infrastructure/Legacy/BrowserWorkerSession.php';
            }
            \Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerSession::close();
            if ($workerDbSession && !cacti_db_session_write_confirmed($workerSessionId)) {
                throw new RuntimeException('Database session write was not confirmed.');
            }
        } catch (Throwable) {
            $status = 'failed';
            $result = [];
        }
    } else {
        @session_abort();
    }
}

if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    $status = 'failed';
    $result = [];
}
echo ACCOUNT_PROFILE_MARKER . '=' . json_encode(['status' => $status] + $result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
