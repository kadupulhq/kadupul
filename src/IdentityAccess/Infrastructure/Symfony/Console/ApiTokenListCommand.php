<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Console;

use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Application\Command\UserManagementDenied;
use Kadupul\IdentityAccess\Application\Query\ListApiTokens;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiToken;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'kadupul:user:api-token-list', description: 'List the API tokens of an account that are not revoked.')]
final readonly class ApiTokenListCommand
{
    public function __construct(private UserCommandAccess $access, private ListApiTokens $tokens) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The account ID.')]
        int $userId,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
    ): int {
        if ($userId < 1) {
            $io->error('The account ID must be a positive integer.');

            return Command::INVALID;
        }
        try {
            $this->access->select('user.api-token.list', false, $as, true);
            $tokens = ($this->tokens)($userId);
        } catch (UserManagementDenied) {
            $io->error('User management access denied.');

            return Command::FAILURE;
        } catch (\Throwable) {
            $io->error('The tokens could not be read.');

            return Command::FAILURE;
        }
        $io->table(['ID', 'Name', 'Created', 'Expires', 'Last used'], array_map(static fn(ApiToken $token): array => [
            $token->id,
            OutputFormatter::escape($token->name),
            gmdate(\DATE_ATOM, $token->created),
            gmdate(\DATE_ATOM, $token->expires),
            $token->lastUsed === null ? 'never' : gmdate(\DATE_ATOM, $token->lastUsed),
        ], $tokens));

        return Command::SUCCESS;
    }
}
