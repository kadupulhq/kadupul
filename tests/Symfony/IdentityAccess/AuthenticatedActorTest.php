<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\AuthenticatedActor;

use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ResourceAccess;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AuthenticatedActor;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\RealmVoter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\ResourceAccessVoter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\SessionIdentity;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TokenSecurityActor;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\TwoFactor\TwoFactorPendingToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

// Which Security tokens stand for a signed-in account. AccountUser also sits
// in a pending second factor, so its presence alone proves nothing.

function user(): AccountUser
{
    return new AccountUser(7, 'operator', 0, 'hash', true, false, false, CredentialGeneration::fromHex(str_repeat('a', 64)));
}

dataset('tokens', function (): iterable {
    yield 'none' => [null, false];
    yield 'native session' => [new PostAuthenticationToken(new SessionIdentity(new Actor(7, 'operator')), 'native_session', []), true];
    yield 'api token' => [new PostAuthenticationToken(user(), 'api', []), true];
    yield 'session firewall' => [new PostAuthenticationToken(user(), 'main', []), false];
    yield 'pending second factor' => [new TwoFactorPendingToken(user(), 'main', 0, false), false];
    yield 'pending second factor naming the api firewall' => [new TwoFactorPendingToken(user(), 'api', 0, false), false];
    yield 'another token class on the api firewall' => [new UsernamePasswordToken(user(), 'api', []), false];
});

test('only a finished authentication names an actor', function (?TokenInterface $token, bool $accepted): void {
    $storage = new TokenStorage();
    $storage->setToken($token);

    expect(AuthenticatedActor::from($token)?->id)->toBe($accepted ? 7 : null)
        ->and((new TokenSecurityActor($storage))->current()?->username)->toBe($accepted ? 'operator' : null);
})->with('tokens');

test('voters grant only to an actor', function (?TokenInterface $token, bool $accepted): void {
    if ($token === null) {
        $this->expectNotToPerformAssertions();

        return;
    }
    $realms = $this->createStub(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturn(true);
    $resources = $this->createStub(ResourceAccess::class);
    $resources->method('canViewGraph')->willReturn(true);
    $expected = $accepted ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;

    expect((new RealmVoter($realms))->vote($token, null, ['KADUPUL_REALM_8']))->toBe($expected)
        ->and((new ResourceAccessVoter($resources))->vote($token, 5, [ResourceAccessVoter::VIEW_GRAPH]))->toBe($expected);
})->with('tokens');
