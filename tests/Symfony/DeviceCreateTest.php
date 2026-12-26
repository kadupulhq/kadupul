<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceCreate;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\CreateDevice;
use Kadupul\Inventory\Application\Port\DeviceCreator;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\NewDevice;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

test('creation normalizes and keeps configured secrets out of payload', function (): void {
    $device = new NewDevice(['description' => ' 東京 ', 'hostname' => '127.0.0.1', 'site_id' => 3]);
    expect($device->fields['description'])->toBe('東京')
        ->and($device->fields['site_id'])->toBe('3')
        ->and($device->fields['use_default_credentials'])->toBeTrue()
        ->and($device->fields['snmp_community'])->toBe('');
    $secure = new NewDevice(['description' => 'V3', 'hostname' => '::1', 'snmp_version' => '3', 'snmp_username' => 'operator', 'snmp_auth_protocol' => 'SHA256', 'snmp_priv_protocol' => 'AES', 'use_default_credentials' => false, 'snmp_password' => 'fixture-auth', 'snmp_priv_passphrase' => 'fixture-privacy']);
    expect($secure->fields['snmp_auth_protocol'])->toBe('SHA256');
});

dataset('invalid fields', function (): iterable {
    foreach (['description' => ['', str_repeat('東', 151), "a\0b"], 'hostname' => ['', 'https://example.invalid'], 'enabled' => ['on'], 'poller_id' => ['0', '65536'], 'snmp_port' => ['-1', '65536'], 'device_threads' => ['256'], 'snmp_version' => ['4'], 'bulk_walk_size' => ['-2','61'], 'snmp_password' => ['must-not-be-ignored'], 'site_id' => ['1 OR 1=1'], 'snmp_auth_protocol' => ['invalid'], 'notes' => [[1], "\xff"]] as $field => $values) {
        foreach ($values as $index => $value) {
            yield $field . $index => [[$field => $value]];
        }
    }
    yield 'credential choice as text' => [['use_default_credentials' => '1']];
    yield 'unexpected id' => [['id' => '42']];
    yield 'v3 needs user' => [['snmp_version' => '3', 'use_default_credentials' => false]];
    yield 'v3 privacy needs auth' => [['snmp_version' => '3', 'snmp_username' => 'x', 'snmp_priv_protocol' => 'AES']];
    yield 'v3 short passphrase' => [['snmp_version' => '3', 'snmp_username' => 'x', 'snmp_auth_protocol' => 'SHA', 'use_default_credentials' => false, 'snmp_password' => 'short']];
});

test('configured username is resolved only in the worker', function (): void {
    $device = new NewDevice(['description' => 'V3', 'hostname' => '::1', 'snmp_version' => '3']);
    expect($device->fields['snmp_username'])->toBe('');
    $resolved = (new \Kadupul\Inventory\Infrastructure\Legacy\DeviceCreationCredentials())->resolve($device, static fn(string $key): string => $key === 'snmp_username' ? 'stored-operator' : 'fixture-secret');
    expect($resolved->fields['snmp_username'])->toBe('stored-operator')
        ->and($resolved->fields['use_default_credentials'])->toBeFalse()
        ->and($device->fields['snmp_username'])->toBe('');
});

test('explicit username is not overwritten by configured default', function (): void {
    $device = new NewDevice(['description' => 'V3', 'hostname' => '::1', 'snmp_version' => '3', 'snmp_username' => 'device-operator']);
    $resolved = (new \Kadupul\Inventory\Infrastructure\Legacy\DeviceCreationCredentials())->resolve($device, static function (string $key): string {
        expect($key)->not->toBe('snmp_username');
        return 'fixture-secret';
    });
    expect($resolved->fields['snmp_username'])->toBe('device-operator');
});

test('missing configured username fails before persistence', function (): void {
    $device = new NewDevice(['description' => 'V3', 'hostname' => '::1', 'snmp_version' => '3']);
    $this->expectException(\InvalidArgumentException::class);
    (new \Kadupul\Inventory\Infrastructure\Legacy\DeviceCreationCredentials())->resolve($device, static fn(string $key): string => '');
});

test('explicit credentials never read stored defaults', function (): void {
    $device = new NewDevice(['description' => 'V3', 'hostname' => '::1', 'snmp_version' => '3', 'snmp_username' => 'device-operator', 'use_default_credentials' => false]);
    $resolved = (new \Kadupul\Inventory\Infrastructure\Legacy\DeviceCreationCredentials())->resolve($device, static function (): never {
        test()->fail('Explicit credentials must not read configured secrets');
    });
    expect($resolved)->toBe($device);
});

test('invalid data cannot reach persistence', function (array $fields): void {
    $creator = $this->createMock(DeviceCreator::class);
    $creator->expects($this->never())->method('create');
    $this->expectException(\InvalidArgumentException::class);
    (new CreateDevice(access(), $creator))(array_replace(['description' => 'Valid', 'hostname' => 'localhost'], $fields));
})->with('invalid fields');

test('use case passes actor and validated data to port', function (): void {
    $creator = $this->createMock(DeviceCreator::class);
    $creator->expects($this->once())->method('create')->with(42, $this->callback(static fn(NewDevice $device): bool => $device->fields['description'] === 'Tokyo'))->willReturn(7);
    expect((new CreateDevice(access(), $creator))(['description' => ' Tokyo ', 'hostname' => 'localhost']))->toBe(7);
});

test('unauthorized creation does not reach port', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(null);
    $creator = $this->createMock(DeviceCreator::class);
    $creator->expects($this->never())->method('create');
    $this->expectException(InventoryAccessDenied::class);
    (new CreateDevice($access, $creator))(['description' => 'Denied', 'hostname' => 'localhost']);
});

function access(): ConsoleAccess
{
    $access = test()->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);

    return $access;
}

dataset('requests', function (): iterable {
    yield 'success' => ['success', 303];
    yield 'legacy zero ping' => ['legacy', 303];
    yield 'extra field' => ['extra', 422];
    yield 'invalid name' => ['invalid', 422];
    yield 'secret is not reflected' => ['secret', 422];
    yield 'invalid reference' => ['reference', 422];
    yield 'missing csrf' => ['csrf', 422];
    yield 'revoked at persistence' => ['revoked', 403];
    yield 'uncertain write' => ['failure', 502];
});

test('symfony form routes only validated authorized posts', function (string $mode, int $expected): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->set(ConsoleAccess::class, access());
        $preference = $this->createMock(\Kadupul\IdentityAccess\Contract\LocalePreference::class);
        $preference->method('preferredLocale')->willReturn('fr');
        $container->set(\Kadupul\IdentityAccess\Contract\LocalePreference::class, $preference);
        $configuration = $this->createMock(\Kadupul\Platform\Contract\LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['forced_locale' => 'fr']);
        $container->set(\Kadupul\Platform\Contract\LegacyConfiguration::class, $configuration);
        $db = new \PDO('sqlite::memory:');
        $db->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $database = $this->createMock(\Kadupul\Platform\Contract\DatabaseConnection::class);
        $database->method('get')->willReturn($db);
        $container->set(\Kadupul\Platform\Contract\DatabaseConnection::class, $database);
        $catalog = $this->createMock(\Kadupul\Inventory\Application\Port\DeviceCreationCatalog::class);
        $defaults = array_replace(NewDevice::DEFAULTS, ['host_template_id' => 0, 'site_id' => 0, 'poller_id' => 1, 'ping_method' => $mode === 'legacy' ? '0' : '1']);
        $catalog->method('choices')->willReturn(new \Kadupul\Inventory\Application\Query\DeviceCreationChoices($defaults, [2 => 'Template'], [3 => 'Site'], [1 => 'Main']));
        $container->set(\Kadupul\Inventory\Application\Port\DeviceCreationCatalog::class, $catalog);
        $creator = $this->createMock(DeviceCreator::class);
        if ($mode === 'revoked') {
            $creator->expects($this->once())->method('create')->willThrowException(new InventoryAccessDenied(false));
        } elseif ($mode === 'failure') {
            $creator->expects($this->once())->method('create')->willThrowException(new \RuntimeException('private-sql-host'));
        } elseif (in_array($mode, ['success', 'legacy'], true)) {
            $creator->expects($this->once())->method('create')->with(42, $this->callback(static fn(NewDevice $device): bool => !$device->fields['enabled'] && $device->fields['use_default_credentials'] && ($mode !== 'legacy' || $device->fields['ping_method'] === '0')))->willReturn(7);
        } else {
            $creator->expects($this->never())->method('create');
        }
        $container->set(DeviceCreator::class, $creator);
        if ($mode === 'success') {
            $page = $kernel->handle(Request::create('/inventory/devices/new?host_template_id=2'));
            expect($page->getStatusCode())->toBe(200)
                ->and($page->getContent())->toContain('value="2" selected="selected">Template');
            foreach (['999', '-1', 'bogus', '2&host_template_id[]=2'] as $invalidTemplate) {
                expect($kernel->handle(Request::create('/inventory/devices/new?host_template_id=' . $invalidTemplate))->getStatusCode())->toBe(400);
            }
        }
        $token = $container->get(CsrfTokenManagerInterface::class)->getToken('inventory_device_create')->getValue();
        $data = array_replace(NewDevice::DEFAULTS, ['description' => $mode === 'invalid' ? '' : 'Tokyo', 'hostname' => '127.0.0.1', 'enabled' => '0', 'use_default_credentials' => '1', '_token' => $token]);
        if ($mode === 'legacy') {
            $data['ping_method'] = '0';
            $page = $kernel->handle(Request::create('/inventory/devices/new', 'GET', [], ['Cacti' => 'fixture']));
            expect($page->getStatusCode())->toBe(200)
                ->and($page->getContent())->toContain('value="0" selected="selected">Non configuré (historique)');
        }
        if ($mode === 'extra') {
            $data['id'] = '99';
        }
        if ($mode === 'secret') {
            $data['snmp_community'] = 'private-submitted-secret';
        }
        if ($mode === 'reference') {
            $data['poller_id'] = '99';
        }
        if ($mode === 'csrf') {
            unset($data['_token']);
        }
        $request = Request::create('/inventory/devices/new', 'POST', ['device_create' => $data], ['Cacti' => 'fixture']);
        if ($mode !== 'csrf') {
            $request->headers->set('Origin', 'http://localhost');
        }
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe($expected, substr(strip_tags($response->getContent()), 0, 900))
            ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($response->getContent())->not->toContain('private-sql-host')
            ->and($response->getContent())->not->toContain('private-submitted-secret');
        if ($expected === 422) {
            expect($response->getContent())->toContain('<html lang="fr">')
                ->and($response->getContent())->toContain('Créer l’appareil');
        }
        if ($mode === 'success') {
            expect($response->headers->get('Location'))->toContain('/inventory/devices?');
        }
    } finally {
        $kernel->shutdown();
    }
})->with('requests');

test('catalog never loads secrets and falls back from missing references', function (): void {
    $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach (['CREATE TABLE settings (name TEXT COLLATE NOCASE,value TEXT)', 'CREATE TABLE host_template (id INTEGER,name TEXT)', 'CREATE TABLE sites (id INTEGER,name TEXT)', 'CREATE TABLE poller (id INTEGER,name TEXT,disabled TEXT)'] as $table) {
        $db->executeStatement($table);
    }
    $db->executeStatement("INSERT INTO settings VALUES ('snmp_username','private-fixture'),('snmp_community','private-fixture'),('snmp_password','private-fixture'),('snmp_priv_passphrase','private-fixture'),('default_template','99'),('default_site','3'),('default_poller','9'),('snmp_version','1')");
    // The server collation matches this name too, but it is not the setting.
    $db->executeStatement("INSERT INTO settings VALUES ('PING_TIMEOUT','9999')");
    $db->executeStatement("INSERT INTO sites VALUES (3,'Tokyo')");
    $db->executeStatement("INSERT INTO poller VALUES (1,'Main',''),(9,'Disabled','on')");
    $db->executeStatement("INSERT INTO host_template VALUES (2,'Template')");
    $choices = (new \Kadupul\Inventory\Infrastructure\Persistence\DoctrineDeviceCreationCatalog($db))->choices();
    expect($choices->defaults['host_template_id'])->toBe(0)
        ->and($choices->defaults['site_id'])->toBe(3)
        ->and($choices->defaults['poller_id'])->toBe(1)
        ->and($choices->defaults['snmp_version'])->toBe('1')
        ->and($choices->pollers)->toBe([1 => 'Main'])
        ->and($choices->defaults['snmp_auth_protocol'])->toBe('MD5')
        ->and($choices->defaults['snmp_priv_protocol'])->toBe('DES')
        ->and($choices->defaults['ping_method'])->toBe('2');
    expect($choices->defaults['ping_timeout'])->toBe('400')
        ->and($choices->defaults['ping_retries'])->toBe('1')
        ->and(json_encode($choices))->not->toContain('private-fixture')
        ->and($choices->defaults['snmp_username'])->toBe('');
    $db->executeStatement("DELETE FROM settings WHERE name = 'default_site'");
    $db->executeStatement("INSERT INTO sites VALUES (1,'Default')");
    $catalog = new \Kadupul\Inventory\Infrastructure\Persistence\DoctrineDeviceCreationCatalog($db);
    expect($catalog->choices()->defaults['site_id'])->toBe(1);
    $db->executeStatement("INSERT INTO settings VALUES ('default_site','')");
    expect($catalog->choices()->defaults['site_id'])->toBe(0);
});

test('unauthorized preparation does not read catalog', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(null);
    $catalog = $this->createMock(\Kadupul\Inventory\Application\Port\DeviceCreationCatalog::class);
    $catalog->expects($this->never())->method('choices');
    $this->expectException(InventoryAccessDenied::class);
    (new \Kadupul\Inventory\Application\Query\PrepareDeviceCreation($access, $catalog))();
});

test('worker uses default cli when configured path is empty', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-create-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    file_put_contents($directory . '/bin/legacy-device-create.php', '<?php echo "KADUPUL_CREATE_RESULT=" . json_encode(["status" => "ok", "id" => 7]);');
    try {
        $db = new \PDO('sqlite::memory:');
        $db->exec("CREATE TABLE settings (name TEXT,value TEXT); INSERT INTO settings VALUES ('path_php_binary', '  ')");
        $database = $this->createMock(\Kadupul\Platform\Contract\DatabaseConnection::class);
        $database->method('get')->willReturn($db);
        $creator = new \Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceCreator($directory, $database);
        expect($creator->create(42, new NewDevice(['description' => 'Test', 'hostname' => 'localhost'])))->toBe(7);
    } finally {
        unlink($directory . '/bin/legacy-device-create.php');
        rmdir($directory . '/bin');
        rmdir($directory);
    }
});

test('adapter sends a fresh trusted correlation identifier', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-create-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    file_put_contents($directory . '/bin/legacy-device-create.php', '<?php file_put_contents(__DIR__ . "/commands", stream_get_contents(STDIN) . "\\n", FILE_APPEND); echo "KADUPUL_CREATE_RESULT=" . json_encode(["status" => "ok", "id" => 7]);');
    try {
        $db = new \PDO('sqlite::memory:');
        $db->exec("CREATE TABLE settings (name TEXT,value TEXT); INSERT INTO settings VALUES ('path_php_binary', '')");
        $database = $this->createMock(\Kadupul\Platform\Contract\DatabaseConnection::class);
        $database->method('get')->willReturn($db);
        $creator = new \Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceCreator($directory, $database);
        foreach ([1, 2] as $attempt) {
            $creator->create(42, new NewDevice(['description' => 'Test ' . $attempt, 'hostname' => 'localhost']));
        }
        $commands = array_map(static fn(string $line): array => json_decode($line, true, 16, JSON_THROW_ON_ERROR), file($directory . '/bin/commands', FILE_IGNORE_NEW_LINES));
        expect($commands)->toHaveCount(2);
        foreach ($commands as $command) {
            expect(array_keys($command))->toBe(['correlation_id', 'actor', 'fields'])
                ->and($command['correlation_id'])->toMatch('/^[a-f0-9]{32}$/D');
        }
        expect($commands[1]['correlation_id'])->not->toBe($commands[0]['correlation_id']);
    } finally {
        @unlink($directory . '/bin/commands');
        unlink($directory . '/bin/legacy-device-create.php');
        rmdir($directory . '/bin');
        rmdir($directory);
    }
});

dataset('worker results', function (): iterable {
    yield 'missing configured executable' => ['', 1, \RuntimeException::class, true];
    yield 'lost acknowledgement' => ['', 1, \RuntimeException::class];
    yield 'malformed acknowledgement' => ['KADUPUL_CREATE_RESULT={broken}', 0, \RuntimeException::class];
    yield 'nonzero with success' => ['KADUPUL_CREATE_RESULT={"status":"ok","id":7}', 1, \RuntimeException::class];
    yield 'denied' => ['KADUPUL_CREATE_RESULT={"status":"denied"}', 1, InventoryAccessDenied::class];
    yield 'invalid references' => ['KADUPUL_CREATE_RESULT={"status":"invalid"}', 1, \InvalidArgumentException::class];
});

test('worker failures are sanitized and never retried', function (string $output, int $exit, string $error, bool $missingBinary = false): void {
    $directory = sys_get_temp_dir() . '/kadupul-create-' . bin2hex(random_bytes(8));
    mkdir($directory . '/bin', 0700, true);
    file_put_contents($directory . '/bin/legacy-device-create.php', '<?php file_put_contents(__DIR__ . "/calls", "called\\n", FILE_APPEND); fwrite(STDERR, "private-worker-secret"); echo ' . var_export($output, true) . '; exit(' . $exit . ');');
    try {
        $db = new \PDO('sqlite::memory:');
        $db->exec('CREATE TABLE settings (name TEXT,value TEXT)');
        // Exercise the configured executable, including spaces in its path.
        symlink(PHP_BINARY, $directory . '/configured php');
        $db->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_php_binary', $directory . ($missingBinary ? '/missing php' : '/configured php')]);
        $database = $this->createMock(\Kadupul\Platform\Contract\DatabaseConnection::class);
        $database->method('get')->willReturn($db);
        $creator = new \Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceCreator($directory, $database);
        expect(fn() => $creator->create(42, new NewDevice(['description' => 'Test', 'hostname' => 'localhost'])))->toThrow(function (\Exception $failure) use (&$error): void {
            expect($failure)->toBeInstanceOf($error)
                ->and($failure->getMessage())->not->toContain('private-worker-secret');
        }, message: 'Expected sanitized failure');
        if ($missingBinary) {
            expect($directory . '/bin/calls')->not->toBeFile();
        } else {
            expect(file_get_contents($directory . '/bin/calls'))->toBe("called\n");
        }
    } finally {
        unlink($directory . '/configured php');
        if (is_file($directory . '/bin/calls')) {
            unlink($directory . '/bin/calls');
        }
        unlink($directory . '/bin/legacy-device-create.php');
        rmdir($directory . '/bin');
        rmdir($directory);
    }
})->with('worker results');
