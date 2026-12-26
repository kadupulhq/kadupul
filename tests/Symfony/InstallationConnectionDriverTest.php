<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallationConnectionDriver;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Exception as DriverFailure;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySqlDriver;
use Kadupul\Platform\Infrastructure\Doctrine\InstallationConnectionDriver;
use Kadupul\Platform\Infrastructure\Doctrine\MainDatabaseNotConfigured;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Tests\FailureTrace;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

require_once __DIR__ . '/FailureTrace.php';

beforeEach(function (): void {
    $this->seen = null;
    $this->root = sys_get_temp_dir() . '/kadupul-dbal-' . bin2hex(random_bytes(8));
    mkdir($this->root . '/include', 0700, true);
});

afterEach(function (): void {
    (new Filesystem())->remove($this->root);
});

function driver(string $config): InstallationConnectionDriver
{
    file_put_contents(test()->root . '/include/config.php', "<?php\n\$database_type = 'mysql';\n\$database_default = 'kadupul';\n\$database_hostname = 'local.db';\n\$database_port = 3307;\n\$database_username = 'u';\n\$database_password = 'local-secret';\n" . $config);
    $inner = test()->createMock(Driver::class);
    $inner->method('connect')->willReturnCallback(function (array $params): DriverConnection {
        test()->seen = $params;

        return test()->createMock(DriverConnection::class);
    });

    return new InstallationConnectionDriver($inner, fn(): InstallationConfiguration => new InstallationConfiguration(test()->root));
}

test('local target fills credentials and strips the marker', function (): void {
    driver('')->connect(['driver' => 'pdo_mysql', 'driverOptions' => ['kadupul_target' => 'local']]);
    expect([$this->seen['host'], $this->seen['port'], $this->seen['dbname'], $this->seen['user'], $this->seen['charset']])->toBe(['local.db', 3307, 'kadupul', 'u', 'utf8mb4'])
        ->and($this->seen['password'] === 'local-secret')->toBeTrue();
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('kadupul_target', $this->seen['driverOptions']);
    expect($this->seen['driverOptions'][\PDO::ATTR_EMULATE_PREPARES])->toBeFalse();
});

test('main on a collector uses the remote database', function (): void {
    driver("\$poller_id = 3;\n\$rdatabase_type = 'mysql';\n\$rdatabase_default = 'main';\n\$rdatabase_hostname = 'main.db';\n\$rdatabase_username = 'ru';\n\$rdatabase_password = 'main-secret';\n")->connect(['driverOptions' => ['kadupul_target' => 'main']]);
    expect([$this->seen['host'], $this->seen['dbname'], $this->seen['user']])->toBe(['main.db', 'main', 'ru']);
});

test('missing main fails only when connecting', function (): void {
    $driver = driver("\$poller_id = 3;\n");
    $this->expectException(MainDatabaseNotConfigured::class);
    $this->expectExceptionMessage('Main database is not configured.');
    $driver->connect(['driverOptions' => ['kadupul_target' => 'main']]);
});

test('web target honours the read only user', function (): void {
    driver("\$database_read_username = 'reader';\n\$database_read_password = 'read-secret';\n")->connect(['driverOptions' => ['kadupul_target' => 'web']]);
    expect($this->seen['user'])->toBe('reader')
        ->and($this->seen['password'] === 'read-secret')->toBeTrue();
});

test('web target falls back to the installation user', function (): void {
    driver('')->connect(['driverOptions' => ['kadupul_target' => 'web']]);
    expect([$this->seen['host'], $this->seen['dbname'], $this->seen['user']])->toBe(['local.db', 'kadupul', 'u'])
        ->and($this->seen['password'] === 'local-secret')->toBeTrue();
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('kadupul_target', $this->seen['driverOptions']);
});

test('web target on a collector ignores the read only user', function (): void {
    // values() on a collector checks both databases before it returns, so
    // the test seeds the resolved configuration it would have cached.
    $request = new Request();
    $request->attributes->set('_route', 'inventory_sites');
    $requests = new RequestStack();
    $requests->push($request);
    $configuration = new InstallationConfiguration($this->root, $requests);
    (new \ReflectionProperty(InstallationConfiguration::class, 'configuration'))->setValue($configuration, [
        'collector_id' => 3, 'host' => 'main.db', 'port' => 3306, 'database' => 'main', 'username' => 'ru', 'password' => 'main-secret',
        'read_username' => 'reader', 'read_password' => 'read-secret', 'ssl' => false, 'ssl_key' => '', 'ssl_cert' => '', 'ssl_ca' => '',
    ]);
    $inner = $this->createMock(Driver::class);
    $inner->method('connect')->willReturnCallback(function (array $params): DriverConnection {
        $this->seen = $params;

        return $this->createMock(DriverConnection::class);
    });
    (new InstallationConnectionDriver($inner, fn(): InstallationConfiguration => $configuration))->connect(['driverOptions' => ['kadupul_target' => 'web']]);
    expect([$this->seen['host'], $this->seen['dbname'], $this->seen['user']])->toBe(['main.db', 'main', 'ru'])
        ->and($this->seen['password'] === 'main-secret')->toBeTrue();
});

test('web target rejects a half configured read only user', function (string $config): void {
    expect(fn() => driver($config)->connect(['driverOptions' => ['kadupul_target' => 'web']]))->toThrow(function (\RuntimeException $exception): void {
        // Compare without assertSame so a failure cannot print the password.
        expect($exception->getMessage() === 'Incomplete read-only database credentials.')->toBeTrue('Unexpected exception message.')
            ->and(str_contains($exception->getMessage(), 'read-secret'))->toBeFalse('The exception message contains the password.');
    }, message: 'Incomplete read-only credentials were accepted.');
    expect($this->seen)->toBeNull();
})->with('half configured read only users');

dataset('half configured read only users', function (): iterable {
    yield 'username only' => ["\$database_read_username = 'reader';\n"];
    yield 'password only' => ["\$database_read_password = 'read-secret';\n"];
});

test('web target rejects an unsafe database name', function (): void {
    $driver = driver("\$database_default = 'kadupul;charset=latin1';\n");
    $this->expectExceptionMessage('Invalid database configuration.');
    $driver->connect(['driverOptions' => ['kadupul_target' => 'web']]);
});

test('unknown target is rejected without reaching the driver', function (): void {
    $driver = driver('');
    expect(fn() => $driver->connect(['driverOptions' => ['kadupul_target' => 'replica']]))->toThrow(function (\RuntimeException $exception): void {
        expect($exception->getMessage())->toBe('Invalid database configuration.');
    }, message: 'An unknown target was accepted.');
    expect($this->seen)->toBeNull();
});

test('tls requires a certificate authority', function (): void {
    $driver = driver("\$database_ssl = true;\n");
    $this->expectExceptionMessage('Database TLS requires a CA certificate.');
    $driver->connect(['driverOptions' => ['kadupul_target' => 'local']]);
});

test('tls options are applied', function (): void {
    driver("\$database_ssl = true;\n\$database_ssl_ca = '/ca.pem';\n\$database_ssl_cert = '/c.pem';\n\$database_ssl_key = '/k.pem';\n")->connect(['driverOptions' => ['kadupul_target' => 'local']]);
    expect($this->seen['driverOptions'][\Pdo\Mysql::ATTR_SSL_CA])->toBe('/ca.pem')
        ->and($this->seen['driverOptions'][\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT])->toBeTrue()
        ->and($this->seen['driverOptions'][\Pdo\Mysql::ATTR_SSL_CERT])->toBe('/c.pem')
        ->and($this->seen['driverOptions'][\Pdo\Mysql::ATTR_SSL_KEY])->toBe('/k.pem');
});

test('unsafe host is rejected', function (): void {
    $driver = driver("\$database_hostname = 'x;charset=latin1';\n");
    $this->expectExceptionMessage('Invalid database configuration.');
    $driver->connect(['driverOptions' => ['kadupul_target' => 'local']]);
});

test('connection without a marker is passed through untouched', function (): void {
    driver('')->connect(['host' => 'other', 'driverOptions' => []]);
    expect($this->seen['host'])->toBe('other');
});

test('failed connection trace omits password', function (): void {
    // Argument capture must be on, or the trace would be clean with or
    // without the attribute and the test would prove nothing.
    $previous = ini_set('zend.exception_ignore_args', '0');
    $secret = 'kadupul-trace-' . bin2hex(random_bytes(8));
    file_put_contents($this->root . '/include/config.php', "<?php\n\$database_type = 'mysql';\n\$database_default = 'kadupul';\n\$database_hostname = '127.0.0.1';\n\$database_port = 1;\n\$database_username = 'u';\n\$database_password = '$secret';\n");
    $driver = new InstallationConnectionDriver(new MySqlDriver(), fn(): InstallationConfiguration => new InstallationConfiguration($this->root));
    try {
        $driver->connect(['driverOptions' => ['kadupul_target' => 'local']]);
        $this->fail('Connecting to an unused port must fail.');
    } catch (DriverFailure $e) {
        for ($failure = $e; $failure !== null; $failure = $failure->getPrevious()) {
            expect(FailureTrace::printed($failure))->not->toContain($secret);
        }
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previous);
    }
});
