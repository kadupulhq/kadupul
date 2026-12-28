<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\Automation\Domain\RulePreviewFilters;

test('automation hands normalized pagination and ordering to the preview worker', function (): void {
    $query = RulePreviewFilters::from(['sort_column' => 'hostname', 'sort_direction' => 'DESC', 'page' => '2', 'rows' => '30'])->query();
    expect($query['sort_column'])->toBe('hostname')
        ->and($query['sort_direction'])->toBe('DESC')
        ->and($query['page'])->toBe(2)
        ->and($query['rows'])->toBe(30);
});

test('automation refuses invalid ordering or pagination before handoff', function (array $input): void {
    expect(fn() => RulePreviewFilters::from($input))->toThrow(InvalidArgumentException::class);
})->with([
    'extra direction text' => [['sort_direction' => 'ASC extra']],
    'unknown column' => [['sort_column' => 'missing']],
    'partial page number' => [['page' => '2abc']],
    'nested page' => [['page' => ['2']]],
    'zero page' => [['page' => 0]],
]);
