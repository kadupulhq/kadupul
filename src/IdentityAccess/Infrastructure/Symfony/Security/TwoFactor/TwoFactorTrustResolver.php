<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * A pending second factor is neither fully authenticated nor remembered, so
 * IS_AUTHENTICATED_FULLY and IS_AUTHENTICATED_REMEMBERED refuse it and the
 * exception listener sends it to the entry point instead of a 403.
 *
 * isAuthenticated() stays true for it only because the session
 * ContextListener stores the token solely when that is true; the half-signed-
 * in step must survive to the next request. TwoFactorPendingVoter refuses
 * IS_AUTHENTICATED itself, so no access rule admits the pending token.
 */
#[AsDecorator('security.authentication.trust_resolver')]
final readonly class TwoFactorTrustResolver implements AuthenticationTrustResolverInterface
{
    public function __construct(
        #[AutowireDecorated]
        private AuthenticationTrustResolverInterface $inner,
    ) {}

    #[\Override]
    public function isAuthenticated(?TokenInterface $token = null): bool
    {
        return $token instanceof TwoFactorPendingToken || $this->inner->isAuthenticated($token);
    }

    #[\Override]
    public function isRememberMe(?TokenInterface $token = null): bool
    {
        return !$token instanceof TwoFactorPendingToken && $this->inner->isRememberMe($token);
    }

    #[\Override]
    public function isFullFledged(?TokenInterface $token = null): bool
    {
        return !$token instanceof TwoFactorPendingToken && $this->inner->isFullFledged($token);
    }

    public function isAuthenticatedRecently(?TokenInterface $token = null): bool
    {
        return !$token instanceof TwoFactorPendingToken && $this->inner->isAuthenticatedRecently($token);
    }

    public function isAuthenticatedVeryRecently(?TokenInterface $token = null): bool
    {
        return !$token instanceof TwoFactorPendingToken && $this->inner->isAuthenticatedVeryRecently($token);
    }
}
