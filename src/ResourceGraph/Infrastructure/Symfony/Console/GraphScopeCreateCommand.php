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

#[AsCommand(name: 'kadupul:graph:scope:create', description: 'Create a Kadupul Graph scope.')]
final readonly class GraphScopeCreateCommand
{
    public function __construct(private AdministerGraph $graph) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('The scope name, unique among its siblings.')]
        string $name = '',
        #[Option('What the scope represents, such as site.')]
        string $kind = '',
        #[Option('The parent scope id (default: the installation root).')]
        string $parent = '',
        #[Option('Repeating a change with the same key returns the first result (default: a new UUID).')]
        ?string $idempotencyKey = null,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
        #[Option('Print one JSON document.')]
        bool $json = false,
    ): int {
        return GraphCommandOutput::run($io, $json, function () use ($name, $kind, $parent, $idempotencyKey, $as): array {
            $key = GraphCommandOutput::key($idempotencyKey);
            $change = $this->graph->createScope(
                $as,
                $key,
                GraphCommandOutput::text($name, '--name'),
                GraphCommandOutput::text($kind, '--kind'),
                $parent === '' ? '' : GraphCommandOutput::scopeId($parent, '--parent'),
            );

            return ['scope' => GraphCommandOutput::scope($change->scope), 'position' => $change->position, 'idempotencyKey' => $key];
        });
    }
}
