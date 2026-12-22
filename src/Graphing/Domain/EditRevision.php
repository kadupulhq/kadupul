<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * The revision of what an editor shows: it does not depend on the order of the
 * columns or on whether the database returned a number or its text.
 */
final class EditRevision
{
    /** @param array<string, mixed> $snapshot */
    public static function of(array $snapshot): string
    {
        return hash('sha256', json_encode(self::canonical($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value === null ? '' : (is_scalar($value) ? (string) $value : '');
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[$key] = self::canonical($item);
        }

        return $normalized;
    }
}
