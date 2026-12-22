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
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;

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
        $tokens = $this->session->read()['_csrf'] ?? null;
        $storage = new SessionSnapshotTokens(is_array($tokens) ? $tokens : []);
        $manager = new CsrfTokenManager(new UriSafeTokenGenerator(), $storage, $https ? 'https-' : '');

        return $manager->isTokenValid(new CsrfToken(self::PAGE_CSRF_ID, $token));
    }
}
