<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Domain;

/** How a criterion combines with the ones before it; the values are AUTOMATION_OPER_* in include/global_constants.php. */
enum RuleOperation: int
{
    case None = 0;
    case And = 1;
    case Or = 2;
    case LeftBracket = 3;
    case RightBracket = 4;

    /** The text of $automation_oper in include/global_arrays.php, which is not translated. */
    public function label(): string
    {
        return match ($this) {
            self::None => '',
            self::And => 'AND',
            self::Or => 'OR',
            self::LeftBracket => '(',
            self::RightBracket => ')',
        };
    }
}
