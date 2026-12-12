<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

interface RecoveryCodeHasher
{
    public function hash(#[\SensitiveParameter] string $normalizedCode): string;

    public function verify(#[\SensitiveParameter] string $normalizedCode, string $hash): bool;
}
