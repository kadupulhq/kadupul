<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Kernel;

trait DoctrineConnectionPlatformFixture
{
    use RestoresErrorHandlers;
}

pest()->use(DoctrineConnectionPlatformFixture::class);

/**
 * Without a configured charset, DoctrineBundle's ConnectionFactory asks
 * the driver for a platform using an empty server version, which DBAL
 * reads as MySQL < 8 and reports as a deprecation on every boot.
 */
test('building the connections does not probe an unknown platform version', function (): void {
    $messages = [];
    set_error_handler(static function (int $level, string $message) use (&$messages): bool {
        if ($level === E_USER_DEPRECATED) {
            $messages[] = $message;

            return true;
        }

        return false;
    });
    $kernel = new Kernel('test', true);
    $kernel->boot();
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        foreach (['local', 'main', 'web'] as $name) {
            $connection = $container->get('doctrine.dbal.' . $name . '_connection');
            expect($connection)->toBeInstanceOf(Connection::class);
            expect($connection->getParams()['charset'])->toBe('utf8mb4', $name);
        }
    } finally {
        $kernel->shutdown();
        restore_error_handler();
    }
    expect(array_values(array_filter($messages, static fn(string $m): bool => str_contains($m, 'MySQL < 8'))))->toBe([]);
});
