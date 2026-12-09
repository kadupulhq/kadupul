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
        return in_array($request->attributes->get('_route'), ['session', 'platform_about', 'platform_about_legacy'], true)
            || $this->console($request)
            || $this->admitsGuest($request);
    }

    /** Whether the request is authenticated as the console actor rather than any signed-in account. */
    public function console(Request $request): bool
    {
        return $request->attributes->get('_route') === 'session'
            || $request->attributes->get('_native_session') === self::CONSOLE;
    }

    public function admitsGuest(Request $request): bool
    {
        return in_array($request->attributes->get('_route'), self::VIEWER_ROUTES, true);
    }
}
