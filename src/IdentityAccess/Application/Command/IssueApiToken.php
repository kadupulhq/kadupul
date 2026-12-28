<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiTokenSecret;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;

/**
 * Issues an API token (ADR 0016, decision 2). Callers authorize the actor
 * first and show the value once. A password change that commits after the
 * account is read leaves the token with the replaced generation, so it is
 * already unusable. A usable token's name cannot be used again, so a form sent
 * twice issues one token.
 */
final readonly class IssueApiToken
{
    public const int NAME_LENGTH = 100;
    public const int MAX_DAYS = 365;
    public const int PER_ACCOUNT = 20;

    public function __construct(
        private PasswordCredentialStore $accounts,
        private ApiTokenStore $tokens,
        private Clock $clock,
        private AuditTrail $audit,
    ) {}

    /**
     * @param ?CredentialGeneration $confirmed the generation ConfirmPassword returned, or null when an operator issues the token
     *
     * @throws ApiTokenRefused
     */
    public function __invoke(int $userId, string $name, int $days, int $actorId, ?CredentialGeneration $confirmed = null): IssuedApiToken
    {
        $name = trim($name);
        // \P{C} excludes control, format (bidirectional overrides) and unassigned characters.
        if (preg_match('/\A\P{C}{1,' . self::NAME_LENGTH . '}\z/Du', $name) !== 1) {
            throw new ApiTokenRefused(ApiTokenRefusal::Name);
        }
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new ApiTokenRefused(ApiTokenRefusal::Lifetime);
        }
        $account = $this->accounts->findAccountById($userId);
        if ($account === null || !$account->user->isEligibleForLogin($account->isGuestAccount) || $account->user->mustChangePassword) {
            throw new ApiTokenRefused(ApiTokenRefusal::Account);
        }
        if ($confirmed !== null && !$confirmed->matches($account->generation)) {
            throw new ApiTokenRefused(ApiTokenRefusal::Credentials);
        }

        $secret = ApiTokenSecret::generate();
        $issued = $this->clock->now();
        $now = $issued->getTimestamp();
        $expires = $now + $days * 86400;
        $id = $this->tokens->add($userId, $name, $secret->hash(), $account->generation, $now, $expires, self::PER_ACCOUNT);
        if ($id instanceof ApiTokenRefusal) {
            throw new ApiTokenRefused($id);
        }
        try {
            $this->audit->record(new AuditEvent(
                bin2hex(random_bytes(16)),
                $actorId,
                'authentication.create_api_token',
                'api_token',
                (string) $id,
                AuditEvent::ALLOWED,
                AuditEvent::SUCCEEDED,
                $issued->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
            ));
        } catch (\Throwable $error) {
            // Nobody has seen the value yet, so an unrecorded token need not survive.
            $this->tokens->revoke($userId, $id, $now);

            throw $error;
        }

        return new IssuedApiToken($id, $secret, $expires);
    }
}
