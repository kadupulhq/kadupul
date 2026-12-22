<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The uncached answers of the user and user group pages. */
final readonly class PrincipalResponses
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private CsrfTokenManagerInterface $csrf,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {}

    /** @param array<string, int|string> $parameters */
    public function translate(PrincipalKind $kind, string $message, array $parameters = []): string
    {
        return $this->translator->trans($message, $parameters, $kind->value);
    }

    /**
     * @param array<string, int|string> $parameters
     * @param array<string, string> $headers
     */
    public function text(PrincipalKind $kind, string $message, int $status, array $parameters = [], array $headers = []): Response
    {
        return new Response($this->translate($kind, $message, $parameters), $status, self::HEADERS + $headers);
    }

    public function unavailable(PrincipalKind $kind, string $message): Response
    {
        return $this->text($kind, $message, 503, headers: ['Retry-After' => '30']);
    }

    /** @param array<string, mixed> $parameters */
    public function redirect(string $route, array $parameters, int $status): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate($route, $parameters), $status, self::HEADERS);
    }

    /** @param array<string, mixed> $context */
    public function page(Request $request, string $template, array $context, int $status): Response
    {
        return new Response($request->isMethod('HEAD') ? '' : $this->twig->render($template, $context), $status, self::HEADERS);
    }

    public function hasValidToken(string $id, mixed $token): bool
    {
        return is_string($token) && $this->csrf->isTokenValid(new CsrfToken($id, $token));
    }
}
