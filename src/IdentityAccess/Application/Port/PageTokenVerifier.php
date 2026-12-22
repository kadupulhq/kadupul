<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

/** Checks the token that include/csrf.js and kadupul_csrf_token() give the forms of legacy pages and plugins. */
interface PageTokenVerifier
{
    public function isValid(string $token, bool $https): bool;
}
