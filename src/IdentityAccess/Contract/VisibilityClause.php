<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/** One test of a visibility policy: is the subject among the holder's exceptions, or not among them. */
final readonly class VisibilityClause
{
    /**
     * @param int $holderId the account, or the group when $isGroup is true
     * @param bool $allowsByDefault true when the exceptions are what is denied, false when they are what is allowed
     */
    public function __construct(
        public VisibilitySubject $subject,
        public bool $isGroup,
        public int $holderId,
        public bool $allowsByDefault,
    ) {}
}
