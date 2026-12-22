<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\GraphDefinition\Domain;

/** Opaque digest of a definition and its items; any change makes an open form stale. */
final class CdefRevision
{
    /**
     * @param array<string, mixed> $parent id, hash, system and name
     * @param list<array<string, mixed>> $items id, hash, sequence, type and value in sequence order
     */
    public static function of(array $parent, array $items): string
    {
        return hash('sha256', json_encode([
            self::intValue($parent['id'] ?? null),
            self::stringValue($parent['hash'] ?? null),
            self::intValue($parent['system'] ?? null),
            self::stringValue($parent['name'] ?? null),
            array_map(static fn(array $item): array => [
                self::intValue($item['id'] ?? null),
                self::stringValue($item['hash'] ?? null),
                self::intValue($item['sequence'] ?? null),
                self::intValue($item['type'] ?? null),
                self::stringValue($item['value'] ?? null),
            ], $items),
        ], JSON_THROW_ON_ERROR));
    }

    private static function intValue(mixed $value): int
    {
        return is_scalar($value) ? (int) $value : 0;
    }

    private static function stringValue(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
