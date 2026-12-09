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

    public function matches(Request $request): bool
    {
        return in_array($request->attributes->get('_route'), [
            'session', 'platform_about', 'platform_about_legacy',
            // Report pages authorize their realm and each report through the voters.
            'reporting_reports_admin', 'reporting_reports_user', 'reporting_report_create', 'reporting_report_edit',
            'reporting_report_preview', 'reporting_report_send', 'reporting_report_item_create', 'reporting_report_item_edit',
            'reporting_report_item_operation', 'reporting_report_options', 'reporting_report_action', 'reporting_reports_legacy',
        ], true)
            || $this->console($request);
    }

    /** Whether the request is authenticated as the console actor rather than any signed-in account. */
    public function console(Request $request): bool
    {
        return $request->attributes->get('_route') === 'session'
            || $request->attributes->get('_native_session') === self::CONSOLE;
    }
}
