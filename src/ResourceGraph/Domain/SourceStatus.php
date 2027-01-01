<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

final readonly class SourceStatus
{
    public function __construct(
        public string $sourceId,
        public SourcePhase $phase,
        public ?string $lastSuccessTime,
        public ?string $lastFullSyncTime,
        public string $lastAppliedPosition,
        public string $lastError,
        public string $resourcesObserved,
    ) {}
}
