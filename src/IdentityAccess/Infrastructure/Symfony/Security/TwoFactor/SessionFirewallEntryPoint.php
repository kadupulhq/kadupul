<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor;

use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/** A page refused to a pending second factor sends the browser to the code form, others to the login form. */
final readonly class SessionFirewallEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(
        private TokenStorageInterface $tokens,
        private UrlGeneratorInterface $urls,
        private LocalLoginAuthenticator $login,
    ) {}

    #[\Override]
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if ($this->tokens->getToken() instanceof TwoFactorPendingToken) {
            return new RedirectResponse($this->urls->generate(TwoFactorAuthenticator::ROUTE), Response::HTTP_SEE_OTHER);
        }

        return $this->login->start($request, $authException);
    }
}
