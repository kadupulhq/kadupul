<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Domain\Management;

/**
 * The plugin list's filters. A request names only the filters it changes; the
 * worker keeps the rest in the native session under sess_plugins_*, as
 * plugins.php did, so an empty query shows the remembered list.
 */
final readonly class PluginListFilters
{
    public const array KEYS = ['rows', 'page', 'filter', 'sort_column', 'sort_direction', 'state'];
    /** The columns plugins.php offered as sortable headers. Load order is `id`. */
    public const array SORTS = ['directory', 'name', 'status', 'author', 'requires', 'version', 'id'];
    /** -99 all, -98 plugin error, 5 active or installed; any other value is one status. */
    public const array STATES = [-99, -98, -5, -4, -3, -2, -1, 0, 1, 2, 3, 4, 5];

    /** @param array<string, string> $values */
    private function __construct(public array $values, public bool $clear) {}

    /**
     * @param array<array-key, mixed> $query
     * @throws \InvalidArgumentException for an unknown key, a non-string value or a value outside the list's range
     */
    public static function fromQuery(array $query): self
    {
        $clear = false;
        if (array_key_exists('clear', $query)) {
            if ($query['clear'] !== '1' && $query['clear'] !== 'true') {
                throw new \InvalidArgumentException('Invalid plugin filters.');
            }
            $clear = true;
            unset($query['clear']);
        }
        // header=false came from the legacy AJAX loader and selects nothing.
        unset($query['header']);
        if (array_diff(array_keys($query), self::KEYS) !== []) {
            throw new \InvalidArgumentException('Invalid plugin filters.');
        }
        $values = [];
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $query)) {
                continue;
            }
            $value = $query[$key];
            if (!is_string($value) || !self::accepts($key, $value)) {
                throw new \InvalidArgumentException('Invalid plugin filters.');
            }
            $values[$key] = $key === 'sort_direction' ? strtoupper($value) : $value;
        }

        return new self($values, $clear);
    }

    /** Whether a stored or requested value is one the list can apply. */
    public static function accepts(string $key, string $value): bool
    {
        return match ($key) {
            'rows' => $value === '-1' || self::between($value, 1, 5000),
            'page' => self::between($value, 1, 1000000),
            'filter' => strlen($value) <= 255 && preg_match('//u', $value) === 1 && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1,
            'sort_column' => in_array($value, self::SORTS, true),
            'sort_direction' => in_array(strtoupper($value), ['ASC', 'DESC'], true),
            'state' => preg_match('/\A-?[0-9]{1,2}\z/D', $value) === 1 && in_array((int) $value, self::STATES, true),
            default => false,
        };
    }

    private static function between(string $value, int $minimum, int $maximum): bool
    {
        return preg_match('/\A[0-9]{1,7}\z/D', $value) === 1 && (int) $value >= $minimum && (int) $value <= $maximum;
    }
}
