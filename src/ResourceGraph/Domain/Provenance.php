<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

final readonly class Provenance
{
    public function __construct(public string $sourceId, public string $observationId, public string $schemaPath, public ?string $sourceTime) {}
}
