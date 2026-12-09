<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

/** Applies a data source check's recorded rrdtool tune recommendations to its RRDfile. */
interface DataSourceRepairer
{
    /**
     * @return bool true when every recommended command succeeded
     * @throws \RuntimeException when the outcome is unknown
     */
    public function repair(int $dataSourceId): bool;
}
