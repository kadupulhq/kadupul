<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

final class DataSourceRejected extends \DomainException implements EditRefusal
{
    /** @param array<string, string|int> $parameters */
    public function __construct(
        string $message,
        public readonly ?string $field = null,
        public readonly array $parameters = [],
    ) {
        parent::__construct($message);
    }
}
