<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain\TwoFactor;

/**
 * Enrolment policy (ADR 0015, decision 8). A site setting and a policy per
 * group can require enrolment. Each records the deadline fixed when an
 * administrator turned it on, the same for everyone in its scope; an account
 * in several scopes is bound by the earliest. An administrator's reset
 * requires enrolment at the next sign-in, without a grace period.
 */
final readonly class TwoFactorPolicy
{
    /**
     * @param int|null $siteDeadline Unix time, or null when the site setting is off
     * @param list<int> $groupDeadlines Unix times of the policies of the account's groups
     */
    public function __construct(
        public ?int $siteDeadline,
        public array $groupDeadlines,
    ) {}

    /** The earliest deadline that applies, or null when no policy does. */
    public function deadline(): ?int
    {
        $deadlines = $this->groupDeadlines;
        if ($this->siteDeadline !== null) {
            $deadlines[] = $this->siteDeadline;
        }

        return $deadlines === [] ? null : min($deadlines);
    }

    public function requirement(bool $enrolled, bool $resetByAdministrator, int $now): TwoFactorRequirement
    {
        if ($enrolled) {
            return TwoFactorRequirement::Verify;
        }
        if ($resetByAdministrator) {
            return TwoFactorRequirement::EnrolNow;
        }
        $deadline = $this->deadline();
        if ($deadline === null) {
            return TwoFactorRequirement::Optional;
        }

        return $now >= $deadline ? TwoFactorRequirement::EnrolNow : TwoFactorRequirement::EnrolWithinGrace;
    }

    /** Whether an account may remove its own second factor. */
    public function allowsRemoval(): bool
    {
        return $this->deadline() === null;
    }
}
