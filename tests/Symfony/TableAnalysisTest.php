<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TableAnalysis;

use Kadupul\Platform\Application\ReadModel\AnalysisOutcome;
use Kadupul\Platform\Application\ReadModel\AnalysisReport;
use Kadupul\Platform\Application\ReadModel\TableAnalysis;

test('outcome preserves the json contract', function (AnalysisOutcome $outcome, bool $ok): void {
    $table = new TableAnalysis('host', $outcome);
    expect($table->succeeded())->toBe($ok)
        ->and($table->toArray())->toBe(['name' => 'host', 'ok' => $ok])
        ->and(json_encode($table->toArray(), JSON_THROW_ON_ERROR))->toBe('{"name":"host","ok":' . ($ok ? 'true' : 'false') . '}');
})->with('outcomes');

dataset('outcomes', function (): iterable {
    yield 'success' => [AnalysisOutcome::Succeeded, true];
    yield 'failure' => [AnalysisOutcome::Failed, false];
});

test('properties cannot be changed', function (string $property, string|AnalysisOutcome $value): void {
    $table = new TableAnalysis('host', AnalysisOutcome::Succeeded);
    $this->expectException(\Error::class);
    $this->expectExceptionMessage('Cannot modify readonly property');
    $table->$property = $value;
})->with('property changes');

dataset('property changes', function (): iterable {
    yield 'name' => ['name', 'settings'];
    yield 'outcome' => ['outcome', AnalysisOutcome::Failed];
});

test('serialization cannot mutate the result', function (): void {
    $table = new TableAnalysis('host', AnalysisOutcome::Succeeded);
    $serialized = $table->toArray();
    $serialized['name'] = 'settings';
    $serialized['ok'] = false;
    expect($table->toArray())->toBe(['name' => 'host', 'ok' => true]);
});

test('report counts failures and keeps table order', function (): void {
    $tables = [new TableAnalysis('settings', AnalysisOutcome::Failed), new TableAnalysis('host', AnalysisOutcome::Succeeded), new TableAnalysis('poller', AnalysisOutcome::Failed)];
    $report = new AnalysisReport(false, false, $tables, 0);
    expect($report->failed())->toBe(2)
        ->and($report->tables)->toBe($tables)
        ->and((new AnalysisReport(false, false, [], 0))->failed())->toBe(0)
        ->and((new AnalysisReport(false, false, [$tables[1]], 0))->failed())->toBe(0);
});
