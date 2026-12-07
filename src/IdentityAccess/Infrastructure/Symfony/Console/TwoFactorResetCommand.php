<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Console;

use Kadupul\IdentityAccess\Application\Command\ResetSecondFactor;
use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Application\Command\UserManagementDenied;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * An administrator resets an account's second factor; the account enrols again
 * at its next sign-in. The operator needs User Management (realm 1) and console
 * access, as the other user tools do, and the change is audited.
 */
#[AsCommand(name: 'kadupul:user:two-factor-reset', description: "Reset an account's second factor so that it enrols again at the next sign-in.")]
final readonly class TwoFactorResetCommand
{
    private const string ACTION = 'user.two-factor.reset';

    public function __construct(
        private UserCommandAccess $access,
        private ResetSecondFactor $reset,
    ) {}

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
            $scope = $this->access->select(self::ACTION, false, $as, true);
        } catch (UserManagementDenied) {
            $io->error('User management access denied.');

            return Command::FAILURE;
        }
        $correlation = $this->access->correlation();
        try {
            ($this->reset)($userId);
        } catch (\Throwable $error) {
            $this->access->change($correlation, $scope, self::ACTION, 'user', (string) $userId, false);
            $io->error('The second factor could not be reset.');

            return Command::FAILURE;
        }
        $this->access->change($correlation, $scope, self::ACTION, 'user', (string) $userId, true);
        $io->success(sprintf('Account %d enrols a second factor again at its next sign-in.', $userId));

        return Command::SUCCESS;
    }
}
