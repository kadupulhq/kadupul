<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Console;

use Kadupul\IdentityAccess\Application\Command\GraphGrantRefused;
use Kadupul\IdentityAccess\Application\Command\ManageGraphGrants;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'kadupul:graph:grant:add', description: 'Allow or deny an account or group a Kadupul Graph scope.')]
final readonly class GraphGrantAddCommand
{
    public function __construct(private ManageGraphGrants $grants) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('The account that gets the grant.')]
        ?string $user = null,
        #[Option('The user group that gets the grant.')]
        ?string $group = null,
        #[Option('The scope id.')]
        string $scope = '',
        #[Option('Deny instead of allow. A deny wins over every allow.')]
        bool $deny = false,
        #[Option('Cover only the scope itself, not its descendants.')]
        bool $noInherit = false,
        #[Option('Accepted as on the other graph commands. Adding a grant twice changes nothing.')]
        ?string $idempotencyKey = null,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
        #[Option('Print one JSON document.')]
        bool $json = false,
    ): int {
        return GraphGrantOutput::run($io, $json, function () use ($user, $group, $scope, $deny, $noInherit, $as): array {
            [$type, $name] = GraphGrantOutput::principal($user, $group) ?? throw new GraphGrantRefused('Use --user or --group.');

            return ['grant' => GraphGrantOutput::grant($this->grants->add($as, $type, $name, $scope, $deny, !$noInherit))];
        }, static fn(SymfonyStyle $io) => $io->success('The grant is stored.'));
    }
}
