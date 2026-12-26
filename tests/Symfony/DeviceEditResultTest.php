<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceEditResult;

use Kadupul\Inventory\Domain\Device;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceEditor;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceVisibility;
use Kadupul\Platform\Contract\DatabaseConnection;

dataset('rejected results', function (): array {
    return [['snmp_invalid', \InvalidArgumentException::class], ['invalid', \RuntimeException::class], ['failed', \RuntimeException::class], ['unknown', \RuntimeException::class]];
});

test('only explicit snmp validation is reported as credential error', function (string $status, string $exception): void {
    $directory = sys_get_temp_dir() . '/kadupul-edit-result-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    $output = 'KADUPUL_EDIT_RESULT=' . json_encode(['status' => $status]) . "\n";
    file_put_contents($directory . '/bin/legacy-device-edit.php', '<?php echo ' . var_export($output, true) . '; exit(1);');
    try {
        $database = $this->createMock(DatabaseConnection::class);
        $editor = new LegacyDeviceEditor($database, new LegacyDeviceVisibility($database), $directory);
        $device = new Device(1, 'Device', 'router.invalid', '', true, '', '');
        expect(fn() => $editor->save(42, $device, $device->revision()))->toThrow(function (\Throwable $error) use (&$exception, &$status): void {
            expect($error::class)->toBe($exception)
                ->and(str_contains($error->getMessage(), 'stored credentials'))->toBe($status === 'snmp_invalid');
        }, message: 'Worker rejection accepted');
    } finally {
        unlink($directory . '/bin/legacy-device-edit.php');
        rmdir($directory . '/bin');
        rmdir($directory);
    }
})->with('rejected results');
