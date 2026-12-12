<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Csrf;

use Kadupul\Platform\Application\Port\RequestForgeryProtection;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** The request forgery port over Symfony's configured CSRF token manager. */
final readonly class SymfonyRequestForgeryProtection implements RequestForgeryProtection
{
    public function __construct(private CsrfTokenManagerInterface $tokens) {}

    public function pageToken(): string
    {
        return $this->tokens->getToken(CsrfTokenIds::PAGE)->getValue();
    }

    public function isPageTokenValid(string $token): bool
    {
        return $token !== '' && $this->tokens->isTokenValid(new CsrfToken(CsrfTokenIds::PAGE, $token));
    }

    public function resetPageToken(): void
    {
        $this->tokens->removeToken(CsrfTokenIds::PAGE);
    }

    public function loginToken(): string
    {
        return $this->tokens->getToken(CsrfTokenIds::AUTHENTICATE)->getValue();
    }

    public function isLoginTokenValid(string $token): bool
    {
        return $token !== '' && $this->tokens->isTokenValid(new CsrfToken(CsrfTokenIds::AUTHENTICATE, $token));
    }
}
