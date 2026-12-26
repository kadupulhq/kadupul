<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Integration\SqlSaveNullableNumericDatabase;

beforeEach(function (): void {
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
});

/** @return array<string, mixed> */
function fixtureOf(string $mode): array
{
    $fixture = dirname(__DIR__) . '/Fixtures/sql-save-nullable-native.php';
    $process = proc_open([PHP_BINARY, '-d', 'zend.exception_ignore_args=1', $fixture, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect($process)->toBeResource();
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $stderr . $stdout)
        ->and($stderr)->toBe('');

    return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
}

test('nullable numeric types round trip missing zero and numeric values', function (): void {
    $result = fixtureOf('values');
    expect($result['values'])->toHaveCount(8);
    $expected = ['empty' => null, 'null' => null, 'zero' => 0, 'string-zero' => 0, 'false' => 0,
        'float-zero' => 0, 'integer' => 7, 'numeric-string' => 12, 'negative' => -4, 'invalid' => 0];
    $count = 0;
    foreach ($result['values'] as $type => $rows) {
        foreach ($expected as $label => $value) {
            \PHPUnit\Framework\Assert::assertArrayHasKey($label, $rows);
            if ($value === null) expect($rows[$label])->toBeNull($type . ':' . $label);
            else {
                expect($rows[$label])->not->toBeNull($type . ':' . $label)
                    ->and((float) $rows[$label])->toBe((float) $value, $type . ':' . $label);
            }
            $count++;
        }
        if (in_array($type, ['float', 'double', 'decimal(20,4)'], true)) {
            expect((float) $rows['fraction'])->toBe(1.25);
            $count++;
        }
        if ($type === 'bigint') {
            expect($rows['maximum'])->toBe('9223372036854775807');
            $count++;
        }
    }
    expect($count)->toBe(84);
});

test('defaults and auto increment retain their omission and zero semantics', function (): void {
    $result = fixtureOf('defaults');
    foreach (['empty', 'null'] as $label) {
        expect($result['rows'][$label]['optional'])->toBeNull()
            ->and((int) $result['rows'][$label]['required_value'])->toBe(9)
            ->and((int) $result['rows'][$label]['no_default'])->toBe(0)
            ->and($result['rows'][$label]['text_value'])->toBe('');
    }
    foreach (['false', 'zero'] as $label) {
        foreach (['optional', 'required_value', 'no_default'] as $column) {
            expect($result['rows'][$label][$column])->not->toBeNull();
            $expected = $label === 'false' && $column === 'required_value' ? 9 : 0;
            expect((int) $result['rows'][$label][$column])->toBe($expected);
        }
    }
    expect($result['rows']['omitted'])->toBe(['optional' => 7, 'required_value' => 9, 'no_default' => 3, 'text_value' => 'stored'])
        ->and($result['identity'])->toBeTrue();
});

test('updates use the explicit connection and respect caller transactions and omitted fields', function (): void {
    $result = fixtureOf('updates');
    expect((int) $result['id'])->toBe(1)
        ->and($result['cleared'])->toBeNull()
        ->and($result['caller_transaction'])->toBeTrue()
        ->and((int) $result['default_unchanged'])->toBe(41)
        ->and((int) $result['restored'])->toBe(42)
        ->and($result['omitted_retained'])->toBe(['value' => 42, 'label' => 'changed']);
});

test('an invalid later column does not publish earlier normalized values', function (): void {
    $result = fixtureOf('failure');
    expect($result['result'])->toBeFalse()
        ->and((int) $result['stored'])->toBe(42)
        ->and($result['messages'])->toBe(['sql_save_key']);
});

test('shipped host and graph schemas retain an explicitly cleared nullable value', function (): void {
    expect(fixtureOf('schema')['stored'])->toBe(['host' => null, 'graph_templates_graph' => null]);
});

test('a rejected clear reports failure and keeps caller owned work', function (): void {
    $result = fixtureOf('refusal');
    expect($result['result'])->toBeFalse()
        ->and($result['caller_transaction'])->toBeTrue()
        ->and($result['stored'])->toBe(['value' => 42, 'label' => 'owned']);
});

test('a rejected nonempty number reports failure and keeps caller owned work', function (): void {
    $result = fixtureOf('negative-refusal');
    expect($result['result'])->toBeFalse()
        ->and($result['caller_transaction'])->toBeTrue()
        ->and($result['stored'])->toBe(['value' => 42, 'label' => 'owned']);
});
