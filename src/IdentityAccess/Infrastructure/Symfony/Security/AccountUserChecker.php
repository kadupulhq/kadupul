<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\Exception\LockedException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Refuses a locked account, and a disabled account, before a token is issued.
 *
 * The checks run after credentials are verified, so a failed attempt does not
 * reveal account state through a faster refusal. A disabled guest account is
 * admitted only through guest entry, which marks its token with
 * GUEST_ENTRY_ATTRIBUTE: legacy let a disabled guest serve guest pages but
 * never sign in with the guest password. Timed lockout recovery belongs to the
 * login authenticator, which updates the stored flag first.
 */
final readonly class AccountUserChecker implements UserCheckerInterface
{
    public const string GUEST_ENTRY_ATTRIBUTE = 'kadupul_guest_entry';

    #[\Override]
    public function checkPreAuth(UserInterface $user): void {}

    #[\Override]
    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        if (!$user instanceof AccountUser) {
            return;
        }

        if ($user->locked) {
            throw new LockedException('Account is locked.');
        }

        $guestEntry = $user->guest && $token?->hasAttribute(self::GUEST_ENTRY_ATTRIBUTE) === true;
        if (!$user->enabled && !$guestEntry) {
            throw new DisabledException('Account is disabled.');
        }
    }
}
