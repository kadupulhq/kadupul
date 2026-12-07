<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\AccessAttribute;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Viewing one External Link: each link has its own realm, 10000 plus its ID,
 * granted directly or through an enabled group, as is_realm_allowed() reads it.
 *
 * @extends Voter<string, int>
 */
final class ExternalLinkVoter extends Voter
{
    private const int REALM_OFFSET = 10000;

    public function __construct(private readonly RealmAccessChecker $realms) {}

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return $attribute === AccessAttribute::VIEW_EXTERNAL_LINK;
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === AccessAttribute::VIEW_EXTERNAL_LINK && is_int($subject) && $subject > 0 && $subject <= 16777215;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof SessionIdentity && $this->realms->hasRealm($user->actor->id, self::REALM_OFFSET + $subject);
    }
}
