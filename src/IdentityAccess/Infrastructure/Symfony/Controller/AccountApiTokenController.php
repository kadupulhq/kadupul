<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Command\ApiTokenRefusal;
use Kadupul\IdentityAccess\Application\Command\ApiTokenRefused;
use Kadupul\IdentityAccess\Application\Command\ConfirmPassword;
use Kadupul\IdentityAccess\Application\Command\IssueApiToken;
use Kadupul\IdentityAccess\Application\Command\PasswordConfirmationLimited;
use Kadupul\IdentityAccess\Application\Command\RevokeApiToken;
use Kadupul\IdentityAccess\Application\Query\ListApiTokens;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\SessionIdentity;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\ClientAddress;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LoginPage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The API tokens of the signed-in account (ADR 0016, decision 2). */
final readonly class AccountApiTokenController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'api_tokens';
    private const int DEFAULT_DAYS = 90;

    public function __construct(
        private ListApiTokens $tokens,
        private ConfirmPassword $confirm,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private ClientAddress $clientAddress,
    ) {}

    #[Route('/account/api-tokens', name: 'account_api_tokens', methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_20')]
    public function tokens(Request $request, #[CurrentUser] SessionIdentity $user, IssueApiToken $issue): Response
    {
        $userId = $user->actor->id;
        $fields = ['name' => '', 'days' => (string) self::DEFAULT_DAYS];
        $error = null;
        $status = 422;
        try {
            if ($request->isMethod('POST')) {
                $post = $request->request->all();
                $fields = ['name' => $post['name'] ?? '', 'days' => $post['days'] ?? ''];
                $password = $post['current_password'] ?? '';
                if (!is_string($fields['name']) || !is_string($fields['days']) || !is_string($password)) {
                    return $this->text('The form token is invalid. Reload the page and try again.', 400, 'account_profile');
                }
                if (!$this->tokenIsValid('account_api_token_create', $request)) {
                    $error = $this->translator->trans('The form token is invalid. Reload the page and try again.', [], 'account_profile');
                } elseif (!$this->confirm->available($userId)) {
                    $error = $this->refusal(ApiTokenRefusal::Account);
                } else {
                    try {
                        $confirmed = ($this->confirm)($userId, $password, $this->clientAddress->of($request) ?? '');
                        if ($confirmed === null) {
                            throw new ApiTokenRefused(ApiTokenRefusal::Credentials);
                        }
                        $days = preg_match('/\A[0-9]{1,4}\z/', $fields['days']) === 1 ? (int) $fields['days'] : 0;
                        $issued = $issue($userId, $fields['name'], $days, $userId, $confirmed);

                        // The value is in this response only. If the page fails, the token is listed and can be revoked.
                        return $this->page($request, ['issued' => $issued]);
                    } catch (ApiTokenRefused $refused) {
                        $error = $this->refusal($refused->reason);
                    } catch (PasswordConfirmationLimited $limited) {
                        $minutes = (int) ceil($limited->retryAfter / 60);
                        $error = $this->translator->trans(LoginPage::THROTTLED, ['count' => $minutes, 'number' => $minutes], 'authentication+intl-icu');
                        $status = 429;
                    }
                }
            }

            return $this->page($request, [
                'issued' => null,
                'tokens' => ($this->tokens)($userId),
                'can_create' => $this->confirm->available($userId),
                'fields' => $fields,
                'name_length' => IssueApiToken::NAME_LENGTH,
                'max_days' => IssueApiToken::MAX_DAYS,
                'error' => $error,
                'revoked' => $request->isMethod('GET') && ($request->query->all()['revoked'] ?? null) === '1',
            ], $error === null ? 200 : $status);
        } catch (\Throwable $failure) {
            return $this->unavailable($failure);
        }
    }

    #[Route('/account/api-tokens/{id}/revoke', name: 'account_api_token_revoke', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_20')]
    public function revoke(int $id, Request $request, #[CurrentUser] SessionIdentity $user, RevokeApiToken $revoke): Response
    {
        if (!$this->tokenIsValid('account_api_token_revoke', $request)) {
            return $this->text('The form token is invalid. Reload the page and try again.', 403, 'account_profile');
        }
        try {
            // An unknown token, another account's and one already revoked look the same.
            $revoked = $revoke($user->actor->id, $id, $user->actor->id);
        } catch (\Throwable $failure) {
            return $this->unavailable($failure);
        }

        return new RedirectResponse($this->urls->generate('account_api_tokens', $revoked ? ['revoked' => '1'] : []), 303, self::HEADERS);
    }

    private function tokenIsValid(string $id, Request $request): bool
    {
        $token = $request->request->all()['_token'] ?? null;

        return is_string($token) && $this->csrf->isTokenValid(new CsrfToken($id, $token));
    }

    private function refusal(ApiTokenRefusal $reason): string
    {
        [$message, $max] = match ($reason) {
            ApiTokenRefusal::Name => ['Enter a name of up to %max% characters.', IssueApiToken::NAME_LENGTH],
            ApiTokenRefusal::Lifetime => ['Enter a number of days from 1 to %max%.', IssueApiToken::MAX_DAYS],
            ApiTokenRefusal::Account => ['Ask your administrator to create a token for this account.', null],
            ApiTokenRefusal::Credentials => ['Your current password is not correct. Please try again.', null],
            ApiTokenRefusal::NameTaken => ['You already have a token with this name.', null],
            ApiTokenRefusal::Limit => ['You already have %max% active tokens. Revoke one first.', IssueApiToken::PER_ACCOUNT],
        };

        return $this->translator->trans($message, $max === null ? [] : ['%max%' => $max], self::DOMAIN);
    }

    /** @param array<string, mixed> $view */
    private function page(Request $request, array $view, int $status = 200): Response
    {
        return new Response($request->isMethod('HEAD') ? '' : $this->twig->render('identity_access/api_tokens.html.twig', $view), $status, self::HEADERS);
    }

    private function unavailable(\Throwable $failure): Response
    {
        $this->logger->error('An API token page failed.', ['exception' => $failure]);
        $response = $this->text('API tokens are unavailable. Try again later.', 503);
        $response->headers->set('Retry-After', '30');

        return $response;
    }

    private function text(string $message, int $status, string $domain = self::DOMAIN): Response
    {
        return new Response($this->translator->trans($message, [], $domain), $status, self::HEADERS);
    }
}
