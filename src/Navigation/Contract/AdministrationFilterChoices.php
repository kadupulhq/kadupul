<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;

/** Implemented by a catalog whose screen offers a filter chosen from stored records. */
interface AdministrationFilterChoices
{
    /** @return array<string, array<string, string>> filter name => value => label, for the screens this catalog serves */
    public function choices(ListScreen $screen, ListFilters $filters): array;
}
