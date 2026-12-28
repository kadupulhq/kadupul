<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Contract\Actor;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * The account a Security token stands for. An AccountUser counts only in a
 * finished authentication on the api firewall: a pending second factor holds
 * one as well, and it must not pass a voter.
 */
final class AuthenticatedActor
{
    public const string API_FIREWALL = 'api';

    public static function from(?TokenInterface $token): ?Actor
    {
        $user = $token?->getUser();
        if ($user instanceof SessionIdentity) {
            return $user->actor;
        }

        return $user instanceof AccountUser && $token instanceof PostAuthenticationToken && $token->getFirewallName() === self::API_FIREWALL
            ? new Actor($user->id, $user->username)
            : null;
    }
}
