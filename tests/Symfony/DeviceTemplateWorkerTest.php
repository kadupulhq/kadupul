<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceTemplateWorker;

use Kadupul\Inventory\Domain\DeviceTemplateAssignment;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceTemplateAssignments;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceVisibility;
use Kadupul\Platform\Contract\DatabaseConnection;

dataset('executables', function (): array {
    return [[true, '{"status":"ok"}', false], [false, '{"status":"ok"}', true], [true, '{malformed-json}', true], [true, '{"status":[]}', true], [true, '"ok"', true], [true, 'null', true], [true, 'true', true], [true, '42', true], [true, '[]', true]];
});

test('configured executable and worker result failures', function (bool $available, string $result, bool $failed): void {
    $directory = sys_get_temp_dir() . '/kadupul-template-worker-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    file_put_contents($directory . '/bin/legacy-device-template.php', '<?php echo ' . var_export('KADUPUL_TEMPLATE_RESULT=' . $result, true) . ';');
    try {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', '  ' . ($available ? PHP_BINARY : $directory . '/missing php executable') . '  ']);
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $adapter = new LegacyDeviceTemplateAssignments($database, new LegacyDeviceVisibility($database), $directory);
        $assignment = new DeviceTemplateAssignment(1, 'Device', 0, 1);
        if ($failed) {
            // Ignoring the configured path would incorrectly run the successful
            // stub through PHP_BINDIR/php instead of rejecting the missing binary.
            $this->expectException(\RuntimeException::class);
        }
        $adapter->save(1, $assignment, $assignment->revision());
        expect(true)->toBeTrue();
    } finally {
        unlink($directory . '/bin/legacy-device-template.php');
        rmdir($directory . '/bin');
        rmdir($directory);
    }
})->with('executables');

test('adapter sends a fresh trusted correlation identifier', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-template-worker-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    file_put_contents($directory . '/bin/legacy-device-template.php', '<?php file_put_contents(__DIR__ . "/commands", stream_get_contents(STDIN) . "\\n", FILE_APPEND); echo "KADUPUL_TEMPLATE_RESULT=" . json_encode(["status" => "ok"]);');
    try {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE settings (name TEXT, value TEXT); INSERT INTO settings VALUES ('path_php_binary', '')");
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $adapter = new LegacyDeviceTemplateAssignments($database, new LegacyDeviceVisibility($database), $directory);
        $assignment = new DeviceTemplateAssignment(3, 'Device', 0, 1);
        $adapter->save(42, $assignment, $assignment->revision());
        $adapter->save(42, $assignment, $assignment->revision());
        $commands = array_map(static fn(string $line): array => json_decode($line, true, 8, JSON_THROW_ON_ERROR), file($directory . '/bin/commands', FILE_IGNORE_NEW_LINES));
        expect($commands)->toHaveCount(2);
        foreach ($commands as $command) {
            expect(array_keys($command))->toBe(['correlation_id', 'actor', 'id', 'template_id', 'revision'])
                ->and($command['correlation_id'])->toMatch('/^[a-f0-9]{32}$/D');
        }
        expect($commands[1]['correlation_id'])->not->toBe($commands[0]['correlation_id']);
    } finally {
        @unlink($directory . '/bin/commands');
        unlink($directory . '/bin/legacy-device-template.php');
        rmdir($directory . '/bin');
        rmdir($directory);
    }
});
