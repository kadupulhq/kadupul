<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\SymfonyAdapters;

use Kadupul\IdentityAccess\Application\Port\DirectoryAuthenticationStatus;
use Kadupul\IdentityAccess\Application\Port\LoginRateLimitDecision;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ResourceAccess;
use Kadupul\IdentityAccess\Domain\AuthRealm;
use Kadupul\IdentityAccess\Domain\LdapDirectoryConfig;
use Kadupul\IdentityAccess\Domain\LdapSearchMode;
use Kadupul\IdentityAccess\Infrastructure\Ldap\SymfonyLdapDirectoryAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyPasswordHasher;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\RealmVoter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\ResourceAccessVoter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\SessionIdentity;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\SymfonyLoginRateLimiter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\SymfonyPasswordVerifier;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Validation\LoginCredentialsInput;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Validation\PasswordChangeInput;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Validation\SymfonyIdentityInputValidator;
use Symfony\Component\Ldap\Adapter\CollectionInterface;
use Symfony\Component\Ldap\Adapter\QueryInterface;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Exception\ConnectionException;
use Symfony\Component\Ldap\Exception\InvalidCredentialsException;
use Symfony\Component\Ldap\LdapInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Validator\Validation;

test('ldap search then bind escapes filter and verifies group', function (): void {
    $config = new LdapDirectoryConfig(
        server: 'ldap.example.internal',
        searchMode: LdapSearchMode::SpecificSearching,
        searchBase: 'ou=users,dc=example,dc=internal',
        searchFilter: '(uid=<username>)',
        bindDn: 'cn=svc,dc=example,dc=internal',
        bindPassword: 'svc-password',
        groupRequire: true,
        groupDn: 'cn=admins,ou=groups,dc=example,dc=internal',
        groupAttribute: 'member',
        fullNameAttribute: 'cn',
        emailAttribute: 'mail',
    );

    $userEntry = new Entry('uid=alice,ou=users,dc=example,dc=internal', [
        'cn' => ['Alice Admin'],
        'mail' => ['alice@example.internal'],
    ]);
    $groupEntry = new Entry('cn=admins,ou=groups,dc=example,dc=internal');

    $userCollection = $this->createStub(CollectionInterface::class);
    $userCollection->method('toArray')->willReturn([$userEntry]);
    $userQuery = $this->createStub(QueryInterface::class);
    $userQuery->method('execute')->willReturn($userCollection);

    $groupCollection = $this->createStub(CollectionInterface::class);
    $groupCollection->method('toArray')->willReturn([$groupEntry]);
    $groupQuery = $this->createStub(QueryInterface::class);
    $groupQuery->method('execute')->willReturn($groupCollection);

    $client = $this->createMock(LdapInterface::class);
    $client->method('escape')->willReturnCallback(
        static fn(string $subject): string => str_replace(['*', '(', ')'], ['\\2a', '\\28', '\\29'], $subject),
    );
    $client->expects($this->exactly(2))->method('bind')
        ->willReturnCallback(function (?string $dn, ?string $password): void {
            static $step = 0;
            $step++;
            if ($step === 1) {
                expect($dn)->toBe('cn=svc,dc=example,dc=internal')
                    ->and($password)->toBe('svc-password');
            } else {
                expect($dn)->toBe('uid=alice,ou=users,dc=example,dc=internal')
                    ->and($password)->toBe('user-pass');
            }
        });
    $client->expects($this->exactly(2))->method('query')
        ->willReturnCallback(function (string $dn, string $filter) use ($userQuery, $groupQuery): QueryInterface {
            if ($dn === 'ou=users,dc=example,dc=internal') {
                expect($filter)->toBe('(uid=alice\\28\\2a\\29)');

                return $userQuery;
            }
            expect($dn)->toBe('cn=admins,ou=groups,dc=example,dc=internal')
                ->and($filter)->toBe('(member=uid=alice,ou=users,dc=example,dc=internal)');

            return $groupQuery;
        });

    $adapter = new SymfonyLdapDirectoryAuthenticator(null, static fn(): LdapInterface => $client);
    $result = $adapter->authenticate($config, 'alice(*)', 'user-pass');

    expect($result->isAuthenticated())->toBeTrue()
        ->and($result->resolvedDn)->toBe('uid=alice,ou=users,dc=example,dc=internal')
        ->and($result->fullName)->toBe('Alice Admin')
        ->and($result->emailAddress)->toBe('alice@example.internal');
});

test('ldap maps invalid credentials and transport failure without disclosure', function (): void {
    $config = new LdapDirectoryConfig(server: 'ldap.example.internal', dnTemplate: 'uid=<username>,dc=example');

    $invalidClient = $this->createStub(LdapInterface::class);
    $invalidClient->method('escape')->willReturnArgument(0);
    $invalidClient->method('bind')->willThrowException(new InvalidCredentialsException('Internal bind failure detail'));

    $adapter = new SymfonyLdapDirectoryAuthenticator(null, static fn(): LdapInterface => $invalidClient);
    expect($adapter->authenticate($config, 'alice', 'wrong')->status)->toBe(DirectoryAuthenticationStatus::InvalidCredentials);

    $brokenClient = $this->createStub(LdapInterface::class);
    $brokenClient->method('escape')->willReturnArgument(0);
    $brokenClient->method('bind')->willThrowException(new ConnectionException('Can\'t contact LDAP server'));

    $brokenAdapter = new SymfonyLdapDirectoryAuthenticator(null, static fn(): LdapInterface => $brokenClient);
    expect($brokenAdapter->authenticate($config, 'alice', 'pass')->status)->toBe(DirectoryAuthenticationStatus::Unavailable);
});

test('login rate limiter canonicalizes ipv6 checks address first and fails closed', function (): void {
    expect(SymfonyLoginRateLimiter::canonicalizeAddress('::ffff:192.0.2.10'))->toBe('192.0.2.10')
        ->and(SymfonyLoginRateLimiter::canonicalizeAddress('2001:0db8:0000:0000:0000:0000:0000:0001'))->toBe('2001:db8::1');

    $addressFactory = new RateLimiterFactory([
        'id' => 'test_addr',
        'policy' => 'sliding_window',
        'limit' => 2,
        'interval' => '1 minute',
    ], new InMemoryStorage());
    $accountFactory = new RateLimiterFactory([
        'id' => 'test_acct',
        'policy' => 'sliding_window',
        'limit' => 5,
        'interval' => '1 minute',
    ], new InMemoryStorage());

    $limiter = new SymfonyLoginRateLimiter($addressFactory, $accountFactory);

    // Two requests from IPv4 and its IPv4-mapped IPv6 form consume the same address bucket.
    expect($limiter->consume('192.0.2.10', 'alice', 0)->allowed)->toBeTrue()
        ->and($limiter->consume('::ffff:192.0.2.10', 'bob', 0)->allowed)->toBeTrue();

    // Third request hits address limit without consuming carol's account bucket.
    $denied = $limiter->consume('192.0.2.10', 'carol', 0);
    expect($denied->allowed)->toBeFalse()
        ->and($denied->exhaustedBucket)->toBe(LoginRateLimitDecision::BUCKET_ADDRESS)
        ->and($denied->retryAfterSeconds)->toBeGreaterThanOrEqual(1);

    // Storage outage must fail closed.
    $failingFactory = $this->createStub(RateLimiterFactoryInterface::class);
    $failingFactory->method('create')->willThrowException(new \RuntimeException('cache down'));
    $failClosed = new SymfonyLoginRateLimiter($failingFactory, $accountFactory);
    $storageFailure = $failClosed->consume('192.0.2.20', 'alice', 0);
    expect($storageFailure->allowed)->toBeFalse()
        ->and($storageFailure->exhaustedBucket)->toBe(LoginRateLimitDecision::BUCKET_STORAGE_UNAVAILABLE);
});

test('symfony password verifier and input validator', function (): void {
    $verifier = new SymfonyPasswordVerifier(new LegacyPasswordHasher());
    $hash = $verifier->hash('SecretPass1!');
    expect($verifier->verify($hash, 'SecretPass1!'))->toBeTrue()
        ->and($verifier->verify($hash, 'wrong'))->toBeFalse()
        ->and($verifier->verify(md5('legacy'), 'legacy'))->toBeTrue()
        ->and($verifier->needsRehash(md5('legacy')))->toBeTrue();
    $verifier->padUnknownUserTiming();

    $validator = new SymfonyIdentityInputValidator(
        Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
    );
    $loginErrors = $validator->validate(new LoginCredentialsInput('', ''));
    \PHPUnit\Framework\Assert::assertArrayHasKey('username', $loginErrors);
    \PHPUnit\Framework\Assert::assertArrayHasKey('password', $loginErrors);
    expect($validator->validate(new LoginCredentialsInput('alice', 'SecretPass1!')))->toBe([]);

    $passwordErrors = $validator->validate(new PasswordChangeInput('old', 'NewPass1!', 'DifferentPass1!'));
    \PHPUnit\Framework\Assert::assertArrayHasKey('confirmPassword', $passwordErrors);
    expect($validator->validate(new PasswordChangeInput('old', 'NewPass1!', 'NewPass1!')))->toBe([]);
});

test('realm and resource access voters', function (): void {
    $checker = $this->createMock(RealmAccessChecker::class);
    $checker->expects($this->exactly(2))
        ->method('hasRealm')
        ->willReturnMap([
            [7, AuthRealm::UsersGroups->value, false, false],
            [7, AuthRealm::Graphs->value, true, true],
        ]);

    $token = new UsernamePasswordToken(new SessionIdentity(new Actor(7, 'alice')), 'native_session', []);
    $realmVoter = new RealmVoter($checker);

    expect($realmVoter->vote($token, null, [AuthRealm::UsersGroups->securityAttribute()]))->toBe(VoterInterface::ACCESS_DENIED)
        ->and($realmVoter->vote($token, null, [AuthRealm::Graphs->securityAttribute()]))->toBe(VoterInterface::ACCESS_GRANTED)
        ->and($realmVoter->vote($token, null, ['UNRELATED_ATTRIBUTE']))->toBe(VoterInterface::ACCESS_ABSTAIN);

    $resourceAccess = $this->createMock(ResourceAccess::class);
    $resourceAccess->expects($this->atLeastOnce())->method('canManageTree')->with(7, 7)->willReturn(true);
    $resourceAccess->expects($this->atLeastOnce())->method('canManageReport')->with(7, 99)->willReturn(false);
    $resourceAccess->method('canViewGraph')->willReturnCallback(static fn(int $actor, int $graph): bool => $actor === 7 && $graph === 5);

    $resourceVoter = new ResourceAccessVoter($resourceAccess);
    expect($resourceVoter->vote($token, 7, [ResourceAccessVoter::MANAGE_TREE]))->toBe(VoterInterface::ACCESS_GRANTED)
        ->and($resourceVoter->vote($token, 99, [ResourceAccessVoter::MANAGE_REPORT]))->toBe(VoterInterface::ACCESS_DENIED)
        ->and($resourceVoter->vote($token, 'not-an-int', [ResourceAccessVoter::MANAGE_TREE]))->toBe(VoterInterface::ACCESS_ABSTAIN)
        ->and($resourceVoter->vote($token, 5, [ResourceAccessVoter::VIEW_GRAPH]))->toBe(VoterInterface::ACCESS_GRANTED)
        ->and($resourceVoter->vote($token, 6, [ResourceAccessVoter::VIEW_GRAPH]))->toBe(VoterInterface::ACCESS_DENIED);
});
