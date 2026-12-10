<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;

/** Lists the RRD files in the RRA directory, or on the RRDtool proxy when one stores them. Read only. */
interface RrdFileInventory
{
    /**
     * @return iterable<RrdFileRecord>
     * @throws \RuntimeException when the listing cannot be read completely
     */
    public function files(): iterable;
}
