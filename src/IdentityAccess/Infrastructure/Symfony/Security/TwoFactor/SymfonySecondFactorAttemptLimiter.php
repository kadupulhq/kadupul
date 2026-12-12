<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor;

use Kadupul\IdentityAccess\Application\Port\SecondFactorAttemptLimiter;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The identity_two_factor_account limiter (5 per 15 minutes). Storage failure
 * refuses the attempt, as the login limiter does.
 */
final readonly class SymfonySecondFactorAttemptLimiter implements SecondFactorAttemptLimiter
{
    private const int STORAGE_UNAVAILABLE_RETRY_SECONDS = 60;

    public function __construct(
        #[Autowire(service: 'limiter.identity_two_factor_account')]
        private RateLimiterFactoryInterface $limiter,
        private ?LoggerInterface $logger = null,
    ) {}

    #[\Override]
    public function consume(int $userId): ?int
    {
        try {
            $limit = $this->limiter->create('user:' . $userId)->consume(1);
        } catch (\Throwable $error) {
            $this->logger?->error('Second-factor rate limiter storage failure; failing closed.', ['exception' => $error::class]);

            return self::STORAGE_UNAVAILABLE_RETRY_SECONDS;
        }

        return $limit->isAccepted() ? null : max(1, $limit->getRetryAfter()->getTimestamp() - time());
    }

    #[\Override]
    public function reset(int $userId): void
    {
        try {
            $this->limiter->create('user:' . $userId)->reset();
        } catch (\Throwable $error) {
            $this->logger?->warning('Second-factor rate limiter reset failed.', ['exception' => $error::class]);
        }
    }
}
