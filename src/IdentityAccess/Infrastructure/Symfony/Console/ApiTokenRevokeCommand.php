<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Console;

use Kadupul\IdentityAccess\Application\Command\RevokeApiToken;
use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Application\Command\UserManagementDenied;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'kadupul:user:api-token-revoke', description: 'Revoke an API token of an account.')]
final readonly class ApiTokenRevokeCommand
{
    public function __construct(private UserCommandAccess $access, private RevokeApiToken $revoke) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The account ID.')]
        int $userId,
        #[Argument('The token ID that kadupul:user:api-token-list shows.')]
        int $tokenId,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
    ): int {
        if ($userId < 1 || $tokenId < 1) {
            $io->error('The account ID and the token ID must be positive integers.');

            return Command::INVALID;
        }
        try {
            $actor = $this->access->select('user.api-token.revoke', false, $as, true)->actor;
            $revoked = ($this->revoke)($userId, $tokenId, $actor->id);
        } catch (UserManagementDenied) {
            $io->error('User management access denied.');

            return Command::FAILURE;
        } catch (\Throwable) {
            $io->error('The outcome is uncertain. List the tokens of the account to check.');

            return Command::FAILURE;
        }
        if (!$revoked) {
            $io->error('The account has no such token, or it is already revoked.');

            return Command::FAILURE;
        }
        $io->success(sprintf('Token %d is revoked.', $tokenId));

        return Command::SUCCESS;
    }
}
