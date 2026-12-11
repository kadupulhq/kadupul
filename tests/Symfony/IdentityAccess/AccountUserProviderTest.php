<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalPasswordCredentialStore;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUserChecker;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUserProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\Exception\LockedException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * The provider, equality and user checker together decide whether a session
 * survives each request. These cases mirror auth_session_check_eligibility():
 * a lockout, a disabled non-guest account, a password change and Logout
 * Everywhere each end the session; a rehash does not.
 */
final class AccountUserProviderTest extends TestCase
{
    private Connection $database;
    private AccountUserProvider $provider;

    protected function setUp(): void
    {
        $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->database->executeStatement('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT NOT NULL, realm INTEGER NOT NULL DEFAULT 0, password TEXT NOT NULL, enabled TEXT NOT NULL, locked TEXT NOT NULL DEFAULT \'\', must_change_password TEXT NOT NULL DEFAULT \'\', password_change TEXT NOT NULL DEFAULT \'on\', failed_attempts INTEGER NOT NULL DEFAULT 0, lastfail INTEGER NOT NULL DEFAULT 0, full_name TEXT NOT NULL DEFAULT \'\', email_address TEXT NOT NULL DEFAULT \'\')');
        $this->database->executeStatement('CREATE TABLE settings_user (user_id INTEGER NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL, PRIMARY KEY (user_id, name))');
        $this->database->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $this->database->insert('user_auth', ['id' => 7, 'username' => 'operator', 'password' => password_hash('secret', PASSWORD_DEFAULT), 'enabled' => 'on']);
        $this->database->insert('user_auth', ['id' => 9, 'username' => 'guest', 'password' => '', 'enabled' => '']);
        $this->database->insert('user_auth', ['id' => 11, 'username' => 'directory', 'realm' => 3, 'password' => md5('secret'), 'enabled' => 'on']);
        $this->provider = new AccountUserProvider($this->database, new DbalPasswordCredentialStore($this->database));
    }

    public function testLoadsSnapshotWithMappedGeneration(): void
    {
        $generation = str_repeat('a', 64);
        $this->mapGeneration(7, $generation);

        $user = $this->provider->loadUserByIdentifier('7');

        $this->assertSame(7, $user->id);
        $this->assertSame('operator', $user->username);
        $this->assertSame(0, $user->accountRealm);
        $this->assertTrue($user->enabled);
        $this->assertFalse($user->locked);
        $this->assertFalse($user->guest);
        $this->assertSame($generation, $user->getCredentialGeneration());
        $this->assertSame([AccountUser::ROLE_USER], $user->getRoles());
    }

    public function testWithoutMappingTheGenerationIsThePasswordFingerprint(): void
    {
        $hash = $this->storedHash(7);

        $this->assertSame(CredentialGeneration::passwordFingerprint($hash), $this->provider->loadUserByIdentifier('7')->getCredentialGeneration());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedIdentifiers(): iterable
    {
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
    }

    #[DataProvider('malformedIdentifiers')]
    public function testRejectsIdentifiersALooseResolverWouldAccept(string $identifier): void
    {
        $this->expectException(UserNotFoundException::class);
        $this->provider->loadUserByIdentifier($identifier);
    }

    public function testUnknownIdIsNotFound(): void
    {
        $this->expectException(UserNotFoundException::class);
        $this->provider->loadUserByIdentifier('8');
    }

    public function testRefreshOfDeletedAccountIsNotFound(): void
    {
        $stored = $this->provider->loadUserByIdentifier('7');
        $this->database->delete('user_auth', ['id' => 7]);

        $this->expectException(UserNotFoundException::class);
        $this->provider->refreshUser($stored);
    }

    public function testRefreshRejectsForeignUserClass(): void
    {
        $this->expectException(UnsupportedUserException::class);
        $this->provider->refreshUser(new InMemoryUser('7', null));
    }

    public function testTheCheckerLeavesUsersOfOtherProvidersToTheirOwnChecks(): void
    {
        // A disabled in-memory user is not an account row; its provider's checker decides.
        (new AccountUserChecker())->checkPostAuth(new InMemoryUser('7', null, [], false));

        $this->addToAssertionCount(1);
    }

    public function testUnchangedAccountKeepsTheSession(): void
    {
        $stored = $this->provider->loadUserByIdentifier('7');

        $this->assertTrue($stored->isEqualTo($this->provider->refreshUser($stored)));
    }

    public function testLogoutEverywhereEndsOtherSessions(): void
    {
        $this->mapGeneration(7, str_repeat('a', 64));
        $stored = $this->provider->loadUserByIdentifier('7');

        $this->mapGeneration(7, str_repeat('b', 64));

        $this->assertFalse($stored->isEqualTo($this->provider->refreshUser($stored)));
    }

    public function testPasswordChangeEndsOtherSessionsEvenWithoutANewMapping(): void
    {
        $this->mapGeneration(7, str_repeat('a', 64));
        $stored = $this->provider->loadUserByIdentifier('7');

        // An administrator reset writes only the hash; the old mapping no longer
        // matches its fingerprint, so the generation falls back and changes.
        $this->database->update('user_auth', ['password' => password_hash('changed', PASSWORD_DEFAULT)], ['id' => 7]);

        $this->assertFalse($stored->isEqualTo($this->provider->refreshUser($stored)));
    }

    public function testLockoutEndsTheSessionAndBlocksAuthentication(): void
    {
        $stored = $this->provider->loadUserByIdentifier('7');
        $this->database->update('user_auth', ['locked' => 'on'], ['id' => 7]);
        $fresh = $this->provider->refreshUser($stored);

        $this->assertFalse($stored->isEqualTo($fresh));
        $this->expectException(LockedException::class);
        (new AccountUserChecker())->checkPostAuth($fresh);
    }

    public function testDisablingEndsTheSessionAndBlocksAuthentication(): void
    {
        $stored = $this->provider->loadUserByIdentifier('7');
        $this->database->update('user_auth', ['enabled' => ''], ['id' => 7]);
        $fresh = $this->provider->refreshUser($stored);

        $this->assertFalse($stored->isEqualTo($fresh));
        $this->expectException(DisabledException::class);
        (new AccountUserChecker())->checkPostAuth($fresh);
    }

    public function testRenameOrRealmChangeEndsTheSession(): void
    {
        $stored = $this->provider->loadUserByIdentifier('7');
        $this->database->update('user_auth', ['username' => 'renamed'], ['id' => 7]);
        $this->assertFalse($stored->isEqualTo($this->provider->refreshUser($stored)));

        $this->database->update('user_auth', ['username' => 'operator', 'realm' => 2], ['id' => 7]);
        $this->assertFalse($stored->isEqualTo($this->provider->refreshUser($stored)));
    }

    public function testDisabledGuestKeepsGuestSessionAndRoleOnly(): void
    {
        $this->database->insert('settings', ['name' => 'guest_user', 'value' => 'guest']);
        $stored = $this->provider->loadUserByIdentifier('9');

        $this->assertTrue($stored->guest);
        $this->assertSame([AccountUser::ROLE_GUEST], $stored->getRoles());
        $this->assertTrue($stored->isEqualTo($this->provider->refreshUser($stored)));

        $entry = new PostAuthenticationToken($stored, 'main', $stored->getRoles());
        $entry->setAttribute(AccountUserChecker::GUEST_ENTRY_ATTRIBUTE, true);
        (new AccountUserChecker())->checkPostAuth($stored, $entry);
    }

    public function testDisabledGuestCannotSignInWithItsPassword(): void
    {
        $this->database->insert('settings', ['name' => 'guest_user', 'value' => 'guest']);
        $guest = $this->provider->loadUserByIdentifier('9');

        $this->expectException(DisabledException::class);
        (new AccountUserChecker())->checkPostAuth($guest, new PostAuthenticationToken($guest, 'main', $guest->getRoles()));
    }

    public function testGuestEntryMarkerDoesNotAdmitADisabledOrdinaryAccount(): void
    {
        $this->database->update('user_auth', ['enabled' => ''], ['id' => 7]);
        $user = $this->provider->loadUserByIdentifier('7');
        $token = new PostAuthenticationToken($user, 'main', $user->getRoles());
        $token->setAttribute(AccountUserChecker::GUEST_ENTRY_ATTRIBUTE, true);

        $this->expectException(DisabledException::class);
        (new AccountUserChecker())->checkPostAuth($user, $token);
    }

    public function testPreAuthenticationRevealsNothingBeforeCredentialsAreChecked(): void
    {
        $this->database->update('user_auth', ['locked' => 'on', 'enabled' => ''], ['id' => 7]);

        (new AccountUserChecker())->checkPreAuth($this->provider->loadUserByIdentifier('7'));
        $this->addToAssertionCount(1);
    }

    public function testGuestSettingMayNameTheAccountById(): void
    {
        $this->database->insert('settings', ['name' => 'guest_user', 'value' => '9']);

        $this->assertTrue($this->provider->loadUserByIdentifier('9')->guest);
        $this->assertFalse($this->provider->loadUserByIdentifier('7')->guest);
    }

    public function testDefaultGuestSettingNamesNoAccount(): void
    {
        $this->assertFalse($this->provider->loadUserByIdentifier('9')->guest);
        $this->database->insert('settings', ['name' => 'guest_user', 'value' => '0']);
        $this->assertFalse($this->provider->loadUserByIdentifier('9')->guest);
    }

    public function testGuestSessionEndsWhenTheAccountStopsBeingTheGuest(): void
    {
        $this->database->insert('settings', ['name' => 'guest_user', 'value' => 'guest']);
        $stored = $this->provider->loadUserByIdentifier('9');
        $this->database->update('settings', ['value' => '0'], ['name' => 'guest_user']);

        // The former guest is now a disabled ordinary account.
        $this->assertFalse($stored->isEqualTo($this->provider->refreshUser($stored)));
    }

    public function testRehashKeepsGenerationAndOtherSessions(): void
    {
        $this->mapGeneration(7, str_repeat('c', 64));
        $stored = $this->provider->loadUserByIdentifier('7');
        $newHash = password_hash('secret', PASSWORD_DEFAULT);

        $this->provider->upgradePassword($stored, $newHash);

        $this->assertSame($newHash, $this->storedHash(7));
        $fresh = $this->provider->refreshUser($stored);
        $this->assertSame(str_repeat('c', 64), $fresh->getCredentialGeneration());
        $this->assertTrue($stored->isEqualTo($fresh));
    }

    public function testRehashSkipsNonLocalAccounts(): void
    {
        $stored = $this->provider->loadUserByIdentifier('11');

        $this->provider->upgradePassword($stored, password_hash('secret', PASSWORD_DEFAULT));

        $this->assertSame(md5('secret'), $this->storedHash(11));
    }

    public function testRehashIsANoOpAfterAConcurrentPasswordChange(): void
    {
        $stored = $this->provider->loadUserByIdentifier('7');
        $changed = password_hash('changed', PASSWORD_DEFAULT);
        $this->database->update('user_auth', ['password' => $changed], ['id' => 7]);

        $this->provider->upgradePassword($stored, password_hash('secret', PASSWORD_DEFAULT));

        $this->assertSame($changed, $this->storedHash(7));
    }

    public function testSupportsOnlyAccountUser(): void
    {
        $this->assertTrue($this->provider->supportsClass(AccountUser::class));
        $this->assertFalse($this->provider->supportsClass(InMemoryUser::class));
    }

    private function mapGeneration(int $userId, string $generation): void
    {
        $this->database->executeStatement(
            "REPLACE INTO settings_user (user_id, name, value) VALUES (?, 'auth_credential_generation', ?)",
            [$userId, CredentialGeneration::fromHex($generation)->mappingFor($this->storedHash($userId))],
        );
    }

    private function storedHash(int $userId): string
    {
        $hash = $this->database->fetchOne('SELECT password FROM user_auth WHERE id = ?', [$userId]);
        $this->assertIsString($hash);

        return $hash;
    }
}
