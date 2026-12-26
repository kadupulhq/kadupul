<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\DomainModels;

use Kadupul\IdentityAccess\Domain\AuthDomain;
use Kadupul\IdentityAccess\Domain\AuthMethod;
use Kadupul\IdentityAccess\Domain\AuthRealm;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Domain\DirectoryType;
use Kadupul\IdentityAccess\Domain\Event\CredentialsRevoked;
use Kadupul\IdentityAccess\Domain\Event\RealmGrantChanged;
use Kadupul\IdentityAccess\Domain\Event\UserAuthenticated;
use Kadupul\IdentityAccess\Domain\GraphAuthMode;
use Kadupul\IdentityAccess\Domain\LdapDirectoryConfig;
use Kadupul\IdentityAccess\Domain\LdapEncryption;
use Kadupul\IdentityAccess\Domain\LdapSearchMode;
use Kadupul\IdentityAccess\Domain\LdapTlsCertRequirement;
use Kadupul\IdentityAccess\Domain\Policy\LockoutPolicy;
use Kadupul\IdentityAccess\Domain\RememberedToken;
use Kadupul\IdentityAccess\Domain\User;
use Kadupul\IdentityAccess\Domain\UserGroup;
use Kadupul\IdentityAccess\Domain\VisibilityDefault;

test('auth realm security attributes and classification', function (): void {
    expect(AuthRealm::SettingsUtilities->securityAttribute())->toBe('KADUPUL_REALM_15')
        ->and(AuthRealm::fromSecurityAttribute('KADUPUL_REALM_15'))->toBe(AuthRealm::SettingsUtilities)
        ->and(AuthRealm::fromSecurityAttribute('KADUPUL_REALM_1043'))->toBe(AuthRealm::SpikeHandling)
        ->and(AuthRealm::fromSecurityAttribute('KADUPUL_REALM_99999'))->toBeNull()
        ->and(AuthRealm::fromSecurityAttribute('ROLE_USER'))->toBeNull()
        ->and(AuthRealm::UsersGroups->requiresConsoleAccess())->toBeTrue()
        ->and(AuthRealm::ViewGraphs->requiresConsoleAccess())->toBeFalse()
        ->and(AuthRealm::ConsoleAccess->label())->toBe('Console Access');
});

test('auth method and directory enums', function (): void {
    expect(AuthMethod::Builtin->supportsDirectoryAuthentication())->toBeFalse()
        ->and(AuthMethod::Builtin->supportsLocalPassword())->toBeTrue()
        ->and(AuthMethod::WebBasic->supportsLocalPassword())->toBeFalse()
        ->and(AuthMethod::Ldap->supportsDirectoryAuthentication())->toBeTrue()
        ->and(AuthMethod::MultipleDomains->supportsDirectoryAuthentication())->toBeTrue();

    expect(DirectoryType::ActiveDirectory->label())->toBe('Active Directory')
        ->and(LdapEncryption::Ldaps->scheme())->toBe('ldaps')
        ->and(LdapEncryption::StartTls->usesTls())->toBeTrue()
        ->and(LdapEncryption::None->usesTls())->toBeFalse()
        ->and(LdapSearchMode::NoSearching->requiresSearch())->toBeFalse()
        ->and(LdapSearchMode::SpecificSearching->requiresSearch())->toBeTrue()
        ->and(LdapTlsCertRequirement::fromStored(null))->toBe(LdapTlsCertRequirement::Demand)
        ->and(LdapTlsCertRequirement::fromStored('invalid'))->toBe(LdapTlsCertRequirement::Demand);
    expect(LdapTlsCertRequirement::fromStored('0'))->toBe(LdapTlsCertRequirement::Never)
        ->and(LdapTlsCertRequirement::Demand->openLdapOptionName())->toBe('demand')
        ->and(VisibilityDefault::fromStored('1'))->toBe(VisibilityDefault::Allow)
        ->and(GraphAuthMode::fromStored(false))->toBe(GraphAuthMode::Permissive)
        ->and(GraphAuthMode::fromStored('2'))->toBe(GraphAuthMode::Restrictive);
});

test('credential generation lifecycle and mapping', function (): void {
    $gen = CredentialGeneration::generate();
    expect(strlen($gen->toHex()))->toBe(64)
        ->and($gen->matches($gen->toHex()))->toBeTrue()
        ->and($gen->matches('not-hex'))->toBeFalse();

    $mapping = $gen->mappingFor('stored-hash-1');
    $resolved = CredentialGeneration::resolveFromMapping('stored-hash-1', $mapping);
    expect($gen->matches($resolved))->toBeTrue();

    // Mismatched password fingerprint falls back to the password's own SHA-256.
    $fallback = CredentialGeneration::resolveFromMapping('different-hash', $mapping);
    expect($fallback->toHex())->toBe(CredentialGeneration::passwordFingerprint('different-hash'));

    $this->expectException(\InvalidArgumentException::class);
    CredentialGeneration::fromHex('UPPERCASE_NOT_ALLOWED');
});

test('remembered token v1 hmac binding and cookie parsing', function (): void {
    $gen1 = CredentialGeneration::generate();
    $gen2 = CredentialGeneration::generate();

    $token = RememberedToken::issue($gen1);
    expect($token->isVersioned())->toBeTrue()
        ->and($token->isValidForGeneration($gen1))->toBeTrue()
        ->and($token->isValidForGeneration($gen2))->toBeFalse()
        ->and($token->storageHash())->toBe(hash('sha512', $token->raw()));

    $cookie = $token->formatCookie(42, 0);
    $parsed = RememberedToken::parseCookie($cookie);
    expect($parsed)->not->toBeNull()
        ->and($parsed['identity'])->toBe('42')
        ->and($parsed['realm'])->toBe(0)
        ->and($parsed['token']->isValidForGeneration($gen1))->toBeTrue();

    // Two-part legacy cookie defaults to realm 0 and unversioned tokens pass only when allowed.
    $legacyParsed = RememberedToken::parseCookie('admin,' . str_repeat('f', 64));
    expect($legacyParsed)->not->toBeNull()
        ->and($legacyParsed['realm'])->toBe(0)
        ->and($legacyParsed['token']->isVersioned())->toBeFalse()
        ->and($legacyParsed['token']->isValidForGeneration($gen1, false))->toBeTrue()
        ->and($legacyParsed['token']->isValidForGeneration($gen1, true))->toBeFalse();

    // Malformed v1 token is always rejected.
    $malformedV1 = RememberedToken::fromRaw('v1.short.bad');
    expect($malformedV1->isValidForGeneration($gen1))->toBeFalse()
        ->and(RememberedToken::parseCookie('broken'))->toBeNull();
});

test('ldap directory config invariants and uri', function (): void {
    $config = new LdapDirectoryConfig(
        server: 'ldap.example.internal',
        port: 389,
        sslPort: 636,
        encryption: LdapEncryption::Ldaps,
        searchMode: LdapSearchMode::SpecificSearching,
        bindDn: 'cn=bind,dc=example,dc=internal',
        bindPassword: 'secret-bind-password',
    );

    expect($config->effectivePort())->toBe(636)
        ->and($config->connectionUri())->toBe('ldaps://ldap.example.internal:636')
        ->and($config->usesSearchThenBind())->toBeTrue()
        ->and($config->usesStartTls())->toBeFalse()
        ->and($config->bindPassword())->toBe('secret-bind-password')
        ->and(LdapDirectoryConfig::accountRealmForDomain(7))->toBe(1007);

    $this->expectException(\InvalidArgumentException::class);
    new LdapDirectoryConfig(server: 'ldap.example.internal', groupRequire: true, groupDn: '');
});

test('user aggregate lifecycle and events', function (): void {
    $gen1 = CredentialGeneration::generate();
    $gen2 = CredentialGeneration::generate();
    $now = new \DateTimeImmutable('2026-11-26T12:00:00Z');

    $user = new User(
        id: 7,
        username: 'alice',
        accountRealm: 0,
        credentialGeneration: $gen1,
        mustChangePassword: true,
        passwordChangeAllowed: true,
        directRealms: [8],
    );

    expect($user->isEligibleForLogin())->toBeTrue()
        ->and($user->isEligibleForLogin(true))->toBeFalse()
        ->and($user->requiresForcedPasswordChange())->toBeTrue()
        ->and($user->hasDirectRealm(AuthRealm::ConsoleAccess))->toBeTrue();

    $user->grantRealm(AuthRealm::SitesDevicesData, $now);
    $user->revokeRealm(AuthRealm::ConsoleAccess, $now);
    $user->recordAuthentication(AuthMethod::Builtin, '192.0.2.10', $now);
    $user->completePasswordChange($gen2, $now);

    expect($user->mustChangePassword)->toBeFalse()
        ->and($user->credentialGeneration->matches($gen2))->toBeTrue()
        ->and($user->directRealms)->toBe([AuthRealm::SitesDevicesData->value]);

    $events = $user->releaseEvents();
    expect($events)->toHaveCount(4)
        ->and($events[0])->toBeInstanceOf(RealmGrantChanged::class)
        ->and($events[0]->granted)->toBeTrue()
        ->and($events[1])->toBeInstanceOf(RealmGrantChanged::class)
        ->and($events[1]->granted)->toBeFalse()
        ->and($events[2])->toBeInstanceOf(UserAuthenticated::class)
        ->and($events[3])->toBeInstanceOf(CredentialsRevoked::class)
        ->and($user->releaseEvents())->toBe([]);

    $policy = new LockoutPolicy(2, 10);
    expect($user->recordFailedLogin($policy, 1000))->toBeFalse()
        ->and($user->recordFailedLogin($policy, 1010))->toBeTrue()
        ->and($user->locked)->toBeTrue()
        ->and($user->recoverLockout($policy, 1610))->toBeFalse(); // boundary: elapsed == window (600)
    expect($user->recoverLockout($policy, 1611))->toBeTrue()
        ->and($user->locked)->toBeFalse()
        ->and($user->failedAttempts)->toBe(0);
});

test('user group and auth domain aggregates', function (): void {
    $now = new \DateTimeImmutable('2026-11-26T12:00:00Z');
    $group = new UserGroup(id: 3, name: 'Operators', realms: [8]);
    $group->grantRealm(AuthRealm::Graphs, $now);
    $group->addMember(42);

    expect($group->hasEffectiveRealm(AuthRealm::Graphs))->toBeTrue()
        ->and($group->containsMember(42))->toBeTrue();
    $group->disable();
    expect($group->hasEffectiveRealm(AuthRealm::Graphs))->toBeFalse()
        ->and($group->releaseEvents())->toHaveCount(1);

    $domain = new AuthDomain(
        id: 5,
        name: 'CorpAD',
        type: DirectoryType::ActiveDirectory,
        ldapConfig: new LdapDirectoryConfig(server: 'ad.example.internal'),
    );
    expect($domain->accountRealm())->toBe(1005);
    $domain->markAsDefault();
    expect($domain->isDefault)->toBeTrue();
    $domain->disable();
    expect($domain->enabled)->toBeFalse();
});
