<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Kadupul\Graphing\Domain\ManagedObjectKind;
use Kadupul\IdentityAccess\Contract\ManagementVisibility;

/** Current management predicates, read on the same connection as the catalog. */
final readonly class ManagementGraphScope
{
    public function __construct(private ManagementVisibility $visibility) {}

    /** @return array{graphs: string, devices: string} */
    public function forActor(int $actorId): array
    {
        return $this->visibility->forActor($actorId);
    }

    /**
     * The one place the per-kind rule is written, for every reader and the
     * voter: the rule get_allowed_management_selection() applies. $alias names
     * the row of the kind's own table; the scope comes from forActor().
     *
     * @param array{graphs: string, devices: string} $scope
     */
    public static function predicate(ManagedObjectKind $kind, string $alias, array $scope): string
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $alias) !== 1) {
            throw new \InvalidArgumentException('Invalid table alias.');
        }

        return match ($kind) {
            ManagedObjectKind::Graph => "($alias.id IN ({$scope['graphs']}) AND ($alias.host_id = 0 OR $alias.host_id IN ({$scope['devices']})))",
            ManagedObjectKind::DataSource => "($alias.host_id = 0 OR $alias.host_id IN ({$scope['devices']}))",
            ManagedObjectKind::DebugDataSource => "($alias.host_id > 0 AND $alias.host_id IN ({$scope['devices']}))",
            ManagedObjectKind::Device => "($alias.id IN ({$scope['devices']}))",
        };
    }
}
