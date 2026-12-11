<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Application\ReadModel\TechnicalSupportExtensions;
use Kadupul\Platform\Application\ReadModel\UtilityPage;

/** The System Utilities parts that trusted plugins still shape through their hooks. */
interface UtilityExtensions
{
    /**
     * utilities.php for an action no core workflow owns, '' included: the
     * utilities_action hook, then, when it returns a false value, the menu
     * after utilities_array with the output of utilities_list.
     *
     * @throws RrdCheckAccessDenied when the realm check inside the worker refuses
     * @throws \RuntimeException when the outcome cannot be confirmed
     */
    public function page(int $actorId, string $action): UtilityPage;

    /**
     * The utilities_tab output for a Technical Support tab, and for the
     * summary tab the custom_version_info rows.
     *
     * @throws RrdCheckAccessDenied
     * @throws \RuntimeException
     */
    public function technicalSupport(int $actorId, string $tab): TechnicalSupportExtensions;

    /**
     * The device autocomplete utilities.php answered for ajax_hosts.
     *
     * @return list<array{label: string, value: string, id: int|string}>
     * @throws RrdCheckAccessDenied
     * @throws \RuntimeException
     */
    public function deviceSuggestions(int $actorId, string $term, bool $includeAny): array;
}
