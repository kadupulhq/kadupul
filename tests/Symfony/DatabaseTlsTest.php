<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DatabaseTls;

use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\DatabaseTls;
use Kadupul\Platform\Infrastructure\Legacy\InstallationDatabase;

/** @return array<string, mixed> */
function config(bool $ssl, string $ca = '', string $cert = '', string $key = ''): array
{
    return ['ssl' => $ssl, 'ssl_ca' => $ca, 'ssl_cert' => $cert, 'ssl_key' => $key];
}

test('no options without tls', function (): void {
    expect(DatabaseTls::options(config(false, '/ca.pem')))->toBe([]);
});

test('tls without a certificate authority is refused', function (): void {
    $this->expectExceptionMessage('Database TLS requires a CA certificate.');
    DatabaseTls::options(config(true));
});

test('tls always verifies the server', function (): void {
    expect(DatabaseTls::options(config(true, '/ca.pem', '', '/k.pem')))->toBe([\Pdo\Mysql::ATTR_SSL_CA => '/ca.pem', \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true]);
});

test('client certificate carries its key', function (): void {
    expect(DatabaseTls::options(config(true, '/ca.pem', '/c.pem', '/k.pem')))->toBe([\Pdo\Mysql::ATTR_SSL_CA => '/ca.pem', \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true, \Pdo\Mysql::ATTR_SSL_CERT => '/c.pem', \Pdo\Mysql::ATTR_SSL_KEY => '/k.pem']);
});

test('pdo path refuses tls without a certificate authority before connecting', function (): void {
    $configuration = new class implements LegacyConfiguration {
        #[\Override]
        public function values(): array
        {
            return ['host' => '127.0.0.1', 'port' => 1, 'database' => 'kadupul', 'username' => 'u', 'password' => 'p', 'ssl' => true, 'ssl_ca' => '', 'ssl_cert' => '', 'ssl_key' => ''];
        }
    };
    $this->expectExceptionMessage('Database TLS requires a CA certificate.');
    (new InstallationDatabase($configuration))->get();
});
