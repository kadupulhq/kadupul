<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Application\Port\PageTokenVerifier;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;

/** Checks a page token against a snapshot of the shared session, which it never leaves open. */
#[AsAlias(PageTokenVerifier::class)]
final readonly class SharedSessionPageTokens implements PageTokenVerifier
{
    private const string PAGE_CSRF_ID = 'kadupul_page';

    public function __construct(private SharedSession $session) {}

    #[\Override]
    public function isValid(string $token, bool $https): bool
    {
        if ($token === '') {
            return false;
        }
        $snapshot = $this->session->read();
        $rawBag = is_array($snapshot['_csrf'] ?? null) ? $snapshot['_csrf'] : [];
        $tokens = [];
        foreach ($rawBag as $key => $val) {
            if (is_string($key) && is_string($val) && $val !== '') {
                $tokens[$key] = $val;
            }
        }
        if ($tokens === []) {
            return false;
        }

        $storage = new class ($tokens) implements TokenStorageInterface {
            /** @param array<string, string> $tokens */
            public function __construct(private array $tokens) {}

            #[\Override]
            public function getToken(string $tokenId): string
            {
                if (!isset($this->tokens[$tokenId])) {
                    throw new TokenNotFoundException();
                }

                return $this->tokens[$tokenId];
            }

            #[\Override]
            public function setToken(string $tokenId, #[\SensitiveParameter] string $token): void
            {
                $this->tokens[$tokenId] = $token;
            }

            #[\Override]
            public function removeToken(string $tokenId): ?string
            {
                $removed = $this->tokens[$tokenId] ?? null;
                unset($this->tokens[$tokenId]);

                return $removed;
            }

            #[\Override]
            public function hasToken(string $tokenId): bool
            {
                return isset($this->tokens[$tokenId]);
            }
        };

        $manager = new CsrfTokenManager(new UriSafeTokenGenerator(), $storage, $https ? 'https-' : '');

        return $manager->isTokenValid(new CsrfToken(self::PAGE_CSRF_ID, $token));
    }
}
