<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

/** A stored scope grant of one account or group. */
final readonly class GraphGrant
{
    public function __construct(
        public GraphPrincipalType $principalType,
        public int $principalId,
        public string $scopeId,
        public bool $deny,
        public bool $inherit,
        /** The account or group name, or null when it no longer exists. */
        public ?string $principalName = null,
    ) {}
}
