<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Query;

use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Port\UtilityExtensions;
use Kadupul\Platform\Application\ReadModel\TechnicalSupportExtensions;
use Kadupul\Platform\Application\ReadModel\UtilityPage;

/** System Utilities reads. Each authorizes the console account and realm 15 before anything is read. */
final readonly class ViewUtilities
{
    public function __construct(private RrdCheckAccess $access, private UtilityExtensions $extensions) {}

    /** @throws RrdCheckAccessDenied */
    public function page(string $action = ''): UtilityPage
    {
        return $this->extensions->page($this->access->authorize()->id, $action);
    }

    /** @throws RrdCheckAccessDenied */
    public function technicalSupport(string $tab): TechnicalSupportExtensions
    {
        return $this->extensions->technicalSupport($this->access->authorize()->id, $tab);
    }

    /**
     * @return list<array{label: string, value: string, id: int|string}>
     * @throws RrdCheckAccessDenied
     * @throws \InvalidArgumentException for a term the device search does not accept
     */
    public function deviceSuggestions(string $term, bool $includeAny): array
    {
        $actor = $this->access->authorize();
        if (strlen($term) > 255 || preg_match('/[\x00-\x1f\x7f]/', $term) === 1) {
            throw new \InvalidArgumentException('Invalid device search.');
        }

        return $this->extensions->deviceSuggestions($actor->id, $term, $includeAny);
    }
}
