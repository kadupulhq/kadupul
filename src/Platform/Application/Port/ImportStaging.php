<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Domain\TemplateExchange\ImportKind;

/**
 * Holds an uploaded file between its preview and the confirmed import. A
 * staged file belongs to the account that uploaded it; another account's
 * token finds nothing.
 */
interface ImportStaging
{
    public const int LIFETIME_SECONDS = 3600;

    /** Copies the bytes into private storage and returns the token naming them. */
    public function stage(int $actorId, ImportKind $kind, string $bytes): string;

    /** The staged file's path, or null for an unknown, expired, or foreign token. */
    public function path(int $actorId, ImportKind $kind, string $token): ?string;

    public function discard(int $actorId, ImportKind $kind, string $token): void;
}
