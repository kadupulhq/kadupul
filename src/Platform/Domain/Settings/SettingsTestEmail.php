<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Settings;

/** The test email report, as plain lines, and the Mail tab to show it on. */
final readonly class SettingsTestEmail
{
    /** @param list<string> $lines */
    public function __construct(
        public array $lines,
        public SettingsPage $page,
    ) {}
}
