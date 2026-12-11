<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

/** The RRD Cleaner filters each account last used, which rrdcleaner.php kept in its session. */
interface RrdCleanerPreferences
{
    /** @return array<string, string>|null */
    public function load(int $actorId): ?array;

    /** @param array<string, string> $filters */
    public function save(int $actorId, array $filters): void;
}
