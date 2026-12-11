<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataQuery;

/** A suggested value: the text a graph or data source field takes when the data query creates it. */
final readonly class Suggestion
{
    /** field_name is a varchar(100) and text a varchar(255) in both tables. */
    public const int FIELD_LENGTH = 100;
    public const int TEXT_LENGTH = 255;

    public function __construct(public int $id, public string $field, public string $text, public int $sequence) {}

    /** data_queries.php refused an empty field name or value. */
    public static function validate(string $field, string $text): void
    {
        foreach ([[$field, self::FIELD_LENGTH, 'Enter a field name of 1 to 100 characters.'], [$text, self::TEXT_LENGTH, 'Enter a suggested value of 1 to 255 characters.']] as [$value, $length, $message]) {
            if ($value === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $length || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new \InvalidArgumentException($message);
            }
        }
    }
}
