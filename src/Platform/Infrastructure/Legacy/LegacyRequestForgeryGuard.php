<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Application\Port\RequestForgeryProtection;
use Kadupul\Platform\Infrastructure\Symfony\Csrf\CsrfTokenIds;
use Kadupul\Platform\Infrastructure\Symfony\Csrf\SymfonyRequestForgeryProtection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\SameOriginCsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\NativeSessionTokenStorage;

/**
 * The legacy bootstrap's CSRF decision. Native pages do not boot the kernel, so
 * this builds the port with the generator, storage and stateless IDs that
 * config/packages/framework.yaml and config/services.yaml give
 * security.csrf.token_manager; CsrfTokenManagerConfigurationTest keeps them equal.
 */
final class LegacyRequestForgeryGuard
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];

    private static ?RequestForgeryProtection $protection = null;

    public static function protection(): RequestForgeryProtection
    {
        return self::$protection ??= self::create(Request::createFromGlobals());
    }

    public static function create(Request $request): RequestForgeryProtection
    {
        $requests = new RequestStack();
        $requests->push($request);

        return new SymfonyRequestForgeryProtection(new SameOriginCsrfTokenManager(
            $requests,
            null,
            new CsrfTokenManager(new UriSafeTokenGenerator(), new NativeSessionTokenStorage(), $requests),
            CsrfTokenIds::STATELESS,
        ));
    }

    public static function isSafeMethod(mixed $method): bool
    {
        return is_string($method) && in_array(strtoupper($method), self::SAFE_METHODS, true);
    }

    /**
     * The token from the X-CSRF-Token header, else the _csrf_token field, else
     * the deprecated __csrf_magic field. Query parameters are never read.
     *
     * @param array<array-key, mixed> $server
     * @param array<array-key, mixed> $post
     */
    public static function submittedToken(array $server, array $post): ?string
    {
        foreach ([$server['HTTP_X_CSRF_TOKEN'] ?? null, $post[CsrfTokenIds::FIELD] ?? null, $post[CsrfTokenIds::LEGACY_FIELD] ?? null] as $candidate) {
            if ($candidate !== null) {
                return is_string($candidate) && $candidate !== '' ? $candidate : null;
            }
        }

        return null;
    }

    /**
     * Whether a request may reach page code. A safe method always may; any
     * other method needs the session's page token, or, for a login submitted
     * without a signed-in session, the stateless login token.
     *
     * @param array<array-key, mixed> $server
     * @param array<array-key, mixed> $post
     */
    public static function admits(array $server, array $post, bool $signedIn, RequestForgeryProtection $protection): bool
    {
        if (self::isSafeMethod($server['REQUEST_METHOD'] ?? 'GET')) {
            return true;
        }

        $token = self::submittedToken($server, $post);
        if ($token === null) {
            return false;
        }

        if ($protection->isPageTokenValid($token)) {
            return true;
        }

        return !$signedIn && ($post['action'] ?? null) === 'login' && $protection->isLoginTokenValid($token);
    }
}
