<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Stands in for include/auth.php behind a copied bin/legacy-settings.php. It
// resumes the handed-off session, declares a core tab and a plugin tab the way
// include/global_settings.php and a config_settings hook leave $settings and
// $tabs, and records every database call the worker makes.
$settingsWorkerFixture = json_decode((string) file_get_contents(dirname(__DIR__) . '/scenario.json'), true, 16, JSON_THROW_ON_ERROR);
require $settingsWorkerFixture['autoload'];
session_start();
$_SESSION = $settingsWorkerFixture['session'];
$config = ['poller_id' => $settingsWorkerFixture['collector']];
$local_db_cnn_id = 'local';
$settingsWorkerCalls = [];
$tabs = ['general' => 'General', 'mail' => 'Mail/Reporting/DNS', 'fixture' => 'Fixture <Plugin>'];
$settings = [
    'general' => [
        'general_header' => ['friendly_name' => 'General <b>Defaults</b>', 'method' => 'spacer'],
        'site_name' => ['friendly_name' => 'Site', 'method' => 'textbox', 'max_length' => 20, 'default' => 'Kadupul'],
        'poller_interval' => ['friendly_name' => 'Poller', 'method' => 'drop_array', 'array' => ['60' => 'Every Minute', '300' => 'Every 5 Minutes'], 'default' => '300'],
        'cron_interval' => ['friendly_name' => 'Cron', 'method' => 'drop_array', 'array' => ['60' => 'Every Minute', '300' => 'Every 5 Minutes'], 'default' => '300'],
    ],
    'mail' => [
        'settings_smtp_password' => ['friendly_name' => 'SMTP Password', 'method' => 'textbox_password'],
        'oauth2_client_secret' => ['friendly_name' => 'Client Secret', 'method' => 'textbox'],
    ],
];
// A config_settings plugin hook adds its tab and fields.
$settings['fixture'] = [
    'fixture_mode' => ['friendly_name' => 'Fixture mode', 'method' => 'drop_array', 'array' => ['slow' => 'Slow', 'fast' => 'Fast'], 'default' => 'slow'],
    'fixture_enabled' => ['friendly_name' => 'Fixture enabled', 'method' => 'checkbox', 'default' => ''],
];
register_shutdown_function(static function (): void {
    file_put_contents(dirname(__DIR__) . '/calls.json', json_encode($GLOBALS['settingsWorkerCalls'], JSON_THROW_ON_ERROR));
});
// Output before the result proves the worker discards bootstrap noise.
print 'bootstrap output';

function settings_worker_call(string $call, mixed ...$arguments): void
{
    $GLOBALS['settingsWorkerCalls'][] = [$call, ...$arguments];
}

function is_realm_allowed(int $realm): bool
{
    return in_array($realm, $GLOBALS['settingsWorkerFixture']['realms'], true);
}

function __(string $text, mixed ...$arguments): string
{
    return $arguments === [] ? $text : vsprintf($text, $arguments);
}

function db_fetch_row_prepared(string $sql, array $parameters, bool $log = true, mixed $connection = false): array
{
    $stored = $GLOBALS['settingsWorkerFixture'][$connection === 'local' ? 'local' : 'stored'];

    return array_key_exists($parameters[0], $stored) ? ['value' => $stored[$parameters[0]]] : [];
}

function db_fetch_assoc(string $sql): array
{
    return str_contains($sql, 'FROM poller') ? [['id' => 2, 'last_polled' => 10], ['id' => 3, 'last_polled' => 100000]] : [];
}

function db_fetch_cell(string $sql): string
{
    return '1';
}

function db_begin_transaction(): void
{
    settings_worker_call('begin');
}

function db_commit_transaction(): void
{
    settings_worker_call('commit');
}

function db_rollback_transaction(): void
{
    settings_worker_call('rollback');
}

function db_execute_prepared(string $sql, array $parameters = [], bool $log = true, mixed $connection = false): bool
{
    settings_worker_call('execute', preg_replace('/\s+/', ' ', $sql), $parameters, $connection === false ? 'main' : $connection);

    return true;
}

function db_execute(string $sql): bool
{
    settings_worker_call('execute', $sql, [], 'main');

    return true;
}

function read_config_option(string $name): string
{
    return $name === 'poller_interval' ? '300' : '';
}

function poller_connect_to_remote(int $collector): string
{
    return 'collector-' . $collector;
}

function snmpagent_global_settings_update(): void
{
    settings_worker_call('snmpagent');
}

function api_plugin_hook_function(string $hook, mixed $data = null): mixed
{
    // Plugins read the submitted tab the way they read settings.php's request.
    settings_worker_call('hook', $hook, $_POST['tab'] ?? null, $_REQUEST['fixture_mode'] ?? null);

    return $data;
}

function kill_session_var(string $name): void
{
    unset($_SESSION[$name]);
}

function get_installed_locales(): array
{
    return ['en-US' => 'English'];
}

function array_rekey(array $rows, string $key, string $value): array
{
    return array_column($rows, $value, $key);
}

function email_test(): void
{
    settings_worker_call('email_test');
    print '<b>Checking Configuration...</b><br>Method: SMTP<br><script>alert(1)</script>';
}
