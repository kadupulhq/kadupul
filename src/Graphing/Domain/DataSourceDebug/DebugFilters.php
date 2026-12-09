<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataSourceDebug;

/**
 * The Data Source Troubleshooter list filters, with the legacy
 * data_debug.php names and sentinels: -1 is "any" and 0 is "none" for the
 * site, device and template; status -1/0/1/2 is all/failed/enabled/disabled;
 * debug -1/0/1 is all/not debugging/debugging. The search is a regular
 * expression, as the legacy rfilter was; it is bound, never interpolated.
 */
final readonly class DebugFilters
{
    public const array KEYS = ['rfilter', 'rows', 'page', 'sort_column', 'sort_direction', 'site_id', 'host_id', 'template_id', 'status', 'profile', 'debug', 'refresh'];
    public const array SORTS = ['name_cache', 'username', 'started', 'local_data_id'];
    /** Seconds between list refreshes; the legacy page dropped the 5 to 20 second choices. */
    public const array REFRESH = [30, 60, 300, 600, 9999999];
    public const int MAX_SEARCH = 100;
    private const int MAX_ID = 16777215;

    private function __construct(
        public string $search,
        public int $page,
        public int $rows,
        public string $rowsParam,
        public string $sortColumn,
        public string $sortDirection,
        public int $siteId,
        public int $hostId,
        public int $templateId,
        public int $status,
        public int $profileId,
        public int $debug,
        public int $refresh,
    ) {}

    /** @param array<array-key, mixed> $query */
    public static function fromQuery(array $query, int $defaultRows): self
    {
        if (array_diff(array_keys($query), self::KEYS) !== [] || array_any($query, static fn(mixed $value): bool => !is_string($value))) {
            throw new \InvalidArgumentException('Invalid troubleshooter filters.');
        }
        // Every value is a string, checked above; absent keys take their default.
        $get = static fn(string $key, string $default): string => is_string($query[$key] ?? null) ? $query[$key] : $default;
        $search = $get('rfilter', '');
        $rowsParam = $get('rows', '-1');
        $sort = $get('sort_column', 'name_cache');
        $direction = strtoupper($get('sort_direction', 'ASC'));
        if (mb_strlen($search, 'UTF-8') > self::MAX_SEARCH || preg_match('//u', $search) !== 1 || str_contains($search, "\0")
            || ($search !== '' && @preg_match('/' . str_replace('/', '\/', $search) . '/u', '') === false)
            || !in_array($sort, self::SORTS, true) || !in_array($direction, ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException('Invalid troubleshooter filters.');
        }
        $refresh = self::integer($get('refresh', '60'), 30, 9999999);
        if (!in_array($refresh, self::REFRESH, true)) {
            throw new \InvalidArgumentException('Invalid troubleshooter filters.');
        }

        return new self(
            $search,
            self::integer($get('page', '1'), 1, 1000000),
            $rowsParam === '-1' ? $defaultRows : self::integer($rowsParam, 1, 5000),
            $rowsParam,
            $sort,
            $direction,
            self::sentinel($get('site_id', '-1')),
            self::sentinel($get('host_id', '-1')),
            self::sentinel($get('template_id', '-1')),
            self::choice($get('status', '-1'), [-1, 0, 1, 2]),
            $get('profile', '-1') === '-1' ? -1 : self::integer($get('profile', '-1'), 1, self::MAX_ID),
            self::choice($get('debug', '-1'), [-1, 0, 1]),
            $refresh,
        );
    }

    /** @return array<string, string> */
    public function query(): array
    {
        return [
            'rfilter' => $this->search,
            'rows' => $this->rowsParam,
            'page' => (string) $this->page,
            'sort_column' => $this->sortColumn,
            'sort_direction' => $this->sortDirection,
            'site_id' => (string) $this->siteId,
            'host_id' => (string) $this->hostId,
            'template_id' => (string) $this->templateId,
            'status' => (string) $this->status,
            'profile' => (string) $this->profileId,
            'debug' => (string) $this->debug,
            'refresh' => (string) $this->refresh,
        ];
    }

    private static function sentinel(string $value): int
    {
        return $value === '-1' ? -1 : self::integer($value, 0, self::MAX_ID);
    }

    /** @param list<int> $choices */
    private static function choice(string $value, array $choices): int
    {
        $parsed = $value === '-1' ? -1 : self::integer($value, 0, 9);
        if (!in_array($parsed, $choices, true)) {
            throw new \InvalidArgumentException('Invalid troubleshooter filters.');
        }

        return $parsed;
    }

    private static function integer(string $value, int $minimum, int $maximum): int
    {
        if (preg_match('/\A(?:0|[1-9][0-9]{0,7})\z/D', $value) !== 1 || (int) $value < $minimum || (int) $value > $maximum) {
            throw new \InvalidArgumentException('Invalid troubleshooter filters.');
        }

        return (int) $value;
    }
}
