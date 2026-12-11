<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A snapshot of one user_auth row, as Symfony Security sees it.
 *
 * The identifier is the numeric id because a username is unique only within an
 * account realm. Equality decides whether a session survives a refresh, so it
 * carries the same rules as the legacy per-request eligibility check: a locked
 * account, a disabled account other than the guest, or a changed credential
 * generation ends the session (ADR 0015, decision 3).
 */
#[Exclude]
final class AccountUser implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    public const string ROLE_USER = 'ROLE_USER';
    public const string ROLE_GUEST = 'ROLE_GUEST';

    public function __construct(
        public readonly int $id,
        public readonly string $username,
        public readonly int $accountRealm,
        #[\SensitiveParameter]
        private string $passwordHash,
        public readonly bool $enabled,
        public readonly bool $locked,
        public readonly bool $guest,
        private readonly CredentialGeneration $credentialGeneration,
    ) {
        if ($id < 1) {
            throw new \InvalidArgumentException('User id must be positive.');
        }
    }

    #[\Override]
    public function getUserIdentifier(): string
    {
        return (string) $this->id;
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function getRoles(): array
    {
        // The guest is an authenticated identity with a real row, but it never
        // holds ROLE_USER, so routes must opt in to guest access explicitly.
        return [$this->guest ? self::ROLE_GUEST : self::ROLE_USER];
    }

    #[\Override]
    public function getPassword(): ?string
    {
        return $this->passwordHash === '' ? null : $this->passwordHash;
    }

    /**
     * Read by the RememberMe signature (signature_properties) and by equality.
     */
    public function getCredentialGeneration(): string
    {
        return $this->credentialGeneration->toHex();
    }

    public function isEligible(): bool
    {
        return !$this->locked && ($this->enabled || $this->guest);
    }

    public function actor(): Actor
    {
        return new Actor($this->id, $this->username);
    }

    #[\Override]
    public function isEqualTo(UserInterface $user): bool
    {
        // $this is the snapshot stored with the token; $user is the fresh row.
        return $user instanceof self
            && $user->id === $this->id
            && $user->username === $this->username
            && $user->accountRealm === $this->accountRealm
            && $user->guest === $this->guest
            && $user->isEligible()
            && $this->credentialGeneration->matches($user->credentialGeneration);
    }

    /**
     * The password hash never enters the session. Equality relies on the
     * credential generation, which already changes with the stored hash.
     *
     * @return array<string, bool|int|string>
     */
    public function __serialize(): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'accountRealm' => $this->accountRealm,
            'enabled' => $this->enabled,
            'locked' => $this->locked,
            'guest' => $this->guest,
            'credentialGeneration' => $this->credentialGeneration->toHex(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $id = $data['id'] ?? null;
        $username = $data['username'] ?? null;
        $realm = $data['accountRealm'] ?? null;
        $generation = $data['credentialGeneration'] ?? null;
        if (!is_int($id) || $id < 1 || !is_string($username) || !is_int($realm) || !is_string($generation)) {
            throw new \UnexpectedValueException('Malformed serialized account.');
        }

        $this->id = $id;
        $this->username = $username;
        $this->accountRealm = $realm;
        $this->passwordHash = '';
        $this->enabled = ($data['enabled'] ?? false) === true;
        $this->locked = ($data['locked'] ?? true) !== false;
        $this->guest = ($data['guest'] ?? false) === true;
        $this->credentialGeneration = CredentialGeneration::fromHex($generation);
    }

    #[\Deprecated]
    #[\Override]
    public function eraseCredentials(): void {}
}
