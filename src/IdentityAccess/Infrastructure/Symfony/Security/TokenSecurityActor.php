<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\SecurityActor;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

#[AsAlias(SecurityActor::class)]
final readonly class TokenSecurityActor implements SecurityActor
{
    public function __construct(private TokenStorageInterface $tokens) {}

    #[\Override]
    public function current(): ?Actor
    {
        $user = $this->tokens->getToken()?->getUser();

        return $user instanceof SessionIdentity ? $user->actor : null;
    }
}
