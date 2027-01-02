<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Console;

use Kadupul\ResourceGraph\Application\Command\AdministerGraph;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'kadupul:graph:status', description: 'Show the graph daemon status.')]
final readonly class GraphStatusCommand
{
    public function __construct(private AdministerGraph $graph) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
        #[Option('Print one JSON document.')]
        bool $json = false,
    ): int {
        return GraphCommandOutput::run($io, $json, function () use ($as): array {
            $status = $this->graph->status($as);

            return [
                'ready' => $status->ready,
                'position' => $status->position,
                'daemonVersion' => $status->daemonVersion,
                'contractVersions' => $status->contractVersions,
                'resourceCount' => $status->resourceCount,
                'relationshipCount' => $status->relationshipCount,
                'installationId' => $status->installationId,
                'rootScopeId' => $status->rootScopeId,
                'storeWritable' => $status->storeWritable,
                'storeError' => $status->storeError,
            ];
        });
    }
}
