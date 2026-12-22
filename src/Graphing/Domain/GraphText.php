<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** The single-line text rule of the Graph and Graph item forms. */
final class GraphText
{
    /** @throws GraphRejected */
    public static function singleLine(mixed $raw, string $field, int $maxLength): string
    {
        if (!is_scalar($raw) && $raw !== null) {
            throw new GraphRejected('Enter single-line text.', $field);
        }
        $value = $raw === null ? '' : (string) $raw;
        if (preg_match('/[\r\n\0]/', $value) === 1 || !mb_check_encoding($value, 'UTF-8')) {
            throw new GraphRejected('Enter single-line text.', $field);
        }
        if (mb_strlen($value, 'UTF-8') > $maxLength) {
            throw new GraphRejected('Enter at most %count% characters.', $field, ['%count%' => $maxLength]);
        }

        return $value;
    }
}
