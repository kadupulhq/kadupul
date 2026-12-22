<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/** The legacy functions a console body fragment calls, with fixed answers. */
function isset_request_var($name)
{
    return $name === 'header';
}
function get_nfilter_request_var($name)
{
    return 'false';
}
function api_plugin_hook_function($name, $value)
{
    return $value;
}
function api_plugin_hook($name) {}
function draw_navigation_text($type = 'url')
{
    return 'Console';
}
function html_escape($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}
function db_fetch_assoc_prepared($sql, $params = [])
{
    return $GLOBALS['console_links'][$params[0]] ?? [];
}
function is_realm_allowed($realm)
{
    return true;
}
function cacti_path_is_within($candidate, $base)
{
    return false;
}
function get_filter_request_var(...$arguments)
{
    return '';
}
function get_selected_theme()
{
    return 'modern';
}
function read_user_setting($name)
{
    return 0;
}
function read_config_option($name)
{
    return '';
}
function kill_session_var($name) {}
function debug_log_clear() {}
function sanitize_uri($uri)
{
    return $uri;
}
function display_output_messages($output)
{
    return '[]';
}
function kadupul_csrf_token(): string
{
    return 'fixture';
}
function __($text, ...$values)
{
    return $values === [] ? $text : sprintf($text, ...$values);
}
function __esc($text, ...$values)
{
    return html_escape(__($text, ...$values));
}
final class CactiSecureHeaders
{
    public static function contentSecurityPolicies()
    {
        return ['Content-Security-Policy' => "default-src 'self'"];
    }
    public static function getNonce()
    {
        return str_repeat('n', 24);
    }
    public static function getNonceAttribute()
    {
        return '';
    }
}
