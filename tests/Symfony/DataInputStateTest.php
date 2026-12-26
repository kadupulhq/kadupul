<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataInputState;

use Kadupul\DataInput\Domain\DataInputState;

test('raw commands and placeholder ordering are preserved', function (): void {
    $command = '  perl <path_cacti>/script.pl <second> <first> <second>  ';
    expect(DataInputState::method(['name' => 'Example', 'input_string' => $command, 'type_id' => 1])['input_string'])->toBe($command)
        ->and(DataInputState::placeholders($command))->toBe(['second', 'first']);
});

test('revision includes child sequence and values and normalizes pdo scalars', function (): void {
    $parent = ['id' => 1, 'name' => 'A', 'input_string' => '<x>', 'type_id' => 1];
    $fields = [['id' => 2, 'sequence' => 1, 'data_name' => 'x']];
    $revision = DataInputState::revision($parent, $fields);
    expect(DataInputState::revision(['id' => '1', 'name' => 'A', 'input_string' => '<x>', 'type_id' => '1'], [['id' => '2', 'sequence' => '1', 'data_name' => 'x']]))->toBe($revision);
    $fields[0]['sequence'] = 2;
    expect(DataInputState::revision($parent, $fields))->not->toBe($revision);
    $fields[0]['data_name'] = 'changed';
    expect(DataInputState::revision($parent, $fields))->not->toBe($revision);
});

test('malformed values are rejected before casting', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    DataInputState::method(['name' => ['bad'], 'type_id' => 1]);
});

test('output field only keeps applicable options', function (): void {
    $field = DataInputState::field(['name' => 'Result', 'data_name' => 'output', 'input_output' => 'out', 'update_rra' => true, 'allow_nulls' => true, 'type_code' => 'hostname', 'regexp_match' => 'x']);
    expect($field['update_rra'])->toBe('on')
        ->and($field['allow_nulls'])->toBe('')
        ->and($field['type_code'])->toBe('')
        ->and($field['regexp_match'])->toBe('');
});

test('legacy output field names are preserved', function (): void {
    $field = DataInputState::field(['name' => 'Legacy output', 'data_name' => 'result-total', 'input_output' => 'out']);
    expect($field['data_name'])->toBe('result-total');
});
