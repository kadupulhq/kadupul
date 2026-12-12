<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Application\Port\LoginRateLimiter;
use Symfony\Component\HttpFoundation\RateLimiter\RequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * login_throttling's limiter for local logins, through LoginRateLimiter.
 *
 * Symfony's DefaultLoginRateLimiter consumes every bucket; this one stops at an
 * exhausted address bucket before a username bucket is allocated, keys
 * IPv4-mapped IPv6 with its IPv4 form, and refuses when the storage fails. A
 * refusal is a 429 and never touches the lockout counters.
 */
final readonly class LoginThrottlingLimiter implements RequestRateLimiterInterface
{
    /** The local account realm; LDAP realms get their own limiter in stage c. */
    private const int LOCAL_REALM = 0;

    public const string RETRY_AFTER_ATTRIBUTE = '_kadupul_login_retry_after';

    public function __construct(
        private LoginRateLimiter $limiter,
        private ClientAddress $clientAddress,
    ) {}

    #[\Override]
    public function consume(Request $request): RateLimit
    {
        // The second factor has its own per-account limit; its passport names
        // an account ID, not a submitted username.
        if (self::isSecondFactor($request)) {
            return new RateLimit(1, new \DateTimeImmutable(), true, 1);
        }
        $decision = $this->limiter->consume($this->address($request), $this->username($request), self::LOCAL_REALM);
        if ($decision->allowed) {
            return new RateLimit(1, new \DateTimeImmutable(), true, 1);
        }

        $request->attributes->set(self::RETRY_AFTER_ATTRIBUTE, $decision->retryAfterSeconds);

        return new RateLimit(0, new \DateTimeImmutable('+' . $decision->retryAfterSeconds . ' seconds'), false, 1);
    }

    #[\Override]
    public function reset(Request $request): void
    {
        if (self::isSecondFactor($request)) {
            return;
        }
        $this->limiter->resetAccount($this->username($request), self::LOCAL_REALM);
    }

    private function address(Request $request): string
    {
        // An unresolvable address (a misconfigured proxy) shares one bucket.
        return $this->clientAddress->of($request) ?? '';
    }

    private function username(Request $request): string
    {
        $username = $request->attributes->get(SecurityRequestAttributes::LAST_USERNAME);

        return is_string($username) ? $username : '';
    }

    private static function isSecondFactor(Request $request): bool
    {
        return $request->attributes->get('_route') === TwoFactor\TwoFactorAuthenticator::ROUTE;
    }
}
