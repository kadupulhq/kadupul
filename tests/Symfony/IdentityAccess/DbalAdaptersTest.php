<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\DbalAdapters;

use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Domain\DirectoryType;
use Kadupul\IdentityAccess\Domain\LdapEncryption;
use Kadupul\IdentityAccess\Domain\LdapTlsCertRequirement;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalAccountLockout;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalAccountLockoutFailure;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalAuthDomainRepository;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalLoginActivity;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalPasswordCredentialStore;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalRealmAccessChecker;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalSessionCredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalSessionRevocation;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalTwoFactorCredentials;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalTwoFactorPolicies;
use Kadupul\Platform\Contract\OperatorLog;

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $this->database->executeStatement('CREATE TABLE settings_user (user_id INTEGER NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL, PRIMARY KEY (user_id, name))');
    $this->database->executeStatement('CREATE TABLE user_auth (
            id INTEGER PRIMARY KEY,
            username TEXT NOT NULL,
            realm INTEGER NOT NULL DEFAULT 0,
            password TEXT NOT NULL,
            enabled TEXT NOT NULL DEFAULT "on",
            locked TEXT NOT NULL DEFAULT "",
            must_change_password TEXT NOT NULL DEFAULT "",
            password_change TEXT NOT NULL DEFAULT "on",
            failed_attempts INTEGER NOT NULL DEFAULT 0,
            lastfail INTEGER NOT NULL DEFAULT 0,
            lastlogin INTEGER NOT NULL DEFAULT -1,
            lastchange INTEGER NOT NULL DEFAULT -1,
            password_history TEXT NOT NULL DEFAULT "-1",
            full_name TEXT NOT NULL DEFAULT "",
            email_address TEXT NOT NULL DEFAULT ""
        )');
    $this->database->executeStatement('CREATE TABLE user_auth_cache (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, hostname TEXT NOT NULL, last_update TEXT NOT NULL, token TEXT NOT NULL)');
    $this->database->executeStatement('CREATE TABLE sessions (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, access INTEGER NOT NULL, data TEXT NOT NULL)');
    $this->database->executeStatement('CREATE TABLE user_auth_realm (user_id INTEGER NOT NULL, realm_id INTEGER NOT NULL, PRIMARY KEY (user_id, realm_id))');
    $this->database->executeStatement('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, name TEXT NOT NULL, enabled TEXT NOT NULL DEFAULT "on")');
    $this->database->executeStatement('CREATE TABLE user_auth_group_members (group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (group_id, user_id))');
    $this->database->executeStatement('CREATE TABLE user_auth_group_realm (group_id INTEGER NOT NULL, realm_id INTEGER NOT NULL, PRIMARY KEY (group_id, realm_id))');
    $this->database->executeStatement('CREATE TABLE user_domains (domain_id INTEGER PRIMARY KEY, domain_name TEXT NOT NULL, type INTEGER NOT NULL, enabled TEXT NOT NULL, defdomain INTEGER NOT NULL, user_id INTEGER NOT NULL)');
    $this->database->executeStatement('CREATE TABLE user_domains_ldap (
            domain_id INTEGER PRIMARY KEY, server TEXT NOT NULL, port INTEGER NOT NULL, port_ssl INTEGER NOT NULL,
            proto_version INTEGER NOT NULL, encryption INTEGER NOT NULL, referrals INTEGER NOT NULL, mode INTEGER NOT NULL,
            dn TEXT NOT NULL, group_require TEXT NOT NULL, group_dn TEXT NOT NULL, group_attrib TEXT NOT NULL,
            group_member_type INTEGER NOT NULL, search_base TEXT NOT NULL, search_filter TEXT NOT NULL,
            specific_dn TEXT NOT NULL, specific_password TEXT NOT NULL, cn_full_name TEXT NOT NULL, cn_email TEXT NOT NULL
        )');
});

test('dbal session revocation rotates generation and purges sessions', function (): void {
    $this->database->insert('user_auth', ['id' => 7, 'username' => 'alice', 'realm' => 0, 'password' => 'hash-v1']);
    $this->database->insert('user_auth_cache', ['user_id' => 7, 'hostname' => '127.0.0.1', 'last_update' => '2026-11-26 00:00:00', 'token' => 'tok']);
    $this->database->insert('sessions', ['id' => 'sess1', 'user_id' => 7, 'access' => 100, 'data' => 'payload']);

    $current = CredentialGeneration::fromStoredPassword('hash-v1');
    $next = CredentialGeneration::generate();
    $revoker = new DbalSessionRevocation($this->database);

    // Stale generation is rejected and preserves rows.
    expect($revoker->revokeAll(7, CredentialGeneration::generate(), $next))->toBeFalse()
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_cache WHERE user_id = 7'))->toBe(1);

    // Current generation succeeds, bumps auth_credential_generation, and clears tokens + sessions.
    expect($revoker->revokeAll(7, $current, $next))->toBeTrue()
        ->and(DbalSessionCredentialGeneration::forAccount($this->database, 7, 'hash-v1'))->toBe($next->toHex())
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_cache WHERE user_id = 7'))->toBe(0)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM sessions WHERE user_id = 7'))->toBe(0);
});

test('dbal password credential store rehash preserves generation and change rotates it', function (): void {
    $this->database->insert('user_auth', ['id' => 9, 'username' => 'bob', 'realm' => 0, 'password' => 'old-hash', 'must_change_password' => 'on']);
    $this->database->insert('user_auth_cache', ['user_id' => 9, 'hostname' => '127.0.0.1', 'last_update' => '2026-11-26 00:00:00', 'token' => 'tok']);
    $this->database->insert('settings', ['name' => 'secpass_lockfailed', 'value' => '4']);
    $this->database->insert('settings', ['name' => 'secpass_unlocktime', 'value' => '30']);

    $store = new DbalPasswordCredentialStore($this->database);
    $account = $store->findLocalAccountByUsername('bob');
    expect($account)->not->toBeNull();
    $initialGen = $account->generation;

    // Rehash preserves existing credential generation.
    expect($store->updatePasswordPreservingSessions(9, 'old-hash', 'rehashed-hash'))->toBeTrue()
        ->and(DbalSessionCredentialGeneration::forAccount($this->database, 9, 'rehashed-hash'))->toBe($initialGen->toHex());

    // Password change rotates generation, clears must_change_password, and purges remembered cache.
    $rotated = CredentialGeneration::generate();
    expect($store->changePasswordAndRotateGeneration(9, 'rehashed-hash', 'brand-new-hash', $rotated))->toBeTrue()
        ->and(DbalSessionCredentialGeneration::forAccount($this->database, 9, 'brand-new-hash'))->toBe($rotated->toHex())
        ->and($this->database->fetchOne('SELECT must_change_password FROM user_auth WHERE id = 9'))->toBe('')
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_auth_cache WHERE user_id = 9'))->toBe(0);

    expect($store->lockoutPolicy()->failureLimit)->toBe(4)
        ->and($store->complexityPolicy()->enforced)->toBeTrue();
});

test('dbal auth domain repository and realm access checker', function (): void {
    $this->database->insert('user_domains', ['domain_id' => 2, 'domain_name' => 'AD', 'type' => 2, 'enabled' => 'on', 'defdomain' => 1, 'user_id' => 1]);
    $this->database->insert('user_domains_ldap', [
        'domain_id' => 2, 'server' => 'ad.example.internal', 'port' => 389, 'port_ssl' => 636,
        'proto_version' => 3, 'encryption' => 2, 'referrals' => 0, 'mode' => 2,
        'dn' => '', 'group_require' => '', 'group_dn' => '', 'group_attrib' => 'member',
        'group_member_type' => 1, 'search_base' => 'dc=example,dc=internal', 'search_filter' => '(sAMAccountName=<username>)',
        'specific_dn' => 'cn=bind', 'specific_password' => 'bind-pass', 'cn_full_name' => 'displayName', 'cn_email' => 'mail',
    ]);

    $repo = new DbalAuthDomainRepository($this->database);
    $domain = $repo->findDefaultEnabled();
    expect($domain)->not->toBeNull()
        ->and($domain->id)->toBe(2)
        ->and($domain->type)->toBe(DirectoryType::ActiveDirectory)
        ->and($domain->ldapConfig->encryption)->toBe(LdapEncryption::StartTls)
        ->and($domain->ldapConfig->tlsCertRequirement)->toBe(LdapTlsCertRequirement::Demand)
        ->and($domain->accountRealm())->toBe(1002);

    $this->database->insert('user_auth_realm', ['user_id' => 5, 'realm_id' => 8]);
    $this->database->insert('user_auth_group', ['id' => 3, 'name' => 'Admins', 'enabled' => 'on']);
    $this->database->insert('user_auth_group_members', ['group_id' => 3, 'user_id' => 5]);
    $this->database->insert('user_auth_group_realm', ['group_id' => 3, 'realm_id' => 15]);

    $realms = new DbalRealmAccessChecker($this->database);
    expect($realms->hasRealm(5, 8))->toBeTrue()
        ->and($realms->hasRealm(5, 15, true))->toBeTrue()
        ->and($realms->hasRealm(5, 15, false))->toBeFalse()
        ->and($realms->hasRealm(5, 29))->toBeFalse();
});

test('a password change keeps only the configured number of earlier hashes', function (): void {
    $this->database->insert('user_auth', ['id' => 9, 'username' => 'bob', 'realm' => 0, 'password' => 'hash-4', 'password_history' => 'hash-1|hash-2|hash-3']);
    $store = new DbalPasswordCredentialStore($this->database);

    expect($store->changePasswordAndRotateGeneration(9, 'hash-4', 'hash-5', CredentialGeneration::generate(), 3))->toBeTrue();

    // The oldest hash leaves as the replaced one joins, so the depth is kept.
    expect($this->database->fetchOne('SELECT password_history FROM user_auth WHERE id = 9'))->toBe('hash-2|hash-3|hash-4');
});

test('lockout adapters ignore an unknown account and refuse an unreadable counter', function (): void {
    $failure = new DbalAccountLockoutFailure($this->database, $this->createStub(OperatorLog::class));
    expect($failure->find('nobody', 0))->toBeNull();

    // A counter that is not a number fails closed rather than unlocking the account.
    $this->database->insert('user_auth', ['id' => 3, 'username' => 'carol', 'realm' => 0, 'password' => 'hash', 'lastfail' => 'not-a-time']);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Account lockout state is invalid.');
    (new DbalAccountLockout($this->database))->find('carol', 0);
});

test('last login is recorded only while account expiry is configured', function (): void {
    $this->database->insert('user_auth', ['id' => 4, 'username' => 'dave', 'realm' => 0, 'password' => 'hash']);
    $this->database->insert('user_auth', ['id' => 5, 'username' => 'erin', 'realm' => 0, 'password' => 'hash', 'enabled' => '']);
    $activity = new DbalLoginActivity($this->database);

    $activity->recordLastLogin(4);
    expect((int) $this->database->fetchOne('SELECT lastlogin FROM user_auth WHERE id = 4'))->toBe(-1);

    $this->database->insert('settings', ['name' => 'secpass_expireaccount', 'value' => '90']);
    $before = time();
    $activity->recordLastLogin(4);
    $activity->recordLastLogin(5);

    expect((int) $this->database->fetchOne('SELECT lastlogin FROM user_auth WHERE id = 4'))->toBeGreaterThanOrEqual($before)
        ->and((int) $this->database->fetchOne('SELECT lastlogin FROM user_auth WHERE id = 5'))->toBe(-1, 'a disabled account keeps its last login');
});

test('turning a group policy off removes only that groups deadline', function (): void {
    $this->database->executeStatement('CREATE TABLE user_auth_two_factor_policy (group_id INTEGER PRIMARY KEY, enrol_by INTEGER NOT NULL)');
    $this->database->insert('user_auth_two_factor_policy', ['group_id' => 1, 'enrol_by' => 1_800_000_000]);
    $this->database->insert('user_auth_two_factor_policy', ['group_id' => 2, 'enrol_by' => 1_800_000_500]);
    $policies = new DbalTwoFactorPolicies($this->database);

    expect($policies->setGroupDeadline(1, null))->toBeTrue();

    expect($policies->groupDeadline(1))->toBeNull()
        ->and($policies->groupDeadline(2))->toBe(1_800_000_500);
});

test('a recovery code row without a hash fails closed', function (): void {
    $this->database->executeStatement('CREATE TABLE user_auth_two_factor_recovery (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, code_hash TEXT, used INTEGER)');
    $this->database->insert('user_auth_two_factor_recovery', ['id' => 1, 'user_id' => 7, 'code_hash' => null]);

    $this->expectException(\UnexpectedValueException::class);
    (new DbalTwoFactorCredentials($this->database))->unusedRecoveryCodes(7);
});
