<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Domain;

/** The list page's bulk actions, with the legacy drp_action numbers. */
enum ReportOperation: string
{
    case Send = 'send';
    case Duplicate = 'duplicate';
    case Enable = 'enable';
    case Disable = 'disable';
    case Delete = 'delete';
    case Own = 'own';

    public static function fromLegacy(int $action): ?self
    {
        return match ($action) {
            1 => self::Send, 2 => self::Duplicate, 3 => self::Enable, 4 => self::Disable, 99 => self::Delete, 100 => self::Own,
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Send => 'Send Now', self::Duplicate => 'Duplicate', self::Enable => 'Enable',
            self::Disable => 'Disable', self::Delete => 'Delete', self::Own => 'Take Ownership',
        };
    }

    public function prompt(): string
    {
        return match ($this) {
            self::Send => "Click 'Continue' to send the following Report(s) now.",
            self::Duplicate => "Click 'Continue' to duplicate the following Report(s).  You may optionally change the title for the new Reports.",
            self::Enable => "Click 'Continue' to enable the following Report(s).",
            self::Disable => "Click 'Continue' to disable the following Reports.",
            self::Delete => "Click 'Continue' to delete the following Report(s).",
            self::Own => "Click 'Continue' to take ownership of the following Report(s).",
        };
    }

    /** Taking ownership was offered only to report administrators (realm 21). */
    public function requiresAdministrator(): bool
    {
        return $this === self::Own;
    }
}
