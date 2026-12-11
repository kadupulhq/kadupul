<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\ReadModel;

/** One page of a Kadupul log file after the viewer's filters. */
final readonly class LogView
{
    public const string SCOPE_ADMIN = 'admin';
    public const string SCOPE_FILTERED = 'filtered';
    public const string SCOPE_UNFILTERED = 'unfiltered';

    /**
     * @param list<string> $files log and archive file names the viewer may choose
     * @param list<LogLine> $lines
     * @param array{page: int, tail_lines: int, message_type: int, filename: string, refresh: int, reverse: int, matches: int, rfilter: string} $filters the effective filters
     * @param string $scope whether the administrator's exclusion filter applies to this viewer
     * @param ?string $regexError why the search pattern was refused, already translated
     * @param bool $limited a line could not be tested against the exclusion filter in its match budget and was withheld
     */
    public function __construct(
        public array $files,
        public array $lines,
        public int $total,
        public int $linesPerPage,
        public array $filters,
        public bool $threshold,
        public string $scope,
        public ?string $regexError,
        public bool $limited,
    ) {}

    public function hasNext(): bool
    {
        return $this->filters['page'] * $this->linesPerPage < $this->total;
    }

    public function filtered(): bool
    {
        return $this->filters['message_type'] > 0 || $this->filters['rfilter'] !== '';
    }
}
