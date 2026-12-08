<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Domain;

/** The comparison of a criterion; the values are AUTOMATION_OP_* in include/global_constants.php. */
enum RuleOperator: int
{
    case None = 0;
    case Contains = 1;
    case ContainsNot = 2;
    case Begins = 3;
    case BeginsNot = 4;
    case Ends = 5;
    case EndsNot = 6;
    case Matches = 7;
    case MatchesNot = 8;
    case LessThan = 9;
    case LessOrEqual = 10;
    case GreaterThan = 11;
    case GreaterOrEqual = 12;
    case Unknown = 13;
    case NotUnknown = 14;
    case Empty = 15;
    case NotEmpty = 16;
    case Regexp = 17;
    case NotRegexp = 18;

    /** The English text of $automation_op_array['display']; callers translate it. */
    public function label(): string
    {
        return match ($this) {
            self::None => 'None',
            self::Contains => 'contains',
            self::ContainsNot => 'does not contain',
            self::Begins => 'begins with',
            self::BeginsNot => 'does not begin with',
            self::Ends => 'ends with',
            self::EndsNot => 'does not end with',
            self::Matches => 'matches',
            self::MatchesNot => 'is not equal to',
            self::LessThan => 'is less than',
            self::LessOrEqual => 'is less than or equal',
            self::GreaterThan => 'is greater than',
            self::GreaterOrEqual => 'is greater than or equal',
            self::Unknown => 'is unknown',
            self::NotUnknown => 'is not unknown',
            self::Empty => 'is empty',
            self::NotEmpty => 'is not empty',
            self::Regexp => 'matches regular expression',
            self::NotRegexp => 'does not match regular expression',
        };
    }
}
