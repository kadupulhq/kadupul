<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

/**
 * The key file and its rotation. A rotation first adds the next key beside
 * the current one; both decrypt until every secret is re-encrypted, and only
 * then does the next key replace the current one.
 */
interface TwoFactorKeyRing
{
    /** Create the key when none exists; false when one already did. @throws TwoFactorUnavailable */
    public function generate(): bool;

    /** Add the next key unless a rotation is already in progress. @throws TwoFactorUnavailable */
    public function prepareRotation(): void;

    public function rotationInProgress(): bool;

    /** Make the next key the only key. @throws TwoFactorUnavailable */
    public function completeRotation(): void;
}
