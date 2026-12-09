<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Security;

use Kadupul\Graphing\Application\Port\ManagedObjectScope;
use Kadupul\Graphing\Domain\ManagedObjectKind;
use Kadupul\Graphing\Domain\ManagedObjects;
use Kadupul\IdentityAccess\Contract\ActorIdentity;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Grants KADUPUL_MANAGE_<KIND> on a ManagedObjects selection only when every
 * selected object exists and the account's graph and device policies permit
 * it. One missing or hidden id refuses the whole selection, so a partly
 * forged form changes nothing. A policy that cannot be read refuses.
 *
 * @extends Voter<string, ManagedObjects>
 */
final class ManagedObjectVoter extends Voter
{
    public function __construct(private readonly ManagedObjectScope $scope) {}

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return ManagedObjectKind::fromSecurityAttribute($attribute) !== null;
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof ManagedObjects && ManagedObjectKind::fromSecurityAttribute($attribute) === $subject->kind;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof ActorIdentity) {
            return false;
        }
        try {
            return $this->scope->permitted($user->actor->id, $subject) === $subject->ids;
        } catch (\Throwable) {
            $vote?->addReason('The account policy could not be read.');
            return false;
        }
    }
}
