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

#[AsCommand(name: 'kadupul:graph:scope:list', description: 'List every Kadupul Graph scope.')]
final readonly class GraphScopeListCommand
{
    public function __construct(private AdministerGraph $graph) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
        #[Option('Print one JSON document.')]
        bool $json = false,
    ): int {
        return GraphCommandOutput::run($io, $json, fn(): array => ['scopes' => array_map(GraphCommandOutput::scope(...), $this->graph->scopes($as))]);
    }
}
