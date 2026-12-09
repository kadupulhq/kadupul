<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataSourceDebug;

/**
 * The detail of one data source check: the rows debug_view() printed, as
 * plain values. Nothing here is HTML; the template escapes every value.
 */
final readonly class DebugReport
{
    /**
     * @param array<string, mixed> $info the poller's result fields
     * @param list<string> $issues
     * @param array<string, array<string, string>> $mismatches data source name => attribute => recommendation
     * @param list<string> $tuneCommands complete rrdtool tune command lines, for display
     */
    public function __construct(
        public int $dataSourceId,
        public string $title,
        public ?string $path,
        public DebugStatus $status,
        public array $info,
        public array $issues,
        public array $mismatches,
        public array $tuneCommands,
        public bool $repairable,
    ) {}

    /**
     * The check table rows: [message key, value, state]. A state is one of
     * DebugCheck::state()'s or 'none' for a row without an icon.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public function rows(): array
    {
        $info = $this->info;
        $text = static fn(mixed $value): string => is_scalar($value) ? (string) $value : '';
        $lastResult = $info['last_result'] ?? null;
        $polled = [];
        if (is_array($lastResult)) {
            foreach ($lastResult as $name => $value) {
                $polled[] = $name . ' = ' . $text($value);
            }
        }
        $field = static fn(string $key): string => array_key_exists($key, $info) ? $text($info[$key]) : '';
        $state = static fn(string $key): string => array_key_exists($key, $info) ? DebugCheck::state($info[$key]) : 'none';

        return [
            ['RRDfile Owner', $field('owner'), 'none'],
            ['Website runs as', $field('runas_website'), 'none'],
            ['Poller runs as', $field('runas_poller'), 'none'],
            ['Is RRA Folder writable by poller?', $this->path === null ? '' : dirname($this->path), $state('rrd_folder_writable')],
            ['Is RRDfile writable by poller?', $this->path ?? '', $state('rrd_writable')],
            ['Does the RRDfile Exist?', array_key_exists('rrd_exists', $info) ? (in_array($info['rrd_exists'], [1, '1', true], true) ? 'Yes' : 'Not Checked Yet') : '', $state('rrd_exists')],
            ['Is the Data Source set as Active?', array_key_exists('active', $info) ? ($info['active'] === 'on' ? 'Yes' : 'Not Checked Yet') : '', $state('active')],
            ['Did the poller receive valid data?', implode("\n", $polled), array_key_exists('last_result', $info) ? $this->resultState($lastResult) : 'none'],
            ['Was the RRDfile updated?', '', ($info['rra_timestamp2'] ?? '') !== '' ? 'pass' : 'none'],
            ['First Check TimeStamp', $field('rra_timestamp'), 'none'],
            ['Second Check TimeStamp', $field('rra_timestamp2'), 'none'],
            ['Were we able to convert the title?', $this->title, $state('convert_name')],
            ['Data Source matches the RRDfile?', '', $state('rrd_match')],
            ['Issues', implode("\n", $this->issueText()), $this->issueState()],
        ];
    }

    /** @return list<string> the issues, or the waiting message debug_view() showed in their place */
    public function issueText(): array
    {
        if ($this->status === DebugStatus::Complete) {
            return $this->issues;
        }
        if ($this->hasDataSourceMatch()) {
            return [$this->mismatched() ? 'Issues found!  Waiting on RRDfile update' : 'No Initial found!  Waiting on RRDfile update'];
        }

        return ['Waiting on analysis and RRDfile update'];
    }

    private function issueState(): string
    {
        if ($this->status === DebugStatus::Complete) {
            return $this->issues === [] ? 'pass' : 'fail';
        }

        return $this->hasDataSourceMatch() && $this->mismatched() ? 'warn' : 'running';
    }

    private function hasDataSourceMatch(): bool
    {
        $match = $this->info['rrd_match_array'] ?? null;

        return is_array($match) && isset($match['ds']);
    }

    /** debug_view() compared rrd_match == 0, which an absent value also met. */
    private function mismatched(): bool
    {
        return in_array($this->info['rrd_match'] ?? null, [0, '0', null, false], true);
    }

    /**
     * debug_icon_valid_result() judged each polled value with
     * prepare_validate_result(). The poller already records that judgement
     * as valid_data, so the page shows it rather than parsing values again.
     */
    private function resultState(mixed $result): string
    {
        if ($result === '' || $result === false || $result === null || $result === []) {
            return 'running';
        }
        if ($result === '-') {
            return 'na';
        }

        return DebugCheck::state($this->info['valid_data'] ?? '');
    }
}
