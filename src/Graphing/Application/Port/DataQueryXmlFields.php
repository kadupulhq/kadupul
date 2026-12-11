<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

/** The output columns a data query's XML file declares, read the way the poller reads the file. */
interface DataQueryXmlFields
{
    /**
     * @return ?array<string, string> column name => label, or null when the file is missing or outside the resource directory
     * @throws \RuntimeException when the file could not be read
     */
    public function outputs(int $queryId): ?array;
}
