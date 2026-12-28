<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Route names preserve front-controller and subdirectory installations. A
 * console route joins the firewall with the route default
 * `_native_session: console`; it is then authenticated as the console actor
 * (realm 8), and its #[IsGranted] attributes decide the rest.
 */
final class NativeSessionRoutes implements RequestMatcherInterface
{
    public const string CONSOLE = 'console';
    /** Routes whose controllers authorize through voters and need console admission (realm 8). */
    private const array CONSOLE_ROUTES = [
        'session', 'platform_rrd_cleaner', 'platform_rrd_cleaner_action', 'platform_rrd_cleaner_rescan', 'platform_rrd_cleaner_legacy',
        // Plugin Management uses this firewall's token to check realms 8 and 101.
        'extensions_plugins', 'extensions_plugins_legacy', 'extensions_plugin_action', 'extensions_plugin_uninstall',
    ];
    /** Routes for any signed-in account; like include/auth.php they may restore a Basic or remembered login. */
    private const array ACCOUNT_ROUTES = [
        'platform_about',
        'platform_about_legacy',
        'graphing_spike_removal',
        'graphing_spike_removal_legacy',
        'account_profile',
        'account_profile_reset',
        'account_profile_logout_everywhere',
        'account_profile_legacy',
        'account_api_tokens',
        'account_api_token_revoke',
    ];

    /** Report pages authorize their realm and each report through the voters. */
    private const array REPORT_ROUTES = [
        'reporting_reports_admin', 'reporting_reports_user', 'reporting_report_create', 'reporting_report_edit',
        'reporting_report_preview', 'reporting_report_send', 'reporting_report_item_create', 'reporting_report_item_edit',
        'reporting_report_item_operation', 'reporting_report_options', 'reporting_report_action', 'reporting_reports_legacy',
    ];

    /** Template package workflows require an existing console session and their feature voter. */
    private const array TEMPLATE_ROUTES = ['platform_template_export', 'platform_template_export_legacy', 'platform_template_import', 'platform_template_import_confirm', 'platform_template_import_legacy', 'platform_package_import', 'platform_package_import_confirm', 'platform_package_import_legacy', 'platform_package_diff'];

    /**
     * Pages native auth.php opened to the guest account ($guest_account):
     * an established guest session is their identity too, and realms decide.
     */
    private const array VIEWER_ROUTES = [
        'platform_help_legacy',
        'platform_logs', 'platform_logs_user', 'platform_log_purge', 'platform_logs_legacy', 'platform_logs_user_legacy',
        'navigation_link_view', 'navigation_link_view_legacy',
    ];

    public function matches(Request $request): bool
    {
        return in_array($request->attributes->get('_route'), [...self::CONSOLE_ROUTES, ...self::ACCOUNT_ROUTES, ...self::REPORT_ROUTES], true)
            || $this->console($request)
            || $this->admitsGuest($request);
    }

    /** Whether the request is authenticated as the console actor rather than any signed-in account. */
    public function console(Request $request): bool
    {
        return in_array($request->attributes->get('_route'), [...self::CONSOLE_ROUTES, ...self::TEMPLATE_ROUTES], true)
            || $request->attributes->get('_native_session') === self::CONSOLE;
    }

    public function admitsGuest(Request $request): bool
    {
        return in_array($request->attributes->get('_route'), self::VIEWER_ROUTES, true);
    }
}
