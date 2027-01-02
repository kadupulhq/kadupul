<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Console;

use Kadupul\ResourceGraph\Application\Command\AdministerGraph;
use Kadupul\ResourceGraph\Domain\SourceDefinition;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'kadupul:graph:source:upsert', description: 'Create or update a Kadupul Graph source.')]
final readonly class GraphSourceUpsertCommand
{
    public function __construct(private AdministerGraph $graph) {}

    /** @param array<mixed> $setting */
    public function __invoke(
        SymfonyStyle $io,
        #[Option('The source name, unique in the installation.')]
        string $name = '',
        #[Option('The connector kind, such as gnmi.')]
        string $connector = '',
        #[Option('The scope id observations are filed under.')]
        string $scope = '',
        #[Option('Where to connect. Never a credential.')]
        string $endpoint = '',
        #[Option('A reference the daemon resolves, such as file:gnmi/sw1.')]
        string $credentialRef = '',
        #[Option('A connector setting as key=value; repeat for more.')]
        array $setting = [],
        #[Option('Store the source without collecting from it.')]
        bool $disabled = false,
        #[Option('Repeating a change with the same key returns the first result (default: a new UUID).')]
        ?string $idempotencyKey = null,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
        #[Option('Print one JSON document.')]
        bool $json = false,
    ): int {
        return GraphCommandOutput::run($io, $json, function () use ($name, $connector, $scope, $endpoint, $credentialRef, $setting, $disabled, $idempotencyKey, $as): array {
            $key = GraphCommandOutput::key($idempotencyKey);
            $settings = [];
            foreach ($setting as $pair) {
                if (!is_string($pair) || preg_match('/\A([A-Za-z][A-Za-z0-9_.-]{0,63})=(.*)\z/s', $pair, $part) !== 1 || !mb_check_encoding($part[2], 'UTF-8') || isset($settings[$part[1]])) {
                    throw new \InvalidArgumentException('--setting must be key=value, each key once.');
                }
                $settings[$part[1]] = $part[2];
            }
            $change = $this->graph->upsertSource($as, $key, new SourceDefinition(
                GraphCommandOutput::text($name, '--name'),
                GraphCommandOutput::text($connector, '--connector'),
                GraphCommandOutput::scopeId($scope, '--scope'),
                GraphCommandOutput::text($endpoint, '--endpoint'),
                GraphCommandOutput::text($credentialRef, '--credential-ref'),
                $settings,
                !$disabled,
            ));

            return ['source' => GraphCommandOutput::source($change->source), 'position' => $change->position, 'idempotencyKey' => $key];
        });
    }
}
