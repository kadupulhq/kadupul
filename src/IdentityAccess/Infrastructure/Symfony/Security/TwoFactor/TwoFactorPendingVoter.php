<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Authorization\Voter\CacheableVoterInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Refuses every authentication-state attribute (IS_AUTHENTICATED and the rest)
 * to a pending second factor, before the authenticated voter sees it; only
 * PUBLIC_ACCESS still applies. Any other attribute goes to the decorated
 * voter unchanged.
 */
#[AsDecorator('security.access.authenticated_voter')]
final readonly class TwoFactorPendingVoter implements CacheableVoterInterface
{
    public function __construct(
        #[AutowireDecorated]
        private CacheableVoterInterface $inner,
    ) {}

    #[\Override]
    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        if ($token instanceof TwoFactorPendingToken) {
            foreach ($attributes as $attribute) {
                if (is_string($attribute) && $attribute !== AuthenticatedVoter::PUBLIC_ACCESS && $this->inner->supportsAttribute($attribute)) {
                    return VoterInterface::ACCESS_DENIED;
                }
            }
        }

        return $this->inner->vote($token, $subject, $attributes, $vote);
    }

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return $this->inner->supportsAttribute($attribute);
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return $this->inner->supportsType($subjectType);
    }
}
