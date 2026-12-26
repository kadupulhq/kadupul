<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\AccountUserProvider;

use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalPasswordCredentialStore;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUserChecker;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUserProvider;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\Exception\LockedException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

// The provider, equality and user checker together decide whether a session
// survives each request. These cases mirror auth_session_check_eligibility():
// a lockout, a disabled non-guest account, a password change and Logout
// Everywhere each end the session; a rehash does not.

beforeEach(function (): void {
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->database->executeStatement('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT NOT NULL, realm INTEGER NOT NULL DEFAULT 0, password TEXT NOT NULL, enabled TEXT NOT NULL, locked TEXT NOT NULL DEFAULT \'\', must_change_password TEXT NOT NULL DEFAULT \'\', password_change TEXT NOT NULL DEFAULT \'on\', failed_attempts INTEGER NOT NULL DEFAULT 0, lastfail INTEGER NOT NULL DEFAULT 0, full_name TEXT NOT NULL DEFAULT \'\', email_address TEXT NOT NULL DEFAULT \'\')');
    $this->database->executeStatement('CREATE TABLE settings_user (user_id INTEGER NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL, PRIMARY KEY (user_id, name))');
    $this->database->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $this->database->insert('user_auth', ['id' => 7, 'username' => 'operator', 'password' => password_hash('secret', PASSWORD_DEFAULT), 'enabled' => 'on']);
    $this->database->insert('user_auth', ['id' => 9, 'username' => 'guest', 'password' => '', 'enabled' => '']);
    $this->database->insert('user_auth', ['id' => 11, 'username' => 'directory', 'realm' => 3, 'password' => md5('secret'), 'enabled' => 'on']);
    $this->provider = new AccountUserProvider($this->database, new DbalPasswordCredentialStore($this->database));
});

test('loads snapshot with mapped generation', function (): void {
    $generation = str_repeat('a', 64);
    mapGeneration(7, $generation);

    $user = $this->provider->loadUserByIdentifier('7');

    expect($user->id)->toBe(7)
        ->and($user->username)->toBe('operator')
        ->and($user->accountRealm)->toBe(0)
        ->and($user->enabled)->toBeTrue()
        ->and($user->locked)->toBeFalse()
        ->and($user->guest)->toBeFalse()
        ->and($user->getCredentialGeneration())->toBe($generation)
        ->and($user->getRoles())->toBe([AccountUser::ROLE_USER]);
});

test('without mapping the generation is the password fingerprint', function (): void {
    $hash = storedHash(7);

    expect($this->provider->loadUserByIdentifier('7')->getCredentialGeneration())->toBe(CredentialGeneration::passwordFingerprint($hash));
});

dataset('malformed identifiers', function (): iterable {
    yield 'empty' => [''];
    yield 'zero' => ['0'];
    yield 'leading zero' => ['07'];
    yield 'trailing space' => ['7 '];
    yield 'trailing newline' => ["7\n"];
    yield 'negative' => ['-7'];
    yield 'decimal' => ['7.0'];
    yield 'exponent' => ['7e0'];
    yield 'username' => ['operator'];
    yield 'above INT UNSIGNED' => ['4294967296'];
    yield 'overflow' => ['99999999999999999999'];
});

test('rejects identifiers a loose resolver would accept', function (string $identifier): void {
    $this->expectException(UserNotFoundException::class);
    $this->provider->loadUserByIdentifier($identifier);
})->with('malformed identifiers');

test('unknown id is not found', function (): void {
    $this->expectException(UserNotFoundException::class);
    $this->provider->loadUserByIdentifier('8');
});

test('refresh of deleted account is not found', function (): void {
    $stored = $this->provider->loadUserByIdentifier('7');
    $this->database->delete('user_auth', ['id' => 7]);

    $this->expectException(UserNotFoundException::class);
    $this->provider->refreshUser($stored);
});

test('refresh rejects foreign user class', function (): void {
    $this->expectException(UnsupportedUserException::class);
    $this->provider->refreshUser(new InMemoryUser('7', null));
});

test('the checker leaves users of other providers to their own checks', function (): void {
    // A disabled in-memory user is not an account row; its provider's checker decides.
    (new AccountUserChecker())->checkPostAuth(new InMemoryUser('7', null, [], false));

    $this->addToAssertionCount(1);
});

test('unchanged account keeps the session', function (): void {
    $stored = $this->provider->loadUserByIdentifier('7');

    expect($stored->isEqualTo($this->provider->refreshUser($stored)))->toBeTrue();
});

test('logout everywhere ends other sessions', function (): void {
    mapGeneration(7, str_repeat('a', 64));
    $stored = $this->provider->loadUserByIdentifier('7');

    mapGeneration(7, str_repeat('b', 64));

    expect($stored->isEqualTo($this->provider->refreshUser($stored)))->toBeFalse();
});

test('password change ends other sessions even without a new mapping', function (): void {
    mapGeneration(7, str_repeat('a', 64));
    $stored = $this->provider->loadUserByIdentifier('7');

    // An administrator reset writes only the hash; the old mapping no longer
    // matches its fingerprint, so the generation falls back and changes.
    $this->database->update('user_auth', ['password' => password_hash('changed', PASSWORD_DEFAULT)], ['id' => 7]);

    expect($stored->isEqualTo($this->provider->refreshUser($stored)))->toBeFalse();
});

test('lockout ends the session and blocks authentication', function (): void {
    $stored = $this->provider->loadUserByIdentifier('7');
    $this->database->update('user_auth', ['locked' => 'on'], ['id' => 7]);
    $fresh = $this->provider->refreshUser($stored);

    expect($stored->isEqualTo($fresh))->toBeFalse();
    $this->expectException(LockedException::class);
    (new AccountUserChecker())->checkPostAuth($fresh);
});

test('disabling ends the session and blocks authentication', function (): void {
    $stored = $this->provider->loadUserByIdentifier('7');
    $this->database->update('user_auth', ['enabled' => ''], ['id' => 7]);
    $fresh = $this->provider->refreshUser($stored);

    expect($stored->isEqualTo($fresh))->toBeFalse();
    $this->expectException(DisabledException::class);
    (new AccountUserChecker())->checkPostAuth($fresh);
});

test('rename or realm change ends the session', function (): void {
    $stored = $this->provider->loadUserByIdentifier('7');
    $this->database->update('user_auth', ['username' => 'renamed'], ['id' => 7]);
    expect($stored->isEqualTo($this->provider->refreshUser($stored)))->toBeFalse();

    $this->database->update('user_auth', ['username' => 'operator', 'realm' => 2], ['id' => 7]);
    expect($stored->isEqualTo($this->provider->refreshUser($stored)))->toBeFalse();
});

test('disabled guest keeps guest session and role only', function (): void {
    $this->database->insert('settings', ['name' => 'guest_user', 'value' => 'guest']);
    $stored = $this->provider->loadUserByIdentifier('9');

    expect($stored->guest)->toBeTrue()
        ->and($stored->getRoles())->toBe([AccountUser::ROLE_GUEST])
        ->and($stored->isEqualTo($this->provider->refreshUser($stored)))->toBeTrue();

    $entry = new PostAuthenticationToken($stored, 'main', $stored->getRoles());
    $entry->setAttribute(AccountUserChecker::GUEST_ENTRY_ATTRIBUTE, true);
    (new AccountUserChecker())->checkPostAuth($stored, $entry);
});

test('disabled guest cannot sign in with its password', function (): void {
    $this->database->insert('settings', ['name' => 'guest_user', 'value' => 'guest']);
    $guest = $this->provider->loadUserByIdentifier('9');

    $this->expectException(DisabledException::class);
    (new AccountUserChecker())->checkPostAuth($guest, new PostAuthenticationToken($guest, 'main', $guest->getRoles()));
});

test('guest entry marker does not admit a disabled ordinary account', function (): void {
    $this->database->update('user_auth', ['enabled' => ''], ['id' => 7]);
    $user = $this->provider->loadUserByIdentifier('7');
    $token = new PostAuthenticationToken($user, 'main', $user->getRoles());
    $token->setAttribute(AccountUserChecker::GUEST_ENTRY_ATTRIBUTE, true);

    $this->expectException(DisabledException::class);
    (new AccountUserChecker())->checkPostAuth($user, $token);
});

test('pre authentication reveals nothing before credentials are checked', function (): void {
    $this->database->update('user_auth', ['locked' => 'on', 'enabled' => ''], ['id' => 7]);

    (new AccountUserChecker())->checkPreAuth($this->provider->loadUserByIdentifier('7'));
    $this->addToAssertionCount(1);
});

test('guest setting may name the account by id', function (): void {
    $this->database->insert('settings', ['name' => 'guest_user', 'value' => '9']);

    expect($this->provider->loadUserByIdentifier('9')->guest)->toBeTrue()
        ->and($this->provider->loadUserByIdentifier('7')->guest)->toBeFalse();
});

test('default guest setting names no account', function (): void {
    expect($this->provider->loadUserByIdentifier('9')->guest)->toBeFalse();
    $this->database->insert('settings', ['name' => 'guest_user', 'value' => '0']);
    expect($this->provider->loadUserByIdentifier('9')->guest)->toBeFalse();
});

test('guest session ends when the account stops being the guest', function (): void {
    $this->database->insert('settings', ['name' => 'guest_user', 'value' => 'guest']);
    $stored = $this->provider->loadUserByIdentifier('9');
    $this->database->update('settings', ['value' => '0'], ['name' => 'guest_user']);

    // The former guest is now a disabled ordinary account.
    expect($stored->isEqualTo($this->provider->refreshUser($stored)))->toBeFalse();
});

test('rehash keeps generation and other sessions', function (): void {
    mapGeneration(7, str_repeat('c', 64));
    $stored = $this->provider->loadUserByIdentifier('7');
    $newHash = password_hash('secret', PASSWORD_DEFAULT);

    $this->provider->upgradePassword($stored, $newHash);

    expect(storedHash(7))->toBe($newHash);
    $fresh = $this->provider->refreshUser($stored);
    expect($fresh->getCredentialGeneration())->toBe(str_repeat('c', 64))
        ->and($stored->isEqualTo($fresh))->toBeTrue();
});

test('rehash skips non local accounts', function (): void {
    $stored = $this->provider->loadUserByIdentifier('11');

    $this->provider->upgradePassword($stored, password_hash('secret', PASSWORD_DEFAULT));

    expect(storedHash(11))->toBe(md5('secret'));
});

test('rehash is a no op after a concurrent password change', function (): void {
    $stored = $this->provider->loadUserByIdentifier('7');
    $changed = password_hash('changed', PASSWORD_DEFAULT);
    $this->database->update('user_auth', ['password' => $changed], ['id' => 7]);

    $this->provider->upgradePassword($stored, password_hash('secret', PASSWORD_DEFAULT));

    expect(storedHash(7))->toBe($changed);
});

test('supports only account user', function (): void {
    expect($this->provider->supportsClass(AccountUser::class))->toBeTrue()
        ->and($this->provider->supportsClass(InMemoryUser::class))->toBeFalse();
});

function mapGeneration(int $userId, string $generation): void
{
    test()->database->executeStatement(
        "REPLACE INTO settings_user (user_id, name, value) VALUES (?, 'auth_credential_generation', ?)",
        [$userId, CredentialGeneration::fromHex($generation)->mappingFor(storedHash($userId))],
    );
}

function storedHash(int $userId): string
{
    $hash = test()->database->fetchOne('SELECT password FROM user_auth WHERE id = ?', [$userId]);
    expect($hash)->toBeString();

    return $hash;
}
