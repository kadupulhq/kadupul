<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceDisableFailure;

use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceSiteWriter;

use function Kadupul\Tests\isolated;

dataset('failures', function (): iterable {
    foreach ([false, true] as $callerOwnsTransaction) {
        foreach (['primary', 'deadlock', 'remote', 'lost', 'none'] as $failure) {
            yield [$callerOwnsTransaction, $failure];
        }
    }
});

test('failed disable cannot save outside the transaction', function (bool $callerOwnsTransaction, string $failure): void {
    isolated(function () use ($callerOwnsTransaction, $failure): void {
        require __DIR__ . '/device_disable_failure_fixture.php';
        require dirname(__DIR__, 2) . '/lib/api_device.php';
        $GLOBALS['disableDb'] = $db = new \DisableFailureConnection($callerOwnsTransaction, $failure);
        $result = LegacyDeviceSiteWriter::save($db, ['id' => 42, 'site_id' => 0, 'disabled' => 'on']);
        expect($result)->toBe($failure === 'none' ? 42 : false)
            ->and($db->saves)->toBe($failure === 'none' ? 1 : 0)
            ->and($db->updates)->toBe($failure === 'remote' ? 2 : 1)
            ->and($db->reads)->toBe(in_array($failure, ['primary', 'deadlock'], true) ? 0 : 1)
            ->and($db->inTransaction())->toBe($callerOwnsTransaction && !in_array($failure, ['deadlock', 'lost'], true));
    });
})->with('failures');
