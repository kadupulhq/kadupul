<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Query;

use Kadupul\Graphing\Application\Port\PaletteColorAccess;
use Kadupul\Graphing\Application\Port\PaletteColorStore;
use Kadupul\Graphing\Domain\PaletteColor;

final readonly class FindPaletteColors
{
    public function __construct(private PaletteColorAccess $access, private PaletteColorStore $presets) {}

    /**
     * @param list<int> $ids
     * @return array<PaletteColor>
     */
    public function __invoke(array $ids): array
    {
        $this->access->authorize();
        return $this->presets->findMany($ids);
    }
}
