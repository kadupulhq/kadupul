<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceCollectorWorker;

use Kadupul\Inventory\Domain\DeviceCollectorAssignment;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceCollectorAssignments;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceVisibility;
use Kadupul\Platform\Contract\DatabaseConnection;

dataset('executables', function (): array {
    return [[true, '{"status":"ok"}', false], [false, '{"status":"ok"}', true], [true, '{malformed-json}', true], [true, '{"status":[]}', true], [true, '"ok"', true], [true, 'null', true], [true, 'true', true], [true, '42', true], [true, '[]', true]];
});

test('configured executable and worker result failures', function (bool $available, string $result, bool $failed): void {
    $directory = sys_get_temp_dir() . '/kadupul-collector-worker-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    file_put_contents($directory . '/bin/legacy-device-collector.php', '<?php echo ' . var_export('KADUPUL_COLLECTOR_RESULT=' . $result, true) . ';');
    try {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', '  ' . ($available ? PHP_BINARY : $directory . '/missing php executable') . '  ']);
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $adapter = new LegacyDeviceCollectorAssignments($database, new LegacyDeviceVisibility($database), $directory);
        $assignment = new DeviceCollectorAssignment(1, 'Device', 1, 0);
        if ($failed) {
            // Ignoring the configured path would incorrectly run the successful
            // stub through PHP_BINDIR/php instead of rejecting the missing binary.
            $this->expectException(\RuntimeException::class);
        }
        $adapter->save(1, $assignment, $assignment->revision());
        expect(true)->toBeTrue();
    } finally {
        unlink($directory . '/bin/legacy-device-collector.php');
        rmdir($directory . '/bin');
        rmdir($directory);
    }
})->with('executables');
