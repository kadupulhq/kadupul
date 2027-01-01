<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

use Kadupul\IdentityAccess\Domain\GraphGrant;
use Kadupul\IdentityAccess\Domain\GraphPrincipalType;

interface GraphGrantStore
{
    /**
     * The ids that the name picks out. Account names repeat across login
     * realms, so a caller must require exactly one.
     *
     * @return list<int>
     */
    public function principalIds(GraphPrincipalType $type, string $name): array;

    /** Adds the grant, or changes its inherit flag, and advances the permission generation of every account it reaches. */
    public function add(GraphGrant $grant, int $createdBy, int $created): void;

    /**
     * Removes matching grants and advances the same generations.
     *
     * @param ?bool $inherit only a grant with this inherit flag, or either when null
     * @return int how many grants were removed
     */
    public function remove(GraphPrincipalType $type, int $principalId, string $scopeId, bool $deny, ?bool $inherit): int;

    /** @return list<GraphGrant> */
    public function list(?GraphPrincipalType $type, ?int $principalId, ?string $scopeId): array;

    /**
     * The account's own grants plus those of its enabled groups, each once, in
     * a stable order, with the account's permission generation. Null when the
     * account does not exist or is not enabled.
     *
     * @return ?array{generation: string, grants: list<array{scope: string, deny: bool, inherit: bool}>}
     */
    public function effective(int $userId): ?array;
}
