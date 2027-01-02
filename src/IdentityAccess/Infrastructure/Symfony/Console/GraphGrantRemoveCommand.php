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

#[AsCommand(name: 'kadupul:graph:grant:remove', description: 'Remove a Kadupul Graph scope grant.')]
final readonly class GraphGrantRemoveCommand
{
    public function __construct(private ManageGraphGrants $grants) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('The account whose grant is removed.')]
        ?string $user = null,
        #[Option('The user group whose grant is removed.')]
        ?string $group = null,
        #[Option('The scope id.')]
        string $scope = '',
        #[Option('Remove the deny grant instead of the allow grant.')]
        bool $deny = false,
        #[Option('Remove only a grant that does not cover descendants.')]
        bool $noInherit = false,
        #[Option('Accepted as on the other graph commands. Removing a grant twice changes nothing.')]
        ?string $idempotencyKey = null,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
        #[Option('Print one JSON document.')]
        bool $json = false,
    ): int {
        return GraphGrantOutput::run($io, $json, function () use ($user, $group, $scope, $deny, $noInherit, $as): array {
            [$type, $name] = GraphGrantOutput::principal($user, $group) ?? throw new GraphGrantRefused('Use --user or --group.');

            return ['removed' => $this->grants->remove($as, $type, $name, $scope, $deny, $noInherit ? false : null)];
        }, static fn(SymfonyStyle $io, array $document) => $io->success(sprintf('Removed %d grant(s).', is_int($document['removed']) ? $document['removed'] : 0)));
    }
}
