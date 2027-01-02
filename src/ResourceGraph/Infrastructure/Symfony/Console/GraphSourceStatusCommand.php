<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Console;

use Kadupul\ResourceGraph\Application\Command\AdministerGraph;
use Kadupul\ResourceGraph\Domain\AdvertisedModel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'kadupul:graph:source:status', description: 'Show what a Kadupul Graph source has delivered.')]
final readonly class GraphSourceStatusCommand
{
    public function __construct(private AdministerGraph $graph) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The source name or id.')]
        string $name,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
        #[Option('Print one JSON document.')]
        bool $json = false,
    ): int {
        return GraphCommandOutput::run($io, $json, function () use ($name, $as): array {
            $status = $this->graph->sourceStatus($as, GraphCommandOutput::text($name, 'The source'));

            return [
                'sourceId' => $status->sourceId,
                'phase' => $status->phase->value,
                'lastSuccessTime' => $status->lastSuccessTime,
                'lastFullSyncTime' => $status->lastFullSyncTime,
                'lastAppliedPosition' => $status->lastAppliedPosition,
                'lastError' => $status->lastError,
                'resourcesObserved' => $status->resourcesObserved,
                'unmodeledProperties' => $status->unmodeledProperties,
                'lastRefusal' => $status->lastRefusal,
                'advertisedModels' => array_map(static fn(AdvertisedModel $model): array => [
                    'name' => $model->name,
                    'organization' => $model->organization,
                    'version' => $model->version,
                ], $status->advertisedModels),
                'advertisedTime' => $status->advertisedTime,
            ];
        });
    }
}
