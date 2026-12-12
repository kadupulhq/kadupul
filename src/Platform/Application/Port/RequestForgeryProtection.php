<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

/**
 * Issues and checks the anti-forgery tokens that legacy page submissions and
 * the login form carry. docs/migrations/csrf-symfony.md names the token IDs.
 */
interface RequestForgeryProtection
{
    /** The session-bound token that every legacy page renders once. */
    public function pageToken(): string;

    public function isPageTokenValid(string $token): bool;

    /** Drop the page token so that the next pageToken() issues a new one. */
    public function resetPageToken(): void;

    /** The login form's token, which needs no stored session. */
    public function loginToken(): string;

    /** Valid only together with same-origin evidence from the browser. */
    public function isLoginTokenValid(string $token): bool;
}
