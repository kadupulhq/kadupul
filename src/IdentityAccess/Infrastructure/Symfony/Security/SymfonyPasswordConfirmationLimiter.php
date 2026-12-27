<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Application\Port\PasswordConfirmationLimiter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/** The identity_password_confirmation limiter. Like the login limiters, it needs a writable cache to count. */
final readonly class SymfonyPasswordConfirmationLimiter implements PasswordConfirmationLimiter
{
    public function __construct(
        #[Autowire(service: 'limiter.identity_password_confirmation')]
        private RateLimiterFactoryInterface $limiter,
    ) {}

    #[\Override]
    public function consume(int $userId): ?int
    {
        $limit = $this->limiter($userId)->consume();

        return $limit->isAccepted() ? null : max(1, $limit->getRetryAfter()->getTimestamp() - time());
    }

    #[\Override]
    public function reset(int $userId): void
    {
        $this->limiter($userId)->reset();
    }

    private function limiter(int $userId): LimiterInterface
    {
        return $this->limiter->create('user:' . $userId);
    }
}
