<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataSourceDebug;

/**
 * One Troubleshooter list row: a permitted data source and its check, if it
 * has one. The check results come from the poller's serialized info and are
 * reduced here to the states the list shows.
 */
final readonly class DebugCheck
{
    /**
     * @param array<string, mixed> $info the check's result fields, or [] without a check
     * @param list<string> $issues
     */
    public function __construct(
        public int $dataSourceId,
        public string $name,
        public bool $debugging,
        public ?string $username,
        public ?int $started,
        public bool $done,
        public array $info,
        public array $issues,
    ) {}

    /**
     * The list cell states, keyed by column: 'pass', 'fail', 'warn', 'running'
     * or 'na', as debug_icon() drew them.
     *
     * @return array<string, string>
     */
    public function states(): array
    {
        $rrdUpdated = $this->done && ($this->info['rrd_writable'] ?? '') === ''
            ? 'warn' : self::state(($this->info['rra_timestamp2'] ?? '') !== '' ? 1 : '');

        return [
            'status' => self::state($this->done ? ($this->issues !== [] ? 'off' : 'on') : ''),
            'writable' => self::state($this->info['rrd_writable'] ?? ''),
            'exists' => self::state($this->info['rrd_exists'] ?? ''),
            'active' => self::state($this->info['active'] ?? ''),
            'rrd_match' => self::state($this->info['rrd_match'] ?? ''),
            'valid_data' => self::state($this->info['valid_data'] ?? ''),
            'rrd_updated' => $rrdUpdated,
        ];
    }

    /** debug_icon(): empty or false is running, '-' is not applicable, 1/on passed, 0/off failed, anything else a warning. */
    public static function state(mixed $result): string
    {
        return match (true) {
            $result === '' || $result === false || $result === null => 'running',
            $result === '-' => 'na',
            $result === 1 || $result === 'on' => 'pass',
            $result === 0 || $result === 'off' => 'fail',
            default => 'warn',
        };
    }
}
