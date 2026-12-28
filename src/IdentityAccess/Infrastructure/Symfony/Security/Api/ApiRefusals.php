<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Api;

use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\ClientAddress;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\SymfonyLoginRateLimiter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Every refusal of the api firewall. Failed tokens count against the client
 * address; a working token is never refused for another client's failures.
 */
final readonly class ApiRefusals implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface, AccessDeniedHandlerInterface
{
    public function __construct(
        #[Autowire(service: 'limiter.identity_api_failure')]
        private RateLimiterFactoryInterface $failures,
        private ClientAddress $clientAddress,
    ) {}

    #[\Override]
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return ApiError::Unauthenticated->response();
    }

    #[\Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof ApiTokenRateLimited) {
            return self::exhausted($exception->retryAfter);
        }
        // An unresolvable address (a misconfigured proxy) shares one bucket.
        $address = SymfonyLoginRateLimiter::canonicalizeAddress($this->clientAddress->of($request) ?? '');
        $limit = $this->failures->create('addr:' . $address)->consume();

        return $limit->isAccepted() ? ApiError::Unauthenticated->response() : self::exhausted($limit->getRetryAfter());
    }

    #[\Override]
    public function handle(Request $request, AccessDeniedException $accessDeniedException): Response
    {
        return ApiError::PermissionDenied->response();
    }

    private static function exhausted(\DateTimeImmutable $retryAfter): Response
    {
        return ApiError::ResourceExhausted->response(['Retry-After' => (string) max(1, $retryAfter->getTimestamp() - time())]);
    }
}
