<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacySettingsStorageUserId;

use Kadupul\Platform\Infrastructure\Legacy\LegacySettingsStorage;

// The user id rule the settings_user functions in lib/functions.php share.
// tests/Unit/Database/DbLayerHardeningTest covers each function's use of it.

const MAX = 16777215;

test('it accepts an int or digit string within the column', function (): void {
    foreach (accepted() as $id) {
        expect(LegacySettingsStorage::acceptsUserId($id))->toBeTrue(var_export($id, true));
    }
});

test('it rejects everything the column would coerce', function (): void {
    foreach (rejected() as $id) {
        expect(LegacySettingsStorage::acceptsUserId($id))->toBeFalse(get_debug_type($id) . ' ' . (is_scalar($id) ? var_export($id, true) : ''));
    }
});

// set_user_setting() and save_user_settings() checked ids with this expression before they shared the method.
test('it matches the expression it replaced', function (): void {
    $previous = static fn(mixed $user): bool => (bool) ((is_int($user) && $user >= 0 && $user <= 16777215) || (is_string($user) && preg_match('/^[0-9]+$/D', $user) && strlen(ltrim($user, '0')) <= 8 && (int) $user <= 16777215));

    foreach (array_merge(accepted(), rejected()) as $id) {
        expect(LegacySettingsStorage::acceptsUserId($id))->toBe($previous($id), get_debug_type($id) . ' ' . (is_scalar($id) ? var_export($id, true) : ''));
    }
});

/** @return list<int|string> */
function accepted(): array
{
    return [0, 1, MAX, '0', '00', '5', '016777215', (string) MAX, str_repeat('0', 40) . '5', str_repeat('0', 40)];
}

/** @return list<mixed> */
function rejected(): array
{
    return [
        -1, -2, MAX + 1, PHP_INT_MAX, PHP_INT_MIN,
        (string) (MAX + 1), '0' . (MAX + 1), str_repeat('9', 40),
        "5\n", ' 5', '5 ', '+5', '-5', '5.0', '1e3', '0x1', "\u{FF15}", "\u{0665}", '', 'abc', '1abc',
        5.0, NAN, INF, true, false, null, [5], new \stdClass(),
    ];
}
