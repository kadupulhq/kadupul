<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Query;

/** The account, its realms or a selected data source were refused at the write. */
final class DataSourceDebugAccessDenied extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Access denied.');
    }
}
