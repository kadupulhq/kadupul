<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\TwoFactorSecurityComponents;

use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\SymfonySecondFactorAttemptLimiter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingToken;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingVoter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorTrustResolver;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolver;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

// The pending token, its voter and its trust resolver, on Symfony's own voter.

test('a pending token passes no authentication state but is stored in the session', function (): void {
    $resolver = new TwoFactorTrustResolver(new AuthenticationTrustResolver());
    $voter = new TwoFactorPendingVoter(new AuthenticatedVoter($resolver));
    $pending = new TwoFactorPendingToken(user(), 'main', 100, false);
    $full = new PostAuthenticationToken(user(), 'main', ['ROLE_USER']);

    foreach ([AuthenticatedVoter::IS_AUTHENTICATED, AuthenticatedVoter::IS_AUTHENTICATED_FULLY, AuthenticatedVoter::IS_AUTHENTICATED_REMEMBERED, AuthenticatedVoter::IS_REMEMBERED, AuthenticatedVoter::IS_IMPERSONATOR] as $attribute) {
        expect($voter->vote($pending, null, [$attribute]))->toBe(VoterInterface::ACCESS_DENIED, $attribute);
    }
    expect($voter->vote($pending, null, [AuthenticatedVoter::PUBLIC_ACCESS]))->toBe(VoterInterface::ACCESS_GRANTED)
        ->and($voter->vote($full, null, [AuthenticatedVoter::IS_AUTHENTICATED_FULLY]))->toBe(VoterInterface::ACCESS_GRANTED)
        ->and($voter->vote($full, null, ['ROLE_USER']))->toBe(VoterInterface::ACCESS_ABSTAIN)
        ->and($voter->supportsAttribute(AuthenticatedVoter::IS_AUTHENTICATED))->toBeTrue()
        ->and($voter->supportsType('null'))->toBeTrue();

    expect($resolver->isAuthenticated($pending))->toBeTrue('the session listener stores only authenticated tokens')
        ->and($resolver->isFullFledged($pending))->toBeFalse()
        ->and($resolver->isRememberMe($pending))->toBeFalse()
        ->and($resolver->isFullFledged($full))->toBeTrue()
        ->and($resolver->isAuthenticated(null))->toBeFalse();
});

test('recent proof counts only after the second factor and respects both time windows', function (): void {
    $clock = new MockClock('@10000');
    $resolver = new TwoFactorTrustResolver(new AuthenticationTrustResolver(600, 60, $clock));
    $voter = new TwoFactorPendingVoter(new AuthenticatedVoter($resolver));
    $pending = new TwoFactorPendingToken(user(), 'main', 10000, false);
    $full = new PostAuthenticationToken(user(), 'main', ['ROLE_USER']);
    $pending->setAuthenticationProofs([AuthenticationMethod::PASSWORD => 10000]);
    $full->setAuthenticationProofs([AuthenticationMethod::MULTIPLE_FACTORS => 10000]);

    expect($resolver->isAuthenticatedRecently($pending))->toBeFalse()
        ->and($resolver->isAuthenticatedVeryRecently($pending))->toBeFalse();
    foreach ([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY, AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY] as $state) {
        expect($voter->vote($pending, null, [$state]))->toBe(VoterInterface::ACCESS_DENIED)
            ->and($voter->vote($full, null, [$state]))->toBe(VoterInterface::ACCESS_GRANTED);
    }

    $clock->sleep(61);
    $vote = new Vote();
    expect($resolver->isAuthenticatedRecently($full))->toBeTrue()
        ->and($voter->vote($full, null, [AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY], $vote))->toBe(VoterInterface::ACCESS_DENIED)
        ->and($vote->reAuthenticationAttribute)->toBe(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY);
    $clock->sleep(540);
    expect($resolver->isAuthenticatedRecently($full))->toBeFalse();
});

test('the pending token round trips and expires after five minutes', function (): void {
    $token = new TwoFactorPendingToken(user(), 'main', 1000, true);

    $restored = unserialize(serialize($token));

    expect($restored)->toBeInstanceOf(TwoFactorPendingToken::class)
        ->and([$restored->getFirewallName(), $restored->issuedAt(), $restored->enrols(), $restored->getRoleNames(), $restored->getUserIdentifier()])->toBe(['main', 1000, true, [TwoFactorPendingToken::ROLE], '1'])
        ->and($restored->isExpired(1299))->toBeFalse()
        ->and($restored->isExpired(1300))->toBeTrue()
        ->and($restored->isExpired(999))->toBeTrue('a clock behind the step expires it');

    $restored->setAttributes([]);
    expect($restored->isExpired(1000))->toBeTrue('a token without its issue time is expired')
        ->and($restored->getFirewallName())->toBe('')
        ->and($restored->enrols())->toBeFalse();
});

function user(): AccountUser
{
    return new AccountUser(1, 'admin', 0, 'hash', true, false, false, CredentialGeneration::generate());
}

test('an unavailable limiter store refuses the attempt and a failed reset is only logged', function (): void {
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

    expect($limiter->consume(7))->toBe(60);
    $limiter->reset(7);

    expect($logger->records)->toBe([
        ['error', 'Second-factor rate limiter storage failure; failing closed.', ['exception' => \RuntimeException::class]],
        ['warning', 'Second-factor rate limiter reset failed.', ['exception' => \RuntimeException::class]],
    ]);
});
