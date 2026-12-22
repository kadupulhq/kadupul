<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;

use function Kadupul\LegacyWorker\posted_settings;
use function Kadupul\LegacyWorker\setting_control;

require_once __DIR__ . '/../../bin/worker-identity.php';

/** How bin/worker-identity.php reads the setting definitions of a plugin, which may have any shape. */
final class IdentityWorkerSettingsTest extends TestCase
{
    public function testAChoiceReplacesTheNoneChoiceWithTheSameValue(): void
    {
        self::assertSame(
            ['kind' => 'select', 'choices' => [0 => 'Zero', 'a' => '1'], 'items' => []],
            setting_control('drop_array', ['none_value' => 'None', 'array' => ['0' => 'Zero', 'a' => 1, 'b' => ['x']]], []),
        );
        self::assertSame([0 => 'None', 5 => 'Five'], setting_control('drop_array', ['none_value' => 'None', 'array' => [5 => 'Five']], [])['choices'] ?? null);
    }

    public function testCheckboxesPreferTheStoredValueToTheDefault(): void
    {
        $group = ['items' => ['one' => ['default' => 'on', 'friendly_name' => 'One'], 'two' => ['default' => 'on'], 'bad' => 'x', 3 => []]];
        self::assertSame(['kind' => 'checkbox_group', 'choices' => [], 'items' => [
            ['name' => 'one', 'label' => 'One', 'checked' => true],
            ['name' => 'two', 'label' => 'two', 'checked' => false],
        ]], setting_control('checkbox_group', $group, ['two' => '']));
        self::assertSame(['kind' => 'checkbox', 'choices' => [], 'items' => []], setting_control('checkbox', [], []));
    }

    public function testAMethodWithoutAUsableDefinitionHasNoControl(): void
    {
        foreach (['textbox', 'textbox_password', 'plugin_method', 'checkbox_group', 'drop_array', 'drop_sql'] as $method) {
            self::assertNull(setting_control($method, [], []), $method);
        }
    }

    public function testPostedSettingsLeaveOutTheSessionBindingAndClearedCheckboxes(): void
    {
        $definitions = ['general' => [
            'box' => ['method' => 'checkbox'],
            'boxes' => ['method' => 'checkbox_group', 'items' => ['first' => [], 'second' => []]],
            'text' => ['method' => 'textbox'],
            'broken' => 'x',
        ], 'broken' => 'x'];
        self::assertSame(['first' => 'on', 'text' => '', 'unknown' => '5'], posted_settings($definitions, [
            'box' => '',
            'first' => 'on',
            'second' => 'off',
            'text' => '',
            'unknown' => 5,
            'auth_credential_generation' => '9',
            'array' => ['x'],
            7 => 'x',
        ]));
        self::assertSame([], posted_settings(null, null));
    }
}
