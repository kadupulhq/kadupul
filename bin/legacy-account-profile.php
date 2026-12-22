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

require_once __DIR__ . '/worker-identity.php';

$command = \Kadupul\LegacyWorker\read_identity_command(ACCOUNT_PROFILE_MARKER, ['find', 'save', 'reset_all', 'reset_setting', 'update_setting', 'logout_everywhere']);
$useMain = \Kadupul\LegacyWorker\uses_main_database($command);

\Kadupul\LegacyWorker\forward_browser_request($command);

$no_http_headers = true;
ob_start();
require __DIR__ . '/../include/global.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/auth_profile.php';

if ($useMain && !require __DIR__ . '/worker-main-database.php') {
    \Kadupul\LegacyWorker\fail_identity_command(ACCOUNT_PROFILE_MARKER);
}

/**
 * The setting definitions that this account may change, with its own choices of view and tree.
 *
 * @param mixed $settings the settings_user definitions
 * @param bool $limitTrees whether the installation has accounts, so that a tree must be allowed to this one
 * @return array<mixed>
 */
function kadupul_account_profile_settings(mixed $settings, bool $limitTrees): array
{
    $settings = is_array($settings) ? $settings : [];
    if (read_config_option('client_timezone_support') == '0') {
        unset($settings['client_timezone_support']);
    }

    $views = [];
    if (is_view_allowed('show_tree')) {
        $views['1'] = __('Tree View');
    }
    if (is_view_allowed('show_list')) {
        $views['2'] = __('List View');
    }
    if (is_view_allowed('show_preview')) {
        $views['3'] = __('Preview View');
    }
    if ($views !== []) {
        $settings['general']['default_view_mode']['array'] = $views;
    } else {
        unset($settings['general']['default_view_mode']);
    }

    if ($limitTrees && isset($settings['tree']['default_tree_id'])) {
        $settings['tree']['default_tree_id']['sql'] = get_allowed_trees(false, true);
    }

    return $settings;
}

/**
 * One setting as the profile page shows it, with its default and whether the account
 * has its own value. A method without a control of its own is a text box.
 *
 * @param array<mixed> $field
 * @param array<string, string> $stored
 * @return array<string, mixed>
 */
function kadupul_account_profile_field(string $name, string $method, array $field, array $stored): array
{
    $default = \Kadupul\LegacyWorker\setting_default($field);
    $control = \Kadupul\LegacyWorker\setting_control($method, $field, $stored) ?? ['kind' => 'text', 'choices' => [], 'items' => []];

    return [
        'name' => $name,
        'label' => \Kadupul\LegacyWorker\setting_label($name, $field),
        'description' => is_scalar($field['description'] ?? null) ? strip_tags((string) $field['description']) : '',
        'kind' => $control['kind'],
        'value' => $stored[$name] ?? $default,
        'default' => $default,
        'user_set' => isset($stored[$name]),
        'max_length' => \Kadupul\LegacyWorker\setting_max_length($field),
        'choices' => $control['choices'],
        'items' => array_map(static fn(array $item): array => $item + ['user_set' => isset($stored[$item['name']])], $control['items']),
    ];
}

$actorId = $command['actor'];
$payload = $command['payload'];
$workerSession = \Kadupul\LegacyWorker\resume_browser_session(
    $command,
    $actorId,
    allowed: $useMain && $command['action'] !== 'logout_everywhere',
    name: $cacti_session_name ?? 'Cacti',
    database: !empty($cacti_db_session),
    online: ($config['connection'] ?? 'online') === 'online',
);
$_SESSION['sess_user_id'] = $actorId;
$pendingMessages = is_array($_SESSION['sess_messages'] ?? null) ? $_SESSION['sess_messages'] : [];

$status = 'failed';
$result = [];

try {
    if ($workerSession['id'] !== '' && !$workerSession['open']) {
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
    $requestedTab = $payload['tab'] ?? 'general';
    $currentTab = is_string($requestedTab) && isset($tabs[$requestedTab]) ? $requestedTab : 'general';
    // A page may show another tab instead, but a write for a tab that is gone must not change the core settings.
    if ($command['action'] !== 'find' && $requestedTab !== $currentTab) {
        throw new AccountProfileRejected('Invalid profile tab.');
    }
    // No plugin runs in a write of the core settings. One that handles a write may need a transaction of its own.
    $coreWrite = $currentTab === 'general' && ($command['action'] !== 'save' || is_view_allowed('graph_settings'));
    $write = static fn(Closure $steps) => $coreWrite ? \Kadupul\LegacyWorker\store_account_settings($actorId, $steps) : $steps();

    if ($command['action'] === 'find') {
        $canEditGraphSettings = (bool) is_view_allowed('graph_settings');
        $authMethod = (int) read_config_option('auth_method');
        $settings_user = kadupul_account_profile_settings($settings_user ?? null, $authMethod !== 0);
        $canLogoutEverywhere = read_config_option('auth_cache_enabled') === 'on' && $authMethod !== 2;

        $storedSettings = \Kadupul\LegacyWorker\stored_user_settings($actorId);
        $sections = $currentTab === 'general' && $canEditGraphSettings && $authMethod !== 0
            ? \Kadupul\LegacyWorker\setting_sections($settings_user, static fn(string $name, string $method, array $field): array => kadupul_account_profile_field($name, $method, $field, $storedSettings))
            : [];

        $pluginHtml = null;
        $pluginCsrfToken = null;
        if ($currentTab !== 'general') {
            if (!$workerSession['open']) {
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
        $settings_user = \Kadupul\LegacyWorker\offered_settings(kadupul_account_profile_settings($settings_user ?? null, read_config_option('auth_method') != 0));
        $fullName = is_string($payload['full_name'] ?? null) ? $payload['full_name'] : '';
        $emailAddress = is_string($payload['email_address'] ?? null) ? $payload['email_address'] : '';

        $_POST = array_replace([
            'tab' => $currentTab,
            'full_name' => $fullName,
            'email_address' => $emailAddress,
        ], \Kadupul\LegacyWorker\posted_settings($settings_user, $payload['settings'] ?? null));
        $_REQUEST = $_POST;
        $_SESSION['sess_error_fields'] = [];
        $write(static function (): void {
            api_auth_profile_form_save();
            if (!empty($_SESSION['sess_error_fields']) && is_array($_SESSION['sess_error_fields'])) {
                $firstField = array_key_first($_SESSION['sess_error_fields']);
                throw new AccountProfileRejected(
                    'One or more User Settings contain invalid values.',
                    is_string($firstField) ? $firstField : null,
                );
            }
        });
        $status = 'ok';
    } elseif ($command['action'] === 'reset_all') {
        $_POST = ['tab' => $currentTab];
        $_REQUEST = $_POST;
        $write(api_auth_clear_user_settings(...));
        $status = 'ok';
    } elseif ($command['action'] === 'reset_setting') {
        $name = is_string($payload['name'] ?? null) ? $payload['name'] : '';
        $_POST = ['tab' => $currentTab, 'name' => $name];
        $_REQUEST = $_POST;
        ob_start();
        $write(static fn() => api_auth_clear_user_setting($name));
        ob_end_clean();
        $status = 'ok';
    } elseif ($command['action'] === 'update_setting') {
        $name = is_string($payload['name'] ?? null) ? $payload['name'] : '';
        $val = is_scalar($payload['value'] ?? null) ? (string) $payload['value'] : '';
        $_POST = ['tab' => $currentTab, 'name' => $name, 'value' => $val];
        $_REQUEST = $_POST;
        $write(static fn() => api_auth_profile_update_tab($currentTab, $name, $val));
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

$ended = \Kadupul\LegacyWorker\end_browser_session($workerSession, $status === 'ok', static function () use ($command, $pendingMessages): void {
    if ($command['action'] === 'find') {
        return;
    }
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
});
if (!$ended) {
    $status = 'failed';
    $result = [];
}

\Kadupul\LegacyWorker\finish_identity_command(ACCOUNT_PROFILE_MARKER, $status, $result);
