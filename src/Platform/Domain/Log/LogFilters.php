<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Platform\Domain\Log;

/**
 * The log viewer's filters as one request supplies them. Omitted filters keep
 * the values the viewer's session remembers, as clog.php kept them.
 */
final readonly class LogFilters
{
    /** $log_tail_lines; -1 is every line up to Maximum Display Rows. */
    public const array TAIL_LINES = [-1, 10, 15, 20, 50, 100, 200, 500, 1000, 2000, 3000, 5000, 10000];
    /** $page_refresh_interval; 9999999 is Never. */
    public const array REFRESH = [5, 10, 20, 30, 60, 300, 600, 9999999];
    /** 99 is Threshold, offered while the thold plugin is enabled. */
    public const array MESSAGE_TYPES = [-1, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 99];
    private const array KEYS = ['page', 'tail_lines', 'message_type', 'filename', 'refresh', 'reverse', 'matches', 'rfilter', 'clear'];

    /** @param array<string, string> $values the supplied filters only */
    private function __construct(public array $values, public bool $clear) {}

    /**
     * @param array<array-key, mixed> $query
     * @throws \InvalidArgumentException when a filter is malformed or unknown
     */
    public static function fromQuery(array $query): self
    {
        $values = [];
        foreach ($query as $key => $value) {
            if (!is_string($key) || !in_array($key, self::KEYS, true) || !is_string($value)) {
                throw new \InvalidArgumentException('Invalid log filters.');
            }
            if ($key === 'clear') {
                continue;
            }
            $valid = match ($key) {
                'page' => preg_match('/\A[1-9][0-9]{0,6}\z/D', $value) === 1,
                'tail_lines' => self::listed($value, self::TAIL_LINES),
                'message_type' => self::listed($value, self::MESSAGE_TYPES),
                'refresh' => self::listed($value, self::REFRESH),
                'reverse' => $value === '1' || $value === '2',
                'matches' => $value === '0' || $value === '1',
                // A base name only: the worker resolves it against the configured
                // log directories with clog_validate_filename().
                'filename' => $value !== '' && strlen($value) <= 255 && $value === basename($value)
                    && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1,
                // The regular expression itself is validated where it is used.
                'rfilter' => strlen($value) <= 1024 && preg_match('/[\x00\r\n]/', $value) !== 1 && mb_check_encoding($value, 'UTF-8'),
            };
            if (!$valid) {
                throw new \InvalidArgumentException('Invalid log filters.');
            }
            $values[$key] = $value;
        }

        return new self($values, array_key_exists('clear', $query));
    }

    /** @param list<int> $allowed */
    private static function listed(string $value, array $allowed): bool
    {
        return preg_match('/\A-?[0-9]{1,7}\z/D', $value) === 1 && in_array((int) $value, $allowed, true) && (string) (int) $value === $value;
    }
}
