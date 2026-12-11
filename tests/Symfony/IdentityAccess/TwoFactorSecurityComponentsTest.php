<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\SymfonySecondFactorAttemptLimiter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingToken;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingVoter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorTrustResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolver;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/** The pending token, its voter and its trust resolver, on Symfony's own voter. */
final class TwoFactorSecurityComponentsTest extends TestCase
{
    public function testAPendingTokenPassesNoAuthenticationStateButIsStoredInTheSession(): void
    {
        $resolver = new TwoFactorTrustResolver(new AuthenticationTrustResolver());
        $voter = new TwoFactorPendingVoter(new AuthenticatedVoter($resolver));
        $pending = new TwoFactorPendingToken($this->user(), 'main', 100, false);
        $full = new PostAuthenticationToken($this->user(), 'main', ['ROLE_USER']);

        foreach ([AuthenticatedVoter::IS_AUTHENTICATED, AuthenticatedVoter::IS_AUTHENTICATED_FULLY, AuthenticatedVoter::IS_AUTHENTICATED_REMEMBERED, AuthenticatedVoter::IS_REMEMBERED, AuthenticatedVoter::IS_IMPERSONATOR] as $attribute) {
            self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($pending, null, [$attribute]), $attribute);
        }
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($pending, null, [AuthenticatedVoter::PUBLIC_ACCESS]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($full, null, [AuthenticatedVoter::IS_AUTHENTICATED_FULLY]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($full, null, ['ROLE_USER']));
        self::assertTrue($voter->supportsAttribute(AuthenticatedVoter::IS_AUTHENTICATED));
        self::assertTrue($voter->supportsType('null'));

        self::assertTrue($resolver->isAuthenticated($pending), 'the session listener stores only authenticated tokens');
        self::assertFalse($resolver->isFullFledged($pending));
        self::assertFalse($resolver->isRememberMe($pending));
        self::assertTrue($resolver->isFullFledged($full));
        self::assertFalse($resolver->isAuthenticated(null));
    }

    public function testThePendingTokenRoundTripsAndExpiresAfterFiveMinutes(): void
    {
        $token = new TwoFactorPendingToken($this->user(), 'main', 1000, true);

        $restored = unserialize(serialize($token));

        self::assertInstanceOf(TwoFactorPendingToken::class, $restored);
        self::assertSame(['main', 1000, true, [TwoFactorPendingToken::ROLE], '1'], [$restored->getFirewallName(), $restored->issuedAt(), $restored->enrols(), $restored->getRoleNames(), $restored->getUserIdentifier()]);
        self::assertFalse($restored->isExpired(1299));
        self::assertTrue($restored->isExpired(1300));
        self::assertTrue($restored->isExpired(999), 'a clock behind the step expires it');

        $restored->setAttributes([]);
        self::assertTrue($restored->isExpired(1000), 'a token without its issue time is expired');
        self::assertSame('', $restored->getFirewallName());
        self::assertFalse($restored->enrols());
    }

    private function user(): AccountUser
    {
        return new AccountUser(1, 'admin', 0, 'hash', true, false, false, CredentialGeneration::generate());
    }

    public function testAnUnavailableLimiterStoreRefusesTheAttemptAndAFailedResetIsOnlyLogged(): void
    {
        $factory = $this->createStub(RateLimiterFactoryInterface::class);
        $factory->method('create')->willThrowException(new \RuntimeException('cache pool unavailable'));
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $limiter = new SymfonySecondFactorAttemptLimiter($factory, $logger);

        self::assertSame(60, $limiter->consume(7));
        $limiter->reset(7);

        self::assertSame([
            ['error', 'Second-factor rate limiter storage failure; failing closed.', ['exception' => \RuntimeException::class]],
            ['warning', 'Second-factor rate limiter reset failed.', ['exception' => \RuntimeException::class]],
        ], $logger->records);
    }
}
