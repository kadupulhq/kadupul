<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

/** A data source of the graph template was left unmapped; the message names it. */
final class DataQueryMappingRequired extends \InvalidArgumentException
{
    public function __construct(string $message, public readonly string $dataSource)
    {
        parent::__construct($message);
    }
}
