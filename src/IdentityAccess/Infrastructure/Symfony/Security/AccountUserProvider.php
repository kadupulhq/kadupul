<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Loads AccountUser snapshots from user_auth by numeric id.
 *
 * Login authenticators resolve a username and realm themselves and pass the id
 * here. Refresh reloads the row on every request so that equality can end a
 * revoked, locked or disabled session.
 *
 * @implements UserProviderInterface<AccountUser>
 */
final readonly class AccountUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    /** user_auth.id is INT UNSIGNED; reject anything a resolver could read loosely. */
    private const string IDENTIFIER_PATTERN = '/\A[1-9][0-9]{0,9}\z/D';
    private const int MAX_ID = 4294967295;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.main_connection')]
        private Connection $database,
        private PasswordCredentialStore $credentials,
    ) {}

    #[\Override]
    public function loadUserByIdentifier(string $identifier): AccountUser
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $identifier) !== 1 || (int) $identifier > self::MAX_ID) {
            throw self::notFound($identifier);
        }

        $id = (int) $identifier;
        $row = $this->database->fetchAssociative(
            "SELECT ua.id, ua.username, ua.realm, ua.password, ua.enabled, ua.locked, su.value AS generation_mapping
            FROM user_auth AS ua
            LEFT JOIN settings_user AS su
                ON su.user_id = ua.id
                AND su.name = 'auth_credential_generation'
            WHERE ua.id = ?",
            [$id],
        );
        if ($row === false) {
            throw self::notFound($identifier);
        }

        $username = $row['username'] ?? null;
        $password = $row['password'] ?? null;
        $mapping = $row['generation_mapping'] ?? null;
        if (!is_string($username) || !is_string($password)) {
            throw self::notFound($identifier);
        }

        return new AccountUser(
            $id,
            $username,
            self::integer($row['realm'] ?? null),
            $password,
            ($row['enabled'] ?? '') === 'on',
            ($row['locked'] ?? '') === 'on',
            $this->guestAccountId() === $id,
            CredentialGeneration::resolveFromMapping($password, is_string($mapping) ? $mapping : null),
        );
    }

    #[\Override]
    public function refreshUser(UserInterface $user): AccountUser
    {
        if (!$user instanceof AccountUser) {
            throw new UnsupportedUserException(sprintf('Unsupported user class "%s".', $user::class));
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    #[\Override]
    public function supportsClass(string $class): bool
    {
        return $class === AccountUser::class;
    }

    /**
     * Only local accounts are rehashed, as the legacy login did. The store
     * keeps the credential generation, so a rehash never ends other sessions;
     * a concurrent password change makes it a no-op.
     */
    #[\Override]
    public function upgradePassword(
        PasswordAuthenticatedUserInterface $user,
        #[\SensitiveParameter]
        string $newHashedPassword,
    ): void {
        $current = $user->getPassword();
        if (!$user instanceof AccountUser || $user->accountRealm !== 0 || $current === null) {
            return;
        }

        $this->credentials->updatePasswordPreservingSessions($user->id, $current, $newHashedPassword);
    }

    /**
     * Mirrors get_guest_account(): the guest_user setting names the account by
     * username or by id, and "0" (the default) names none.
     */
    private function guestAccountId(): int
    {
        $setting = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'guest_user'");
        $value = is_string($setting) ? $setting : '0';
        $guest = $this->database->fetchOne(
            'SELECT id FROM user_auth WHERE username = ? OR id = ? ORDER BY id LIMIT 1',
            [$value, $value],
        );

        return self::integer($guest);
    }

    private static function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/\A-?[0-9]+\z/D', $value) === 1 ? (int) $value : 0;
    }

    private static function notFound(string $identifier): UserNotFoundException
    {
        $error = new UserNotFoundException('Account not found.');
        $error->setUserIdentifier($identifier);

        return $error;
    }
}
