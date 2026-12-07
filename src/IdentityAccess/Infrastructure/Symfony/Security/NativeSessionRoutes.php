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

    /** Template package workflows require an existing console session and their feature voter. */
    private const array TEMPLATE_ROUTES = ['platform_template_export', 'platform_template_export_legacy', 'platform_template_import', 'platform_template_import_confirm', 'platform_template_import_legacy', 'platform_package_import', 'platform_package_import_confirm', 'platform_package_import_legacy', 'platform_package_diff'];

    public function matches(Request $request): bool
    {
        return in_array($request->attributes->get('_route'), ['session', 'platform_about', 'platform_about_legacy'], true)
            || $this->console($request);
    }

    /** Whether the request is authenticated as the console actor rather than any signed-in account. */
    public function console(Request $request): bool
    {
        return $request->attributes->get('_route') === 'session'
            || in_array($request->attributes->get('_route'), self::TEMPLATE_ROUTES, true)
            || $request->attributes->get('_native_session') === self::CONSOLE;
    }
}
