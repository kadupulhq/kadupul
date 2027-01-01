<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

final readonly class Alias
{
    public function __construct(
        public string $provider,
        public string $authority,
        public string $scopeId,
        public string $resourceType,
        public string $kind,
        public string $value,
        public string $incarnation,
        public ?string $validFrom,
        public ?string $validTo,
        public ?string $recordTime,
    ) {}
}
