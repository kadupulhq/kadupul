<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

/**
 * Whether the session and remember-me cookies carry the Secure flag.
 *
 * Every place that sets such a cookie asks here, so the legacy pages and the
 * Symfony authentication code agree. The container image states its policy in
 * KADUPUL_SESSION_COOKIE_SECURE (see docker/entrypoint.sh): "1" forces the
 * flag, so it holds even behind a proxy that ends TLS and hands PHP a plain
 * request. Any other value, or no value as in a source install, leaves the
 * decision to the request itself.
 */
final class SessionCookieSecurity
{
    public const VARIABLE = 'KADUPUL_SESSION_COOKIE_SECURE';

    /** @param bool $requestIsHttps whether this request arrived over HTTPS */
    public static function isSecure(bool $requestIsHttps): bool
    {
        return \getenv(self::VARIABLE) === '1' || $requestIsHttps;
    }

    /** @param array<string, mixed> $server the request's server variables, normally $_SERVER */
    public static function forServer(array $server): bool
    {
        $https = $server['HTTPS'] ?? '';

        // The cast matches the legacy !empty() test for a value that is set: "", "0" and null are not HTTPS.
        return self::isSecure((bool) $https && $https !== 'off');
    }
}
