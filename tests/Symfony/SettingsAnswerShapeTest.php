<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SettingsAnswerShape;

use Kadupul\Platform\Domain\Settings\SettingsField;
use Kadupul\Platform\Domain\Settings\SettingsPage;
use Kadupul\Platform\Domain\Settings\SettingsSaveResult;

// The settings worker runs plugin code, so the Symfony side rebuilds its
// answer only from the exact shape the worker produces. Anything else is
// refused before it can reach the template, and a secret never carries a value.

test('a well formed field survives the round trip', function (): void {
    $row = field();
    $field = SettingsField::fromArray($row);

    expect($field->toArray())->toBe($row)
        ->and($field->value)->toBe(['a', 'b'])
        ->and($field->filterOptions)->toBe(['min_range' => 1])
        ->and($field->regex)->toBeTrue()
        ->and($field->items)->toBe([['name' => 'item_one', 'label' => 'One', 'value' => 'on']]);
});

dataset('malformed fields', function (): iterable {
    $row = field();
    yield 'keys out of order' => [array_reverse($row, true)];
    yield 'label that is not text' => [array_replace($row, ['label' => 5])];
    yield 'oversized description' => [array_replace($row, ['description' => str_repeat('x', 65536)])];
    yield 'value that is a map' => [array_replace($row, ['value' => ['a' => 'b']])];
    yield 'value list with a number' => [array_replace($row, ['value' => ['a', 1]])];
    yield 'value that is a number' => [array_replace($row, ['value' => 5])];
    yield 'options that are a map' => [array_replace($row, ['options' => ['x' => ['value' => 'a', 'label' => 'A']]])];
    yield 'option without a label' => [array_replace($row, ['options' => [['value' => 'a']]])];
    yield 'secret that is not a flag' => [array_replace($row, ['secret' => 'yes'])];
    yield 'expression flag that is not a flag' => [array_replace($row, ['regex' => 'on'])];
    yield 'filter option with a numeric key' => [array_replace($row, ['filter_options' => [1]])];
    yield 'item without a value' => [array_replace($row, ['items' => [['name' => 'item_one', 'label' => 'One']]])];
    yield 'item with an unusable name' => [array_replace($row, ['items' => [['name' => '../x', 'label' => 'One', 'value' => 'on']]])];
    yield 'unusable field name' => [array_replace($row, ['name' => 'a b'])];
    yield 'unusable method' => [array_replace($row, ['method' => 'Drop-Array'])];
    yield 'secret carrying its stored value' => [array_replace($row, ['secret' => true, 'value' => null, 'stored' => 'stored-secret'])];
    yield 'secret carrying a value' => [array_replace($row, ['secret' => true, 'value' => 'typed', 'stored' => ''])];
});

test('a malformed field is refused', function (array $row): void {
    $this->expectException(\InvalidArgumentException::class);
    SettingsField::fromArray($row);
})->with('malformed fields');

dataset('malformed pages', function (): iterable {
    $page = page();
    yield 'no tabs' => [array_replace($page, ['tabs' => []])];
    yield 'tab that is not listed' => [array_replace($page, ['tab' => 'removed'])];
    yield 'tab name outside the grammar' => [array_replace($page, ['tabs' => ['general' => 'General', '../x' => 'X']])];
    yield 'missing page label' => [array_replace($page, ['labels' => ['title' => 'Settings']])];
    yield 'tab label that is not text' => [array_replace($page, ['tabs' => ['general' => 5]])];
});

test('a malformed page is refused', function (array $page): void {
    expect(SettingsPage::fromArray(page()))->not->toBeNull();
    $this->expectException(\InvalidArgumentException::class);
    SettingsPage::fromArray($page);
})->with('malformed pages');

dataset('malformed results', function (): iterable {
    $result = ['status' => 'saved', 'messages' => [['level' => 'info', 'text' => 'Save Successful.']], 'invalid' => ['site_name'], 'followup' => false];
    yield 'unknown status' => [array_replace($result, ['status' => 'partly'])];
    yield 'followup that is not a flag' => [array_replace($result, ['followup' => 'no'])];
    yield 'message at an unknown level' => [array_replace($result, ['messages' => [['level' => 'debug', 'text' => 'x']]])];
    yield 'message without text' => [array_replace($result, ['messages' => [['level' => 'info']]])];
    yield 'invalid name outside the grammar' => [array_replace($result, ['invalid' => ['a b']])];
});

test('a malformed save result is refused', function (mixed $result): void {
    $this->expectException(\InvalidArgumentException::class);
    SettingsSaveResult::fromArray($result);
})->with('malformed results');

test('a result status must be known even when built directly', function (): void {
    expect((new SettingsSaveResult('invalid', [], ['site_name'], false))->status)->toBe('invalid');
    $this->expectException(\InvalidArgumentException::class);
    new SettingsSaveResult('saved-ish', [], [], false);
});

/** @return array<string, mixed> */
function field(): array
{
    return [
        'name' => 'fixture_list', 'method' => 'drop_multi', 'label' => 'List', 'description' => '', 'value' => ['a', 'b'], 'stored' => 'a,b',
        'options' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']],
        'items' => [['name' => 'item_one', 'label' => 'One', 'value' => 'on']], 'max_length' => null, 'secret' => false,
        'filter' => FILTER_VALIDATE_INT, 'filter_options' => ['min_range' => 1], 'binary' => false, 'locked' => false, 'rows' => 5, 'columns' => 50,
        'regex' => true,
    ];
}

/** @return array<string, mixed> */
function page(): array
{
    return ['tabs' => ['general' => 'General'], 'tab' => 'general', 'fields' => [field()],
        'labels' => ['title' => 'Settings', 'save' => 'Save', 'test_email' => 'Send', 'test_email_results' => 'Results', 'local_paths' => 'Local'],
        'local_paths' => false];
}
