<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorPolicy;

/** The site setting and the group policies that require enrolment. */
interface TwoFactorPolicies
{
    public function forUser(int $userId): TwoFactorPolicy;

    /** Unix deadline of the site setting, or null when it is off. */
    public function siteDeadline(): ?int;

    /** Turn the site setting on with $deadline, or off with null. */
    public function setSiteDeadline(?int $deadline): void;

    /** Unix deadline of a group's policy, or null when it has none. */
    public function groupDeadline(int $groupId): ?int;

    /** False when the group does not exist. */
    public function setGroupDeadline(int $groupId, ?int $deadline): bool;
}
