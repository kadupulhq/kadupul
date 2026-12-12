<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor;

use Kadupul\IdentityAccess\Application\Command\EnrolmentChallenge;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** Renders the second-factor forms: the sign-in step and the account page. */
final readonly class TwoFactorPage
{
    public const string DOMAIN = 'authentication';
    public const string FORM_EXPIRED = 'This form has expired. Submit it again.';

    public function __construct(
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {}

    /** @param array<string, mixed> $context */
    public function render(string $template, array $context, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render($template, $context), $status, ['Cache-Control' => 'private, no-store']);
    }

    /** The sign-in step: a code form, or a new key to confirm. */
    public function signIn(?EnrolmentChallenge $challenge, ?int $deadline, ?string $error, int $status = Response::HTTP_OK): Response
    {
        return $this->render('identity_access/security/two_factor.html.twig', [
            'challenge' => $challenge,
            'deadline' => $deadline,
            'error' => $error,
        ], $status);
    }

    /** A translated message for an authentication error the second-factor forms show. */
    public function message(?AuthenticationException $error): ?string
    {
        if ($error === null) {
            return null;
        }
        $data = $error instanceof CustomUserMessageAuthenticationException ? $error->getMessageData() : [];
        $key = $error->getMessageKey();
        if ($key === TwoFactorAuthenticator::THROTTLED) {
            $seconds = $data['retry_after'] ?? 60;
            $minutes = (int) max(1, ceil((is_int($seconds) ? $seconds : 60) / 60));

            return $this->translator->trans($key, ['count' => $minutes, 'number' => $minutes], self::DOMAIN);
        }

        return $this->translator->trans($key, [], in_array($key, self::OWN, true) ? self::DOMAIN : 'console');
    }

    public function status(?AuthenticationException $error): int
    {
        return match ($error?->getMessageKey()) {
            TwoFactorAuthenticator::THROTTLED => Response::HTTP_TOO_MANY_REQUESTS,
            TwoFactorAuthenticator::UNAVAILABLE => Response::HTTP_SERVICE_UNAVAILABLE,
            null => Response::HTTP_OK,
            default => Response::HTTP_UNPROCESSABLE_ENTITY,
        };
    }

    /** Messages of the authentication domain; the rest are console catalog messages. */
    private const array OWN = [
        TwoFactorAuthenticator::WRONG_CODE,
        TwoFactorAuthenticator::UNAVAILABLE,
        TwoFactorAuthenticator::EXPIRED,
        TwoFactorAuthenticator::ENROLMENT_REQUIRED,
        self::FORM_EXPIRED,
    ];
}
