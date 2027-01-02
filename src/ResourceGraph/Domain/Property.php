<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

final readonly class Property
{
    /** @param ?PropertyValue $value set only when the state is PRESENT or STALE */
    public function __construct(
        public string $name,
        public Facet $facet,
        public PropertyState $state,
        public ?PropertyValue $value,
        public ?Provenance $provenance,
        public ?string $effectiveTime,
        public ?string $recordTime,
    ) {}
}
