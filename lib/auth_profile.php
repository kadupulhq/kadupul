<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

function api_auth_logout_everywhere(): void
{
    if (!auth_logout_everywhere($_SESSION['sess_user_id'] ?? 0, $_SESSION['sess_user_credential'] ?? null)) {
        cacti_log('ERROR: Logout Everywhere could not be committed for user ' . (int) ($_SESSION['sess_user_id'] ?? 0), false, 'AUTH');
        http_response_code(503);

        return;
    }
    cacti_log('NOTE: All sessions revoked for user ' . (int) $_SESSION['sess_user_id'], false, 'AUTH');
    cacti_cookie_session_logout();
    unset($_COOKIE['cacti_remembers']);
    cacti_session_destroy();
}

function api_auth_clear_user_settings(): void
{
    $user = $_SESSION['sess_user_id'] ?? 0;

    if (!empty($user)) {
        if (isset_request_var('tab') && get_nfilter_request_var('tab') == 'general') {
            db_execute_prepared(
                "DELETE FROM settings_user
                WHERE user_id = ? AND name != 'auth_credential_generation'",
                [$user],
            );

            kill_session_var('sess_user_config_array');
        } elseif (isset_request_var('tab')) {
            api_plugin_hook('auth_profile_reset');
        }

        raise_message('37');
    }
}

function api_auth_clear_user_setting(mixed $name): void
{
    global $settings_user;

    if ($name === 'auth_credential_generation' || !is_string($name) || $name === '') {
        return;
    }

    $user = $_SESSION['sess_user_id'] ?? 0;

    if (read_config_option('client_timezone_support') == '0') {
        unset($settings_user['client_timezone_support']);
    }

    if (!empty($user)) {
        if (isset_request_var('tab') && get_nfilter_request_var('tab') == 'general') {
            db_execute_prepared(
                'DELETE FROM settings_user
                WHERE user_id = ?
                AND name = ?',
                [$user, $name],
            );

            foreach ($settings_user as $settings) {
                if (isset($settings[$name])) {
                    if (isset($settings[$name]['default'])) {
                        db_execute_prepared(
                            'INSERT INTO settings_user
                            (name, value, user_id)
                            VALUES (?, ?, ?)',
                            [$name, $settings[$name]['default'], $user],
                        );

                        print $settings[$name]['default'];

                        kill_session_var('sess_user_config_array');

                        break;
                    }
                }
            }
        } else {
            api_plugin_hook_function('auth_profile_reset_value', $name);
        }
    }
}

function api_auth_update_user_setting(mixed $name, mixed $value): void
{
    global $settings_user;

    if ($name === 'auth_credential_generation' || !is_string($name) || (!is_string($value) && !is_int($value) && !is_float($value))) {
        return;
    }
    $value = (string) $value;

    $user = $_SESSION['sess_user_id'] ?? 0;

    if (!settings_value_passes_filter($name, $value, true)) {
        return;
    }

    if (!empty($user)) {
        if ($name === 'full_name' || $name === 'email_address') {
            db_execute_prepared(
                "UPDATE user_auth
                SET $name = ?
                WHERE id = ?",
                [$value, $user],
            );
        } elseif (is_view_allowed('graph_settings')) {
            foreach ($settings_user as $settings) {
                if (isset($settings[$name])) {
                    if (!user_setting_value_allowed($settings[$name], $value)) {
                        break;
                    }

                    db_execute_prepared(
                        'REPLACE INTO settings_user
                        (name, value, user_id)
                        VALUES (?, ?, ?)',
                        [$name, $value, $user],
                    );

                    kill_session_var('sess_user_config_array');
                    kill_session_var('selected_theme');
                    kill_session_var('sess_user_language');

                    break;
                }
            }
        }
    }
}

function api_auth_profile_update_tab(string $current_tab, mixed $name, mixed $value): void
{
    if ($current_tab === 'general') {
        api_auth_update_user_setting($name, $value);
    } else {
        api_plugin_hook_function('auth_profile_update_data', $current_tab);
    }
}

function api_auth_profile_form_save(): void
{
    if (isset_request_var('full_name') && isset_request_var('email_address') && isset($_SESSION['sess_user_id'])) {
        db_execute_prepared(
            'UPDATE user_auth
            SET full_name = ?, email_address = ?
            WHERE id = ?',
            [
                get_nfilter_request_var('full_name'),
                get_nfilter_request_var('email_address'),
                $_SESSION['sess_user_id'],
            ],
        );
    }

    if (is_view_allowed('graph_settings') == true && isset_request_var('tab') && get_nfilter_request_var('tab') == 'general') {
        save_user_settings($_SESSION['sess_user_id']);
    } elseif (isset_request_var('tab')) {
        api_plugin_hook('auth_profile_save');
    }

    if (!is_error_message()) {
        raise_message(1);
    } else {
        raise_message(35);
    }

    kill_session_var('sess_user_language');
    kill_session_var('sess_user_config_array');
    kill_session_var('selected_theme');
}
