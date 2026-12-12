<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Controller;

use Kadupul\IdentityAccess\Application\Command\BeginSecondFactorEnrolment;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;
use Kadupul\IdentityAccess\Application\Query\SecondFactorStatus;
use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorRequirement;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPage;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingToken;
use Kadupul\Platform\Contract\OperatorLog;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * The form of the second sign-in step. TwoFactorAuthenticator handles its
 * POST; this controller only renders it for a pending, unexpired step.
 */
final readonly class TwoFactorController
{
    public function __construct(
        private TokenStorageInterface $tokens,
        private TwoFactorAuthenticator $authenticator,
        private BeginSecondFactorEnrolment $begin,
        private SecondFactorStatus $status,
        private TwoFactorPage $page,
        private Clock $clock,
        private UrlGeneratorInterface $urls,
        private OperatorLog $log,
    ) {}

    #[Route('/login/two-factor', name: 'identity_two_factor', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, AuthenticationUtils $utilities): Response
    {
        $token = $this->tokens->getToken();
        $user = $token?->getUser();
        if (!$token instanceof TwoFactorPendingToken || !$user instanceof AccountUser) {
            return new RedirectResponse($this->urls->generate('identity_login'), Response::HTTP_SEE_OTHER);
        }
        if ($token->isExpired($this->clock->now()->getTimestamp())) {
            return $this->authenticator->restart($request, TwoFactorAuthenticator::EXPIRED);
        }
        if ($request->isMethod('POST')) {
            return new RedirectResponse($this->urls->generate(TwoFactorAuthenticator::ROUTE), Response::HTTP_SEE_OTHER);
        }

        $error = $utilities->getLastAuthenticationError();
        if (!$token->enrols()) {
            return $this->page->signIn(null, null, $this->page->message($error), $this->page->status($error));
        }

        $requirement = $this->status->requirement($user->id);
        try {
            $challenge = ($this->begin)($user->id, $user->username);
        } catch (TwoFactorUnavailable $unavailable) {
            $this->log->record('AUTH', sprintf("LOGIN FAILED: The second factor of user '%s' is unavailable: %s", $user->username, $unavailable->getMessage()));
            $error = new CustomUserMessageAuthenticationException(TwoFactorAuthenticator::UNAVAILABLE);

            return $this->page->signIn(null, null, $this->page->message($error), $this->page->status($error));
        } catch (\LogicException) {
            // Enrolled since the password step: start again to verify instead.
            return $this->authenticator->restart($request, TwoFactorAuthenticator::EXPIRED);
        }

        return $this->page->signIn(
            $challenge,
            $requirement === TwoFactorRequirement::EnrolWithinGrace ? $this->status->policy($user->id)->deadline() : null,
            $this->page->message($error),
            $this->page->status($error),
        );
    }
}
