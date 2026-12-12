<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Controller;

use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LoginPage;
use Kadupul\Platform\Contract\InstallationPaths;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Shows the login form. LocalLoginAuthenticator answers a local form POST
 * before this runs; a POST that reaches here named no realm this stage
 * signs in, such as a directory realm or Web Basic.
 */
final readonly class LoginController
{
    #[Route('/login', name: 'identity_login', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, AuthenticationUtils $utilities, LoginPage $page, Security $security, InstallationPaths $paths): Response
    {
        if ($security->isGranted('ROLE_USER') || $security->isGranted('ROLE_GUEST')) {
            return new RedirectResponse($paths->path('index.php'), Response::HTTP_SEE_OTHER);
        }

        $error = $utilities->getLastAuthenticationError();
        if ($request->isMethod('POST')) {
            return $page->render($request, new CustomUserMessageAuthenticationException(LocalLoginAuthenticator::LOGIN_FAILED), '', Response::HTTP_FORBIDDEN);
        }

        return $page->render($request, $error, $utilities->getLastUsername());
    }
}
