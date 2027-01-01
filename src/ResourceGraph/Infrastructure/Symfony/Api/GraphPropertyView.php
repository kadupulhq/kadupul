<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\ApiProperty;
use Kadupul\ResourceGraph\Domain\Facet;
use Kadupul\ResourceGraph\Domain\PropertyState;
use Kadupul\ResourceGraph\Domain\ValueType;

/** One property. The state says why there is or is not a value; value is null unless it is PRESENT or STALE. */
final readonly class GraphPropertyView
{
    public function __construct(
        public string $name,
        public Facet $facet,
        public PropertyState $state,
        /** A uint64, int, decimal, time, bytes or enum value is a string; a list is of {valueType, value}. */
        #[ApiProperty(schema: ['type' => ['string', 'number', 'boolean', 'array', 'null']])]
        public mixed $value,
        public ?ValueType $valueType,
        public ?string $effectiveTime,
        public ?string $recordTime,
        public ?GraphProvenanceView $provenance,
    ) {}
}
