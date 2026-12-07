<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** The immutable archive tables owned by one Boost run. */
final readonly class BoostArchiveSet
{
    public const string TABLE_PATTERN = '/^poller_output_boost_arch_[a-zA-Z0-9_]+$/D';
    public const int MAX_TABLES = 1024;

    /** @var non-empty-list<string> */
    public array $tables;

    /** @param list<mixed> $tables */
    public function __construct(array $tables)
    {
        if ($tables === [] || count($tables) > self::MAX_TABLES) {
            throw new \InvalidArgumentException('A Boost run must own between 1 and 1024 archive tables.');
        }

        $seen = [];
        $validated = [];
        foreach ($tables as $table) {
            if (!is_string($table) || strlen($table) > 64
                || preg_match(self::TABLE_PATTERN, $table) !== 1 || isset($seen[$table])) {
                throw new \InvalidArgumentException('A Boost archive set contains an invalid or duplicate table.');
            }
            $seen[$table] = true;
            $validated[] = $table;
        }

        sort($validated, SORT_STRING);
        $this->tables = $validated;
    }

    public function cliArgument(): string
    {
        return implode(',', $this->tables);
    }
}
