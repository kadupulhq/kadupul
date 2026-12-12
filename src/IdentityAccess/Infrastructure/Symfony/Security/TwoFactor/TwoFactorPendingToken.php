<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor;

use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;

/**
 * The half-signed-in state: the password was verified, the second factor is
 * pending (ADR 0015, decision 8). It carries only ROLE_TWO_FACTOR_PENDING,
 * TwoFactorPendingVoter refuses it every IS_AUTHENTICATED* attribute, and it
 * expires five minutes after the password step; only TwoFactorAuthenticator
 * replaces it with a full token, under a new session ID.
 *
 * As an AbstractToken it gets the session ContextListener's user check on
 * every request: AccountUser::isEqualTo() drops it when the account is
 * disabled, locked or its credential generation changes between the steps.
 */
final class TwoFactorPendingToken extends AbstractToken
{
    public const string ROLE = 'ROLE_TWO_FACTOR_PENDING';
    public const int LIFETIME_SECONDS = 300;

    private const string ISSUED_AT = 'kadupul_two_factor_issued_at';
    private const string FIREWALL = 'kadupul_two_factor_firewall';
    private const string ENROL = 'kadupul_two_factor_enrol';

    /** @param bool $enrol the account must (or may, within a grace period) enrol rather than verify */
    public function __construct(AccountUser $user, string $firewallName, int $issuedAt, bool $enrol)
    {
        parent::__construct([self::ROLE]);
        $this->setUser($user);
        $this->setAttribute(self::FIREWALL, $firewallName);
        $this->setAttribute(self::ISSUED_AT, $issuedAt);
        $this->setAttribute(self::ENROL, $enrol);
    }

    public function getFirewallName(): string
    {
        $name = $this->hasAttribute(self::FIREWALL) ? $this->getAttribute(self::FIREWALL) : null;

        return is_string($name) ? $name : '';
    }

    public function issuedAt(): int
    {
        $issued = $this->hasAttribute(self::ISSUED_AT) ? $this->getAttribute(self::ISSUED_AT) : null;

        return is_int($issued) ? $issued : 0;
    }

    /** A missing or malformed issue time reads as 0, which is long expired. */
    public function isExpired(int $now): bool
    {
        return $now - $this->issuedAt() >= self::LIFETIME_SECONDS || $now < $this->issuedAt();
    }

    public function enrols(): bool
    {
        return $this->hasAttribute(self::ENROL) && $this->getAttribute(self::ENROL) === true;
    }
}
