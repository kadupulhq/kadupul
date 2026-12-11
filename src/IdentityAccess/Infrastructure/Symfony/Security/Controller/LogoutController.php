<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Controller;

use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * A GET only asks for confirmation; the firewall's logout listener ends the
 * session on the POST, which must carry the logout CSRF token. The two need
 * different paths: the listener matches its route by the path it generates,
 * whatever the method.
 */
final readonly class LogoutController
{
    public const string ROUTE = 'identity_logout';
    public const string CONFIRM_ROUTE = 'identity_logout_confirm';
    /** Stateless, with same-origin evidence (framework.yaml stateless_token_ids). */
    public const string CSRF_TOKEN_ID = 'logout';

    #[Route('/logout/confirm', name: 'identity_logout_confirm', methods: ['GET', 'HEAD'])]
    public function confirm(Security $security, Environment $twig, UrlGeneratorInterface $urls): Response
    {
        if ($security->getToken() === null) {
            return new RedirectResponse($urls->generate(LocalLoginAuthenticator::ROUTE), Response::HTTP_SEE_OTHER);
        }

        return new Response($twig->render('identity_access/security/logout.html.twig'), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/logout', name: 'identity_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('The firewall handles logout before this controller runs.');
    }
}
