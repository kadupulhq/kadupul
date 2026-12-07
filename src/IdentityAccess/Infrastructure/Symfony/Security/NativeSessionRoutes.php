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
            // Plugin Management uses this firewall's token to check realms 8 and 101.
            'extensions_plugins', 'extensions_plugins_legacy', 'extensions_plugin_action', 'extensions_plugin_uninstall',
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
