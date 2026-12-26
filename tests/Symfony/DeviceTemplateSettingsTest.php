<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceTemplateSettings;

use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSettings;

test('settings are trimmed and keep a stable revision', function (): void {
    $settings = new DeviceTemplateSettings('  Edge é  ', ' router ');
    expect($settings->columns())->toBe(['name' => 'Edge é', 'class' => 'router']);
    $row = ['id' => 3, 'hash' => 'h', 'name' => 'Edge', 'class' => 'router'];
    expect(DeviceTemplateSettings::revision(['id' => '3', 'hash' => 'h', 'name' => 'Edge', 'class' => 'router']))->toBe(DeviceTemplateSettings::revision($row));
    foreach (['id' => 4, 'hash' => 'x', 'name' => 'Other', 'class' => 'switch'] as $column => $value) {
        expect(DeviceTemplateSettings::revision([$column => $value] + $row))->not->toBe(DeviceTemplateSettings::revision($row), $column);
    }
    // A column that is not a scalar is no stored value, so it cannot match a real revision.
    expect(DeviceTemplateSettings::revision(['name' => ['Edge']] + $row))->not->toBe(DeviceTemplateSettings::revision($row))
        ->and(mb_strlen(new DeviceTemplateSettings(str_repeat('é', 100), 'a')->name))->toBe(100);
});

test('a revision can also cover the devices using the template', function (): void {
    $row = ['id' => 3, 'hash' => 'h', 'name' => 'Edge', 'class' => 'router'];
    expect(DeviceTemplateSettings::revision($row, 0))->not->toBe(DeviceTemplateSettings::revision($row))
        ->and(DeviceTemplateSettings::revision($row, 2))->toBe(DeviceTemplateSettings::revision($row, 2))
        ->and(DeviceTemplateSettings::revision($row, 3))->not->toBe(DeviceTemplateSettings::revision($row, 2));
});

test('refused values name their field', function (array $data, string $field, string $message): void {
    expect(fn() => DeviceTemplateSettings::fromArray($data))->toThrow(function (DeviceTemplateRejected $error) use (&$field, &$message): void {
        expect([$error->field, $error->getMessage()])->toBe([$field, $message]);
    }, message: 'The value was accepted.');
})->with('refusals');

dataset('refusals', function (): iterable {
    $good = ['name' => 'Edge', 'class' => 'router'];
    yield 'name missing' => [['class' => 'router'], 'name', 'Enter single-line text.'];
    yield 'class not text' => [['class' => 5] + $good, 'class', 'Enter single-line text.'];
    yield 'empty name' => [['name' => ' '] + $good, 'name', 'Enter a value.'];
    yield 'empty class' => [['class' => ''] + $good, 'class', 'Enter a value.'];
    yield 'control character' => [['name' => "a\nb"] + $good, 'name', 'Enter single-line text.'];
    yield 'invalid UTF-8' => [['name' => "\xff"] + $good, 'name', 'Enter single-line text.'];
    yield 'name too long' => [['name' => str_repeat('n', 101)] + $good, 'name', 'Enter at most %count% characters.'];
    yield 'class too long' => [['class' => str_repeat('c', 41)] + $good, 'class', 'Enter at most %count% characters.'];
});
