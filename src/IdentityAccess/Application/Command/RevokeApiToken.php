<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;

final readonly class RevokeApiToken
{
    public function __construct(private ApiTokenStore $tokens, private Clock $clock, private AuditTrail $audit) {}

    /** False when the account has no such token or it is already revoked. */
    public function __invoke(int $userId, int $tokenId, int $actorId): bool
    {
        $now = $this->clock->now();
        if (!$this->tokens->revoke($userId, $tokenId, $now->getTimestamp())) {
            return false;
        }
        $this->audit->record(new AuditEvent(
            bin2hex(random_bytes(16)),
            $actorId,
            'authentication.revoke_api_token',
            'api_token',
            (string) $tokenId,
            AuditEvent::ALLOWED,
            AuditEvent::SUCCEEDED,
            $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
        ));

        return true;
    }
}
