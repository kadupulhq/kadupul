<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/**
 * The authority one graph read runs under. Only IdentityAccess builds it; a
 * caller passes it on and never adds to it. An empty grant list sees nothing.
 */
final readonly class GraphAccessGrants
{
    /**
     * @param string $principal audit label such as "user:12"
     * @param list<GraphScopeGrant> $grants
     * @param int<1, max> $policyVersion changes whenever the effective grants do
     */
    public function __construct(public string $principal, public array $grants, public int $policyVersion) {}
}
