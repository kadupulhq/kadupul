<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Controller\LogoutController;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingToken;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Closes every route but the ones that finish a sign-in while it is
 * incomplete: a forced password change, as include/auth.php redirected
 * every page to auth_changepassword.php. Voters never see such a request.
 *
 * Runs right after the firewall (priority 8), so it also covers routes whose
 * access_control or voters would otherwise admit the token. A token still
 * waiting for its second factor is left to access_control, which admits it
 * only to the public routes; the mark takes effect on the token that step issues.
 */
final readonly class AuthenticationGate implements EventSubscriberInterface
{
    private const array ALWAYS_OPEN = [LogoutController::ROUTE, LogoutController::CONFIRM_ROUTE];

    public function __construct(
        private TokenStorageInterface $tokens,
        private UrlGeneratorInterface $urls,
    ) {}

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 7]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokens->getToken();
        // A pending second factor comes first: access control keeps that token
        // on the second-factor step, whose new token carries the mark on.
        if ($token === null || $token instanceof TwoFactorPendingToken
            || !$token->hasAttribute(LocalLoginAuthenticator::PASSWORD_CHANGE_REQUIRED)) {
            return;
        }

        $route = $event->getRequest()->attributes->get('_route');
        if ($route === LoginRedirect::PASSWORD_ROUTE || in_array($route, self::ALWAYS_OPEN, true)) {
            return;
        }

        $event->setResponse($event->getRequest()->isMethodSafe()
            ? new RedirectResponse($this->urls->generate(LoginRedirect::PASSWORD_ROUTE), Response::HTTP_SEE_OTHER)
            : new Response('', Response::HTTP_FORBIDDEN));
    }
}
