<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Contract\Api;

/** The paging arguments of each MCP tool that lists. The tool's input schema is made from the public properties. */
abstract class PageArguments
{
    /**
     * How many to return. 0 means 25. More than 100 means 100.
     *
     * @var int<0, max>|null
     */
    public ?int $pageSize = null;

    /** The nextPageToken of the page before. The filters must be the same. */
    public ?string $pageToken = null;
}
