<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Application\Port;

use Kadupul\Navigation\Contract\Administration\ListScreen;

/** The signed-in user's remembered filters for an administration list that keeps them. */
interface ListPreferences
{
    /**
     * The remembered filters, or null when none are stored or they no longer validate.
     *
     * @return array<string, string>|null
     */
    public function load(ListScreen $screen): ?array;

    /**
     * Remembers the filters after rechecking access inside the write; an empty array forgets them. Only the primary collector writes.
     *
     * @param array<string, string> $filters
     * @throws \InvalidArgumentException when a key or value is not allowed
     * @throws \Kadupul\Navigation\Application\Query\AdministrationListDenied when the user may no longer view the list
     */
    public function save(ListScreen $screen, array $filters): void;
}
