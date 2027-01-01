<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

final readonly class DaemonStatus
{
    /** @param list<string> $contractVersions */
    public function __construct(
        public array $contractVersions,
        public string $daemonVersion,
        public string $position,
        public bool $ready,
        public string $resourceCount,
        public string $relationshipCount,
        public string $installationId,
        public string $rootScopeId,
        public bool $storeWritable,
        public string $storeError,
    ) {}
}
