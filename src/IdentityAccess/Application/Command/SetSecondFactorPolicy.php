<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\TwoFactorPolicies;

/**
 * Turn the site setting or a group's policy on or off. The grace period runs
 * from the moment a policy is turned on: its deadline is fixed then, the same
 * for everyone in scope, and turning an active policy on again keeps it.
 * Callers authorize the administrator first.
 */
final readonly class SetSecondFactorPolicy
{
    public const int MAX_GRACE_DAYS = 365;

    public function __construct(
        private TwoFactorPolicies $policies,
        private Clock $clock,
    ) {}

    /** @return int|null the deadline in force afterwards */
    public function site(bool $required, int $graceDays): ?int
    {
        $current = $this->policies->siteDeadline();
        $deadline = $this->deadline($required, $graceDays, $current);
        if ($deadline !== $current) {
            $this->policies->setSiteDeadline($deadline);
        }

        return $deadline;
    }

    /**
     * @return int|null|false the deadline in force afterwards, or false when the group does not exist
     */
    public function group(int $groupId, bool $required, int $graceDays): int|null|false
    {
        $current = $this->policies->groupDeadline($groupId);
        $deadline = $this->deadline($required, $graceDays, $current);
        if ($deadline !== $current && $this->policies->setGroupDeadline($groupId, $deadline) === false) {
            return false;
        }

        return $deadline;
    }

    private function deadline(bool $required, int $graceDays, ?int $current): ?int
    {
        if ($graceDays < 0 || $graceDays > self::MAX_GRACE_DAYS) {
            throw new \InvalidArgumentException(sprintf('The grace period must be 0 to %d days.', self::MAX_GRACE_DAYS));
        }
        if (!$required) {
            return null;
        }

        return $current ?? $this->clock->now()->getTimestamp() + $graceDays * 86400;
    }
}
