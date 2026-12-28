<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Console;

use Kadupul\IdentityAccess\Application\Command\ApiTokenRefusal;
use Kadupul\IdentityAccess\Application\Command\ApiTokenRefused;
use Kadupul\IdentityAccess\Application\Command\IssueApiToken;
use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Application\Command\UserManagementDenied;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * An administrator creates an API token for an account, for example one that
 * signs in through a directory. Only the token goes to standard output, so a
 * script can store it without showing it.
 */
#[AsCommand(name: 'kadupul:user:api-token-create', description: 'Create an API token for an account and print it once.')]
final readonly class ApiTokenCreateCommand
{
    public function __construct(private UserCommandAccess $access, private IssueApiToken $issue) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The account ID.')]
        int $userId,
        #[Argument('A name for the token.')]
        string $name,
        #[Option('Days until the token expires.')]
        int $days = 90,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
    ): int {
        $errors = $io->getErrorStyle();
        if ($userId < 1) {
            $errors->error('The account ID must be a positive integer.');

            return Command::INVALID;
        }
        if ($io->isSilent()) {
            // Without output the token would be stored and lost.
            return Command::INVALID;
        }
        try {
            $actor = $this->access->select('user.api-token.create', false, $as, true)->actor;
            $issued = ($this->issue)($userId, $name, $days, $actor->id);
        } catch (UserManagementDenied) {
            $errors->error('User management access denied.');

            return Command::FAILURE;
        } catch (ApiTokenRefused $refused) {
            $errors->error(match ($refused->reason) {
                ApiTokenRefusal::Name => sprintf('The name must have 1 to %d printable characters.', IssueApiToken::NAME_LENGTH),
                ApiTokenRefusal::Lifetime => sprintf('--days must be from 1 to %d.', IssueApiToken::MAX_DAYS),
                ApiTokenRefusal::Account, ApiTokenRefusal::Credentials => 'The account does not exist or may not sign in.',
                ApiTokenRefusal::NameTaken => 'The account already has an active token with this name.',
                ApiTokenRefusal::Limit => sprintf('The account already has %d active tokens. Revoke one first.', IssueApiToken::PER_ACCOUNT),
            });

            return in_array($refused->reason, [ApiTokenRefusal::Name, ApiTokenRefusal::Lifetime], true) ? Command::INVALID : Command::FAILURE;
        } catch (\Throwable) {
            $errors->error('The token could not be created.');

            return Command::FAILURE;
        }
        // Printed even with --quiet: nothing can show the token again.
        $io->writeln($issued->secret->reveal(), OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
        $errors->note(sprintf('Token %d expires at %s. It is not shown again.', $issued->id, gmdate(\DATE_ATOM, $issued->expires)));

        return Command::SUCCESS;
    }
}
