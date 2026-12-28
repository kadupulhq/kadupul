<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

use Kadupul\IdentityAccess\Domain\AuthenticationLogResult;

/** Login-time account checks and records that the legacy login kept in auth_login.php. */
interface LoginActivity
{
    /** auth_method; 0 when unset or not a number, which no login form accepts. */
    public function authMethod(): int;

    /** force_https: credentials are accepted only over HTTPS. */
    public function requiresHttps(): bool;

    /** secpass_forceold: existing passwords must meet the complexity rules at login. */
    public function forcesComplexityOnLogin(): bool;

    /** auth_user_has_access(): a direct realm, a group realm, or guest graph access. */
    public function hasAnyAccess(int $userId): bool;

    /** user_log row; $userId is 0 when the username names no account. */
    public function recordAttempt(string $username, int $userId, AuthenticationLogResult $result, string $address): void;

    /** user_auth.lastlogin, kept only while secpass_expireaccount is enabled. */
    public function recordLastLogin(int $userId): void;

    /** login_opts of the account, overridden by the highest group value other than 4. */
    public function loginOptions(int $userId): int;

    /**
     * Enabled LDAP domains in name order, for the realm choice of auth_method 4.
     *
     * @return list<array{id: int, name: string, default: bool}>
     */
    public function loginDomains(): array;
}
