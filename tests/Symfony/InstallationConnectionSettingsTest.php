<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\InstallationConnectionSettings;

use Doctrine\DBAL\Driver;
use Kadupul\Platform\Infrastructure\Doctrine\InstallationConnectionDriver;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Symfony\Component\Filesystem\Filesystem;

// config.php is operator-written PHP, so a setting can have any shape.

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/kadupul-dbal-settings-' . bin2hex(random_bytes(8));
    mkdir($this->root . '/include', 0700, true);
});

afterEach(function (): void {
    (new Filesystem())->remove($this->root);
});

dataset('unusable settings', function (): iterable {
    yield 'a user that is a list' => ["\$database_username = ['u'];\n", 'local'];
    yield 'a port that is a list' => ["\$database_port = [3306];\n", 'local'];
    yield 'a marker that is not a name' => ['', 1];
});

test('a setting of the wrong shape never reaches the driver', function (string $config, mixed $target): void {
    file_put_contents($this->root . '/include/config.php', "<?php\n\$database_type = 'mysql';\n\$database_default = 'kadupul';\n\$database_hostname = 'local.db';\n" . $config);
    $inner = $this->createMock(Driver::class);
    $inner->expects($this->never())->method('connect');
    $driver = new InstallationConnectionDriver($inner, fn(): InstallationConfiguration => new InstallationConfiguration($this->root));

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Invalid database configuration.');
    $driver->connect(['driverOptions' => ['kadupul_target' => $target]]);
})->with('unusable settings');
