<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/** Route names preserve front-controller and subdirectory installations. */
final class NativeSessionRoutes implements RequestMatcherInterface
{
    /** Routes whose controllers authorize through voters and need console admission (realm 8). */
    public const array CONSOLE = ['session', 'platform_rrd_cleaner', 'platform_rrd_cleaner_action', 'platform_rrd_cleaner_rescan', 'platform_rrd_cleaner_legacy'];
    /** Routes for any signed-in account; like include/auth.php they may restore a Basic or remembered login. */
    private const array ACCOUNT = ['platform_about', 'platform_about_legacy', 'graphing_spike_removal', 'graphing_spike_removal_legacy'];

    public function matches(Request $request): bool
    {
        return in_array($request->attributes->get('_route'), [...self::CONSOLE, ...self::ACCOUNT], true);
    }
}
