<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Contract;

/** Asks a data query worker about one query, so get_data_query_array() stays the only reader of data query XML paths. */
interface DataQueryWorker
{
    public const string UNREADABLE = 'The data query XML file could not be read.';

    /**
     * @param string $script a worker in bin/
     * @param string $pattern matches the worker's output, its first group being the JSON answer
     * @throws \RuntimeException unless the worker succeeded and answered with a list of fields
     */
    public function ask(string $script, string $pattern, int $queryId): DataQueryAnswer;
}
