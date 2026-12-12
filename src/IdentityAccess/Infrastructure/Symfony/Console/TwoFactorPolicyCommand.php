<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Console;

use Kadupul\IdentityAccess\Application\Command\SetSecondFactorPolicy;
use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Application\Command\UserManagementDenied;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Require second-factor enrolment for every account (the site setting) or for
 * a group's members. Turning a policy on fixes its deadline, now plus the grace
 * period, for everyone in scope; turning it on again keeps that deadline.
 */
#[AsCommand(name: 'kadupul:user:two-factor-policy', description: 'Require second-factor enrolment for every account or for a group.')]
final readonly class TwoFactorPolicyCommand
{
    private const string ACTION = 'user.two-factor.policy';

    public function __construct(
        private UserCommandAccess $access,
        private SetSecondFactorPolicy $policy,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Apply the site setting, which covers every account.')]
        bool $site = false,
        #[Option('Apply the policy of this group ID.')]
        ?int $group = null,
        #[Option('on to require enrolment, off to stop requiring it.')]
        string $state = '',
        #[Option('Days from now until enrolment is required at sign-in (0 to 365).')]
        int $graceDays = 0,
        #[Option('Operator account to act as (default: the admin_user setting).')]
        ?string $as = null,
    ): int {
        if ($site === ($group !== null) || !in_array($state, ['on', 'off'], true) || ($group !== null && $group < 1)
            || $graceDays < 0 || $graceDays > SetSecondFactorPolicy::MAX_GRACE_DAYS) {
            $io->error('Use --site or --group=ID, with --state=on [--grace-days=N] or --state=off.');

            return Command::INVALID;
        }
        try {
            $scope = $this->access->select(self::ACTION, false, $as, true);
        } catch (UserManagementDenied) {
            $io->error('User management access denied.');

            return Command::FAILURE;
        }
        $correlation = $this->access->correlation();
        $target = $site ? 'site' : 'group:' . $group;
        $deadline = $site
            ? $this->policy->site($state === 'on', $graceDays)
            : $this->policy->group((int) $group, $state === 'on', $graceDays);
        if ($deadline === false) {
            $this->access->change($correlation, $scope, self::ACTION, 'two-factor-policy', $target, false);
            $io->error(sprintf('Group %d does not exist.', (int) $group));

            return Command::FAILURE;
        }
        $this->access->change($correlation, $scope, self::ACTION, 'two-factor-policy', $target, true);
        $io->success($deadline === null
            ? 'Enrolment is no longer required by this policy.'
            : sprintf('Enrolment is required at sign-in from %s.', date('Y-m-d H:i:s T', $deadline)));

        return Command::SUCCESS;
    }
}
