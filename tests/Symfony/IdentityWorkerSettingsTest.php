<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityWorkerSettings;

use function Kadupul\LegacyWorker\posted_settings;
use function Kadupul\LegacyWorker\setting_control;

require_once __DIR__ . '/../../bin/worker-identity.php';

// How bin/worker-identity.php reads the setting definitions of a plugin, which may have any shape.

test('a choice replaces the none choice with the same value', function (): void {
    expect(setting_control('drop_array', ['none_value' => 'None', 'array' => ['0' => 'Zero', 'a' => 1, 'b' => ['x']]], []))->toBe(['kind' => 'select', 'choices' => [0 => 'Zero', 'a' => '1'], 'items' => []])
        ->and(setting_control('drop_array', ['none_value' => 'None', 'array' => [5 => 'Five']], [])['choices'] ?? null)->toBe([0 => 'None', 5 => 'Five']);
});

test('checkboxes prefer the stored value to the default', function (): void {
    $group = ['items' => ['one' => ['default' => 'on', 'friendly_name' => 'One'], 'two' => ['default' => 'on'], 'bad' => 'x', 3 => []]];
    expect(setting_control('checkbox_group', $group, ['two' => '']))->toBe(['kind' => 'checkbox_group', 'choices' => [], 'items' => [
        ['name' => 'one', 'label' => 'One', 'checked' => true],
        ['name' => 'two', 'label' => 'two', 'checked' => false],
    ]])
        ->and(setting_control('checkbox', [], []))->toBe(['kind' => 'checkbox', 'choices' => [], 'items' => []]);
});

test('a method without a usable definition has no control', function (): void {
    foreach (['textbox', 'textbox_password', 'plugin_method', 'checkbox_group', 'drop_array', 'drop_sql'] as $method) {
        expect(setting_control($method, [], []))->toBeNull($method);
    }
});

test('posted settings leave out the session binding and cleared checkboxes', function (): void {
    $definitions = ['general' => [
        'box' => ['method' => 'checkbox'],
        'boxes' => ['method' => 'checkbox_group', 'items' => ['first' => [], 'second' => []]],
        'text' => ['method' => 'textbox'],
        'broken' => 'x',
    ], 'broken' => 'x'];
    expect(posted_settings($definitions, [
        'box' => '',
        'first' => 'on',
        'second' => 'off',
        'text' => '',
        'unknown' => 5,
        'auth_credential_generation' => '9',
        'array' => ['x'],
        7 => 'x',
    ]))->toBe(['first' => 'on', 'text' => '', 'unknown' => '5'])
        ->and(posted_settings(null, null))->toBe([]);
});
