<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\GraphCreationPreference;
use Kadupul\Graphing\Domain\GraphValuesRejected;

interface GraphCreationGateway
{
    /**
     * @param array<int, int> $queryPages
     * @return array<string, mixed>
     */
    public function catalog(int $actorId, ?int $hostId, ?int $graphType, string $filter, int $rows, array $queryPages = []): array;

    /**
     * @param list<int> $templateIds
     * @param array<int, array{graph_type_id: int, indexes: list<string>}> $queries
     * @param array<string, string> $overrides
     * @return array{created: int, prompts: list<array{key: string, label: string, kind: string, value: string, choices: array<int|string, string>, max_length: ?int, stored: bool}>}
     *     the prompts are the values the templates leave open; their kind is text, checkbox, choice or credential, and a
     *     credential has no value but says whether the template stores one, which an empty answer keeps;
     *     a {@see GraphValuesRejected} asks again for what a data input refused
     */
    public function create(int $actorId, int $hostId, array $templateIds, array $queries, array $overrides = [], bool $overridesSubmitted = false): array;

    /** @return bool false when the query was not run, because the device is down or disabled */
    public function reloadQuery(int $actorId, int $hostId, int $queryId): bool;

    public function savePreference(int $actorId, GraphCreationPreference $preference): void;
}
