<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;

/**
 * The CSRF tokens in a snapshot of the shared session, to check one against. The
 * session is closed by then, so a token that is written here would be lost.
 */
#[Exclude]
final readonly class SessionSnapshotTokens implements TokenStorageInterface
{
    /** @param array<mixed> $tokens the _csrf entry of the session */
    public function __construct(private array $tokens) {}

    #[\Override]
    public function getToken(string $tokenId): string
    {
        $token = $this->tokens[$tokenId] ?? null;

        return is_string($token) && $token !== '' ? $token : throw new TokenNotFoundException();
    }

    #[\Override]
    public function hasToken(string $tokenId): bool
    {
        return is_string($this->tokens[$tokenId] ?? null) && $this->tokens[$tokenId] !== '';
    }

    #[\Override]
    public function setToken(string $tokenId, #[\SensitiveParameter] string $token): void
    {
        throw new \LogicException('A session snapshot is read-only.');
    }

    #[\Override]
    public function removeToken(string $tokenId): ?string
    {
        throw new \LogicException('A session snapshot is read-only.');
    }
}
