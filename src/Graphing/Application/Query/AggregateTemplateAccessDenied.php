<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Query;

final class AggregateTemplateAccessDenied extends \RuntimeException implements AccessRefusal
{
    public function __construct(public readonly bool $unauthenticated)
    {
        parent::__construct($unauthenticated ? 'Authentication required.' : 'Aggregate template permission required.');
    }
}
