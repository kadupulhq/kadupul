<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Application\Query\CurrentActor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ViewerAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class NativeSessionAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly NativeSessionRoutes $routes,
        private readonly AuthenticatedAccess $access,
        private readonly CurrentActor $currentActor,
        private readonly ViewerAccess $viewer,
    ) {}

    public function supports(Request $request): bool
    {
        return $this->routes->matches($request);
    }

    public function authenticate(Request $request): Passport
    {
        // /session and console routes retain console admission; only About and
        // the guest pages may restore a Basic or remembered login. Every adapter
        // rechecks the native credential; only the guest pages accept a guest
        // session.
        $actor = match (true) {
            $this->routes->console($request) => ($this->currentActor)(),
            $this->routes->admitsGuest($request) => $this->viewer->viewer(),
            default => $this->access->authenticatedActor(),
        };
        if ($actor === null) {
            throw new BadCredentialsException('Authentication required.');
        }
        $identity = new SessionIdentity($actor);

        return new SelfValidatingPassport(new UserBadge($identity->getUserIdentifier(), static fn(): SessionIdentity => $identity));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // Keep each route's existing localized HTML or JSON refusal contract.
        return null;
    }

    /**
     * An #[IsGranted] route reached without a console session. The body is
     * plain text, as the routes' own refusals are, and never cached.
     */
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new Response('Authentication required.', 401, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
