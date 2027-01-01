<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Console;

use Kadupul\IdentityAccess\Application\Command\ManageGraphGrants;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'kadupul:graph:grant:list', description: 'List Kadupul Graph scope grants.')]
final readonly class GraphGrantListCommand
{
    public function __construct(private ManageGraphGrants $grants) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only the grants of this account.')]
        ?string $user = null,
        #[Option('Only the grants of this user group.')]
        ?string $group = null,
        #[Option('Only the grants on this scope id.')]
        ?string $scope = null,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
        #[Option('Print one JSON document.')]
        bool $json = false,
    ): int {
        return GraphGrantOutput::run($io, $json, function () use ($user, $group, $scope, $as): array {
            [$type, $name] = GraphGrantOutput::principal($user, $group) ?? [null, null];

            return ['grants' => array_map(GraphGrantOutput::grant(...), $this->grants->list($as, $type, $name, $scope))];
        }, static function (SymfonyStyle $io, array $document): void {
            $rows = [];
            foreach (is_array($document['grants']) ? $document['grants'] : [] as $grant) {
                if (is_array($grant)) {
                    $rows[] = [$grant['principalType'], $grant['principalName'] ?? '(removed)', $grant['scope'], $grant['effect'], $grant['inherit'] === true ? 'yes' : 'no'];
                }
            }
            $io->table(['Type', 'Name', 'Scope', 'Effect', 'Inherit'], $rows);
        });
    }
}
