<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Api;

use Kadupul\IdentityAccess\Application\Command\AuthenticateApiToken;
use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiTokenSecret;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/** Resolves a bearer token to its account and applies the limit for each token. */
final readonly class ApiAccessTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private AuthenticateApiToken $authenticate,
        #[Autowire(service: 'limiter.identity_api_token')]
        private RateLimiterFactoryInterface $limiter,
        private LoginActivity $signIn,
        private RequestStack $requests,
    ) {}

    #[\Override]
    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        // Before the token is read, so the answer does not say whether it works.
        if ($this->signIn->requiresHttps() && $this->requests->getMainRequest()?->isSecure() !== true) {
            throw new AccessDeniedHttpException('HTTPS is required.');
        }
        $secret = ApiTokenSecret::tryParse($accessToken);
        $token = $secret === null ? null : ($this->authenticate)($secret);
        if ($token === null) {
            throw new BadCredentialsException('Invalid API token.');
        }
        $limit = $this->limiter->create('token:' . $token->id)->consume();
        if (!$limit->isAccepted()) {
            throw new ApiTokenRateLimited($limit->getRetryAfter());
        }

        return new UserBadge((string) $token->userId);
    }
}
