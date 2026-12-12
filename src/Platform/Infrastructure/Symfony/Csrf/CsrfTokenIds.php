<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Csrf;

/**
 * Token IDs, field names and the header that docs/migrations/csrf-symfony.md
 * defines. Add an ID here and to that table before a form uses it.
 */
final class CsrfTokenIds
{
    /** Session-bound; every legacy page submission and same-origin AJAX request. */
    public const string PAGE = 'kadupul_page';

    /** Stateless with same-origin evidence; the login form. */
    public const string AUTHENTICATE = 'authenticate';

    /** Stateless with same-origin evidence; Symfony logout. */
    public const string LOGOUT = 'logout';

    /** Session-bound; password change and forced change. */
    public const string PASSWORD_CHANGE = 'password_change';

    /** Session-bound; the second-factor form. */
    public const string TWO_FACTOR = 'two_factor';

    /** IDs that framework.csrf_protection.stateless_token_ids must list. */
    public const array STATELESS = [self::AUTHENTICATE, self::LOGOUT];

    public const string FIELD = '_csrf_token';

    /** Deprecated csrf-magic field name, still read for third-party plugins. */
    public const string LEGACY_FIELD = '__csrf_magic';

    public const string HEADER = 'X-CSRF-Token';
}
