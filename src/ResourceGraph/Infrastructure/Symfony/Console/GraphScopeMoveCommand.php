<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Console;

use Kadupul\ResourceGraph\Application\Command\AdministerGraph;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'kadupul:graph:scope:move', description: 'Move a Kadupul Graph scope under another parent.')]
final readonly class GraphScopeMoveCommand
{
    public function __construct(private AdministerGraph $graph) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The scope id.')]
        string $scope,
        #[Option('The new parent scope id; empty for the installation root.')]
        ?string $parent = null,
        #[Option('The revision you read (default: the current one). Give it to repeat a change exactly.')]
        ?string $expectedRevision = null,
        #[Option('Repeating a change with the same key returns the first result (default: a new UUID).')]
        ?string $idempotencyKey = null,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
        #[Option('Print one JSON document.')]
        bool $json = false,
    ): int {
        return GraphCommandOutput::run($io, $json, function () use ($scope, $parent, $expectedRevision, $idempotencyKey, $as): array {
            $key = GraphCommandOutput::key($idempotencyKey);
            $parent ??= throw new \InvalidArgumentException('--parent is required.');
            $change = $this->graph->moveScope(
                $as,
                $key,
                GraphCommandOutput::scopeId($scope, 'The scope'),
                $parent === '' ? '' : GraphCommandOutput::scopeId($parent, '--parent'),
                $expectedRevision,
            );

            return ['scope' => GraphCommandOutput::scope($change->scope), 'position' => $change->position, 'idempotencyKey' => $key];
        });
    }
}
