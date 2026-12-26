<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyBrowserAuthentication;

use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyBrowserAuthentication;
use Kadupul\IdentityAccess\Infrastructure\Legacy\NativeAuthenticationSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PDO;
use PDOException;
use PDOStatement;
use ReflectionClassConstant;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use ValueError;

use function Kadupul\Tests\isolated;

beforeEach(function (): void {
    $this->server = $_SERVER;
    $this->cookies = $_COOKIE;
    $_SERVER = ['REMOTE_ADDR' => '127.0.0.1'];
    $_COOKIE = [];
});

afterEach(function (): void {
    $_SERVER = $this->server;
    $_COOKIE = $this->cookies;
});

function authentication(Request $request, DatabaseConnection $connection, array $values = []): LegacyBrowserAuthentication
{
    if (!$request->attributes->has('_route')) {
        $request->attributes->set('_route', 'platform_about');
    }
    $requests = new RequestStack();
    $requests->push($request);
    $configuration = test()->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn($values + ['database_sessions' => false]);
    return new LegacyBrowserAuthentication($requests, $connection, $configuration, new NativeAuthenticationSession($configuration, $connection), test()->createMock(AuditTrail::class));
}

dataset('forged identities', function (): iterable {
    yield 'unverified native Basic header' => [['PHP_AUTH_USER' => 'account'], [], ['PHP_AUTH_USER' => 'account']];
    yield 'synthetic Basic' => [['PHP_AUTH_USER' => 'account'], [], []];
    yield 'client header' => [['HTTP_REMOTE_USER' => 'account'], [], ['HTTP_REMOTE_USER' => 'account']];
    yield 'synthetic remember cookie' => [[], ['cacti_remembers' => '9,0,token'], []];
    yield 'mismatched native Basic' => [['PHP_AUTH_USER' => 'account'], [], ['PHP_AUTH_USER' => 'different', 'REMOTE_USER' => 'account']];
    yield 'empty first server principal cannot fall back' => [['REMOTE_USER' => '', 'REDIRECT_REMOTE_USER' => 'account'], [], ['REMOTE_USER' => '', 'REDIRECT_REMOTE_USER' => 'account']];
});

test('unverified identity does not reach database', function (array $server, array $cookies, array $native): void {
    $_SERVER += $native;
    $request = Request::create('/about', 'GET', [], $cookies, [], $server + ['REMOTE_ADDR' => '127.0.0.1']);
    $database = $this->createMock(DatabaseConnection::class);
    $database->expects($this->never())->method('get');
    expect(authentication($request, $database)->restore())->toBeNull();
})->with('forged identities');

test('caller transaction remains owned and unchanged', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE caller (id INTEGER)');
    $pdo->beginTransaction();
    $pdo->exec('INSERT INTO caller VALUES (9)');
    $_SERVER['PHP_AUTH_USER'] = 'account';
    $_SERVER['REMOTE_USER'] = 'account';
    $request = Request::create('/about', 'GET', [], [], [], $_SERVER);
    $connection = $this->createMock(DatabaseConnection::class);
    $connection->method('get')->willReturn($pdo);
    try {
        authentication($request, $connection)->restore();
        $this->fail('An existing caller transaction must be refused.');
    } catch (RuntimeException $failure) {
        expect($failure->getMessage())->toBe('Browser authentication cannot own an existing transaction.')
            ->and($pdo->inTransaction())->toBeTrue()
            ->and((int) $pdo->query('SELECT id FROM caller')->fetchColumn())->toBe(9);
    } finally {
        $pdo->rollBack();
    }
});

dataset('remembered refusals', function (): iterable {
    yield 'empty token' => ['9,0,', 'on', '127.0.0.1', 'on', '', '1'];
    yield 'malformed realm' => ['9,invalid,token', 'on', '127.0.0.1', 'on', '', '1'];
    yield 'wrong realm' => ['9,2,token', 'on', '127.0.0.1', 'on', '', '1'];
    yield 'wrong token' => ['9,0,wrong', 'on', '127.0.0.1', 'on', '', '1'];
    yield 'wrong client IP' => ['9,0,token', 'on', '192.0.2.9', 'on', '', '1'];
    yield 'cache disabled' => ['9,0,token', '', '127.0.0.1', 'on', '', '1'];
    yield 'account disabled' => ['9,0,token', 'on', '127.0.0.1', '', '', '1'];
    yield 'account locked' => ['9,0,token', 'on', '127.0.0.1', 'on', 'on', '1'];
    yield 'auth policy disabled' => ['9,0,token', 'on', '127.0.0.1', 'on', '', '0'];
    yield 'auth policy malformed' => ['9,0,token', 'on', '127.0.0.1', 'on', '', 'oops'];
    // GHSA-xq26-f282-f998: a copied cookie must not outlive the 30-day cookie it came from.
    yield 'token older than the cookie lifetime' => ['9,0,token', 'on', '127.0.0.1', 'on', '', '1', '-31 days'];
});

test('refused remember token preserves credential', function (string $cookie, string $cache, string $host, string $enabled, string $locked, string $method, string $age = '-1 day'): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $statement = $pdo->prepare('INSERT INTO settings VALUES (?, ?)');
    foreach (['auth_method' => $method, 'auth_cache_enabled' => $cache, 'guest_user' => '3', 'force_https' => ''] as $name => $value) {
        $statement->execute([$name, $value]);
    }
    $pdo->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER, enabled TEXT, locked TEXT, password TEXT DEFAULT "", must_change_password TEXT DEFAULT "", password_change TEXT DEFAULT "")');
    $pdo->prepare('INSERT INTO user_auth(id,username,realm,enabled,locked) VALUES (9, ?, 0, ?, ?)')->execute(['account', $enabled, $locked]);
    $pdo->exec('CREATE TABLE user_auth_cache (id INTEGER PRIMARY KEY, user_id INTEGER, token TEXT, hostname TEXT, last_update TEXT)');
    $pdo->prepare("INSERT INTO user_auth_cache VALUES (1, 9, ?, ?, datetime('now', ?))")->execute([hash('sha512', 'token'), $host, $age]);
    $_COOKIE = ['cacti_remembers' => $cookie];
    $request = Request::create('/about', 'GET', [], $_COOKIE, [], $_SERVER);
    $connection = $this->createMock(DatabaseConnection::class);
    $connection->method('get')->willReturn($pdo);
    expect(authentication($request, $connection)->restore())->toBeNull()
        ->and($pdo->inTransaction())->toBeFalse()
        ->and((int) $pdo->query('SELECT COUNT(*) FROM user_auth_cache')->fetchColumn())->toBe(1);
})->with('remembered refusals');

test('forwarded address from untrusted peer cannot select remembered token', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $pdo->exec("INSERT INTO settings VALUES ('auth_method','1'),('auth_cache_enabled','on'),('guest_user','3'),('force_https','')");
    $pdo->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER, enabled TEXT, locked TEXT, password TEXT DEFAULT "", must_change_password TEXT DEFAULT "", password_change TEXT DEFAULT "")');
    $pdo->exec("INSERT INTO user_auth(id,username,realm,enabled,locked) VALUES (9, 'account', 0, 'on', '')");
    $pdo->exec('CREATE TABLE user_auth_cache (id INTEGER PRIMARY KEY, user_id INTEGER, token TEXT, hostname TEXT, last_update TEXT)');
    $pdo->prepare("INSERT INTO user_auth_cache VALUES (1, 9, ?, ?, datetime('now'))")->execute([hash('sha512', 'token'), '192.0.2.4']);
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.4';
    $_COOKIE = ['cacti_remembers' => '9,0,token'];
    $request = Request::create('/about', 'GET', [], $_COOKIE, [], $_SERVER);
    $connection = $this->createMock(DatabaseConnection::class);
    $connection->method('get')->willReturn($pdo);
    $values = ['proxy_headers' => ['HTTP_X_FORWARDED_FOR'], 'proxy_trusted_addresses' => ['192.0.2.10']];
    expect(authentication($request, $connection, $values)->restore())->toBeNull()
        ->and($pdo->inTransaction())->toBeFalse()
        ->and((int) $pdo->query('SELECT COUNT(*) FROM user_auth_cache')->fetchColumn())->toBe(1);
});

/** Cases shared with get_client_addr(); null here is false there. */
function nativeProxyAddresses(): iterable
{
    $proxy = ['192.0.2.10'];
    $xff = ['HTTP_X_FORWARDED_FOR'];
    yield 'no forwarding configured' => [[], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '192.0.2.4'], '127.0.0.1'];
    yield 'header without trusted proxy' => [$xff, [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '192.0.2.4'], '127.0.0.1'];
    yield 'untrusted peer' => [$xff, $proxy, ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'], '198.51.100.7'];
    yield 'legacy true from untrusted peer' => [true, [], ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'], '198.51.100.7'];
    yield 'trusted list not array' => [$xff, '192.0.2.10', ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'], '192.0.2.10'];
    yield 'cidr entry ignored' => [$xff, ['192.0.2.0/24', 42], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'], '192.0.2.10'];
    yield 'prefix is not a match' => [$xff, ['192.0.2.1'], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'], '192.0.2.10'];
    yield 'trusted proxy' => [$xff, $proxy, ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => ' 203.0.113.5 '], '203.0.113.5'];
    yield 'ipv6 proxy spelling' => [$xff, ['2001:0db8:0:0::1'], ['REMOTE_ADDR' => '2001:db8::1', 'HTTP_X_FORWARDED_FOR' => '2001:db8::5'], '2001:db8::5'];
    yield 'address chain' => [$xff, $proxy, ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5, 198.51.100.7'], null];
    yield 'invalid forwarded' => [$xff, $proxy, ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => 'localhost'], null];
    yield 'empty forwarded' => [$xff, $proxy, ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => ''], null];
    yield 'missing header' => [$xff, $proxy, ['REMOTE_ADDR' => '192.0.2.10'], null];
    yield 'two headers' => [['HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP'], $proxy, ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'], null];
    yield 'remote addr header' => [['REMOTE_ADDR'], $proxy, ['REMOTE_ADDR' => '192.0.2.10'], null];
    yield 'header not allowed' => [['HTTP_X_EVIL'], $proxy, ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_EVIL' => '203.0.113.5'], null];
    yield 'nested selection' => [[[]], $proxy, ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'], null];
    yield 'legacy true from trusted peer' => [true, $proxy, ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'], null];
    yield 'invalid peer' => [$xff, $proxy, ['REMOTE_ADDR' => 'not-an-ip'], null];
    yield 'no peer' => [$xff, $proxy, [], null];
}

test('native proxy address honours only trusted peers', function (array|bool $headers, mixed $trusted, array $server, ?string $expected): void {
    $_SERVER = $server;
    $request = Request::create('/about', 'GET', [], [], [], $server);
    $request->server->replace($server);
    $authentication = authentication($request, $this->createMock(DatabaseConnection::class));
    $method = new ReflectionMethod($authentication, 'nativeIp');
    $config = ['proxy_headers' => $headers, 'proxy_trusted_addresses' => $trusted];
    expect($method->invoke($authentication, $request, $config))->toBe($expected);
    // A consulted value that disagrees with the native globals selects nothing.
    foreach (array_keys($server) as $name) {
        $consulted = $name === 'REMOTE_ADDR' || $expected !== $server['REMOTE_ADDR'];
        $request->server->set($name, '192.0.2.99');
        expect($method->invoke($authentication, $request, $config))->toBe($consulted ? null : $expected);
        $request->server->set($name, $server[$name]);
    }
})->with(nativeProxyAddresses(...));

test('native proxy address matches legacy client address', function (): void {
    $root = dirname(__DIR__, 2);
    $cases = [];
    foreach (nativeProxyAddresses() as $name => [$headers, $trusted, $server]) {
        $cases[$name] = ['headers' => $headers, 'trusted' => $trusted, 'server' => $server];
    }
    $program = <<<'PHP'
            <?php
            $root = $argv[1];
            $config = ['is_web' => false, 'base_path' => $root, 'include_path' => $root . '/include'];
            require $root . '/include/global_constants.php';
            require $root . '/lib/functions.php';
            $config['config_options_array'] = ['selective_debug' => '', 'log_verbosity' => POLLER_VERBOSITY_NONE];
            preg_match('/\$allowed_proxy_headers\s*=\s*array\((.*?)\);/s', file_get_contents($root . '/include/global_arrays.php'), $block);
            preg_match_all("/'([^']+)'/", $block[1], $names);
            $allowed_proxy_headers = $names[1];
            $results = ['allowed' => $allowed_proxy_headers, 'clients' => []];
            foreach (json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR) as $name => $case) {
                $config['proxy_headers'] = $case['headers'];
                $config['proxy_trusted_addresses'] = $case['trusted'];
                $_SERVER = $case['server'];
                $results['clients'][$name] = get_client_addr();
            }
            echo json_encode($results, JSON_THROW_ON_ERROR);
            PHP;
    $script = tempnam(sys_get_temp_dir(), 'client-addr-parity-');
    file_put_contents($script, $program);
    try {
        $process = proc_open([PHP_BINARY, '-d', 'error_reporting=24575', $script, $root], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        expect($process)->toBeResource();
        fwrite($pipes[0], json_encode($cases, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stderr)
            ->and($stderr)->toBe('');
    } finally {
        unlink($script);
    }
    $legacy = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    expect((new ReflectionClassConstant(LegacyBrowserAuthentication::class, 'PROXY_HEADERS'))->getValue())->toBe($legacy['allowed']);
    $native = [];
    foreach ($cases as $name => $case) {
        $_SERVER = $case['server'];
        $request = Request::create('/about', 'GET', [], [], [], $case['server']);
        $request->server->replace($case['server']);
        $authentication = authentication($request, $this->createMock(DatabaseConnection::class));
        $native[$name] = (new ReflectionMethod($authentication, 'nativeIp'))->invoke($authentication, $request, ['proxy_headers' => $case['headers'], 'proxy_trusted_addresses' => $case['trusted']]) ?? false;
    }
    expect($native)->toBe($legacy['clients']);
});

test('basic mapping uses configured legacy csv after domain stripping', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'about-basic-map-');
    file_put_contents($path, "external,internal\nother,another\n");
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $pdo->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['path_basic_mapfile', $path]);
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $authentication = authentication(Request::create('/about'), $database);
    $mapping = new ReflectionMethod($authentication, 'mappedBasic');
    try {
        expect($mapping->invoke($authentication, $pdo, 'external@example.invalid'))->toBe('internal')
            ->and($mapping->invoke($authentication, $pdo, 'unmatched@example.invalid'))->toBe('unmatched')
            ->and($mapping->invoke($authentication, $pdo, 'domain\\user'))->toBe('domain\\\\user');
    } finally {
        unlink($path);
    }
});

test('cookie publication failure revokes the committed file session', function (): void {
    isolated(function (): void {
        $directory = sys_get_temp_dir() . '/about-publish-failure-' . bin2hex(random_bytes(8));
        mkdir($directory);
        session_save_path($directory);
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $pdo->exec("INSERT INTO settings VALUES ('auth_method','2'),('force_https',''),('guest_user','3')");
        $pdo->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER, enabled TEXT, locked TEXT, password TEXT DEFAULT "", must_change_password TEXT DEFAULT "", password_change TEXT DEFAULT "")');
        $pdo->exec("INSERT INTO user_auth(id,username,realm,enabled,locked) VALUES (9, 'account', 2, 'on', '')");
        $pdo->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
        $pdo->exec('CREATE TABLE user_log (username TEXT, user_id INTEGER, result INTEGER, ip TEXT, time TEXT)');
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $values = ['root' => $directory, 'session_name' => 'AboutPublishUnit', 'database_sessions' => false, 'url_path' => '/', 'cookie_domain' => ''];
        $invalid = $values;
        $invalid['cookie_domain'] = "invalid\n";
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturnOnConsecutiveCalls($values, $values, $invalid, $values, $values);
        $_SERVER['PHP_AUTH_USER'] = 'account';
        $_SERVER['REMOTE_USER'] = 'account';
        $request = Request::create('/about', 'GET', [], [], [], $_SERVER);
        $request->attributes->set('_route', 'platform_about_legacy');
        $requests = new RequestStack();
        $requests->push($request);
        $events = [];
        $audit = $this->createMock(AuditTrail::class);
        $audit->expects($this->exactly(2))->method('record')->willReturnCallback(static function ($event) use (&$events): void {
            $events[] = $event->outcome;
        });
        $authentication = new LegacyBrowserAuthentication($requests, $database, $configuration, new NativeAuthenticationSession($configuration, $database), $audit);
        try {
            expect(fn() => $authentication->restore())->toThrow(function (ValueError $failure) use (&$events, &$directory, &$pdo): void {
                expect($events)->toBe(['succeeded', 'failed'])
                    ->and(glob($directory . '/sess_*'))->toBe([])
                    ->and(session_status())->toBe(PHP_SESSION_NONE)
                    ->and($pdo->inTransaction())->toBeFalse();
                // Commit was real; cleanup must revoke the separately persisted file.
                expect((int) $pdo->query('SELECT COUNT(*) FROM user_log')->fetchColumn())->toBe(1);
            }, message: 'Invalid cookie publication must not return an actor.');
        } finally {
            foreach (glob($directory . '/sess_*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    });
});

test('failure after rotation withdraws the replacement token and keeps the original failure', function (): void {
    isolated(function (): void {
        $directory = sys_get_temp_dir() . '/about-rotation-failure-' . bin2hex(random_bytes(8));
        mkdir($directory);
        session_save_path($directory);
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $pdo->exec("INSERT INTO settings VALUES ('auth_method','1'),('auth_cache_enabled','on'),('force_https',''),('guest_user','3')");
        $pdo->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER, enabled TEXT, locked TEXT, password TEXT DEFAULT "", must_change_password TEXT DEFAULT "", password_change TEXT DEFAULT "")');
        $pdo->exec("INSERT INTO user_auth(id,username,realm,enabled,locked) VALUES (9, 'account', 0, 'on', '')");
        $pdo->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
        $pdo->exec('CREATE TABLE user_log (username TEXT, user_id INTEGER, result INTEGER, ip TEXT, time TEXT)');
        $pdo->exec('CREATE TABLE user_auth_cache (id INTEGER PRIMARY KEY, user_id INTEGER, token TEXT, hostname TEXT, last_update TEXT)');
        $pdo->prepare("INSERT INTO user_auth_cache VALUES (1, 9, ?, '127.0.0.1', datetime('now', '-1 day'))")->execute([hash('sha512', 'token')]);
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['root' => $directory, 'session_name' => 'AboutRotationUnit', 'database_sessions' => false, 'url_path' => '/', 'cookie_domain' => '']);
        $_COOKIE = ['cacti_remembers' => '9,0,token'];
        $request = Request::create('/about', 'GET', [], $_COOKIE, [], $_SERVER);
        $request->attributes->set('_route', 'platform_about');
        $requests = new RequestStack();
        $requests->push($request);
        $original = new RuntimeException('Success audit unavailable.');
        $events = [];
        $audit = $this->createMock(AuditTrail::class);
        $audit->expects($this->exactly(2))->method('record')->willReturnCallback(static function ($event) use (&$events, $original): void {
            $events[] = $event->outcome;
            if ($event->outcome === 'succeeded') {
                throw $original;
            }
        });
        $authentication = new LegacyBrowserAuthentication($requests, $database, $configuration, new NativeAuthenticationSession($configuration, $database), $audit);
        try {
            expect(fn() => $authentication->restore())->toThrow(function (RuntimeException $failure) use (&$original, &$events, &$pdo, &$directory): void {
                // The cookie and token cleanup succeeded, so the first failure is what the caller sees.
                expect($failure)->toBe($original)
                    ->and($events)->toBe(['succeeded', 'failed']);
                // The presented token was consumed and the replacement withdrawn.
                expect((int) $pdo->query('SELECT COUNT(*) FROM user_auth_cache')->fetchColumn())->toBe(0)
                    ->and(glob($directory . '/sess_*'))->toBe([])
                    ->and($pdo->inTransaction())->toBeFalse();
            }, message: 'A failure after the token rotation must not return an actor.');
        } finally {
            foreach (glob($directory . '/sess_*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    });
});

test('production log primary key keeps legacy same second deduplication', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE user_log (username TEXT, user_id INTEGER, result INTEGER, ip TEXT, time TEXT, PRIMARY KEY(username,user_id,time))');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $authentication = authentication(Request::create('/about'), $database);
    $log = new ReflectionMethod($authentication, 'log');
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $pdo->exec('DELETE FROM user_log');
        $time = $pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
        $pdo->prepare('INSERT INTO user_log VALUES (?, ?, ?, ?, ?)')->execute(['account', 9, 0, '192.0.2.4', $time]);
        $log->invoke($authentication, $pdo, 'account', 9, 1, '127.0.0.1');
        $log->invoke($authentication, $pdo, 'account', 9, 2, '127.0.0.1');
        if ($pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn() !== $time) {
            continue;
        }
        expect((int) $pdo->query('SELECT COUNT(*) FROM user_log')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT result FROM user_log')->fetchColumn())->toBe(0);
        return;
    }
    $this->fail('Could not exercise both real writes within the same database second.');
});

test('ignored log insert without exact existing primary key is refused', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE user_log (username TEXT, user_id INTEGER, result INTEGER, ip TEXT, time TEXT, PRIMARY KEY(username,user_id,time))');
    $pdo->prepare('INSERT INTO user_log VALUES (?, ?, ?, ?, ?)')->execute(['other', 9, 1, '127.0.0.1', '2000-01-01 00:00:00']);
    $pdo->exec('CREATE TRIGGER ignore_log BEFORE INSERT ON user_log BEGIN SELECT RAISE(IGNORE); END');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $authentication = authentication(Request::create('/about'), $database);
    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('Browser authentication log insertion was not confirmed.');
    (new ReflectionMethod($authentication, 'log'))->invoke($authentication, $pdo, 'account', 9, 1, '127.0.0.1');
});

test('log deduplication confirmation checks late driver failure', function (): void {
    $clock = $this->createMock(PDOStatement::class);
    $clock->method('execute')->willReturn(true);
    $clock->method('errorCode')->willReturn('00000');
    $clock->method('fetchColumn')->willReturn('2026-10-01 12:00:00');
    $insert = $this->createMock(PDOStatement::class);
    $insert->method('execute')->willReturn(true);
    $insert->method('errorCode')->willReturn('00000');
    $insert->method('rowCount')->willReturn(0);
    $confirmation = $this->createMock(PDOStatement::class);
    $confirmation->method('execute')->willReturn(true);
    $confirmation->method('fetchColumn')->willReturn(1);
    $confirmation->method('errorCode')->willReturnOnConsecutiveCalls('00000', '08006');
    $confirmation->method('errorInfo')->willReturn(['08006', 7, 'late confirmation failure']);
    $pdo = $this->createMock(PDO::class);
    $pdo->method('getAttribute')->willReturn('sqlite');
    $pdo->method('prepare')->willReturnOnConsecutiveCalls($clock, $insert, $confirmation);
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $authentication = authentication(Request::create('/about'), $database);
    expect(fn() => (new ReflectionMethod($authentication, 'log'))->invoke($authentication, $pdo, 'account', 9, 1, '127.0.0.1'))->toThrow(function (PDOException $failure): void {
        expect($failure->errorInfo)->toBe(['08006', 7, 'late confirmation failure']);
    }, message: 'A failed confirmation read cannot certify an existing log.');
});

dataset('unrelated restoration routes', function (): iterable {
    yield 'missing route' => [null];
    yield 'console session' => ['platform_session'];
    yield 'unrelated About prefix' => ['platform_about_other'];
    yield 'unrelated page' => ['inventory_sites_list'];
});

test('restoration never crosses about route boundary', function (?string $route): void {
    $_SERVER['REMOTE_USER'] = 'account';
    $_SERVER['PHP_AUTH_USER'] = 'account';
    $request = Request::create('/about', 'GET', [], [], [], $_SERVER);
    $request->attributes->set('_route', $route);
    $database = $this->createMock(DatabaseConnection::class);
    $database->expects($this->never())->method('get');
    expect(authentication($request, $database)->restore())->toBeNull();
})->with('unrelated restoration routes');

dataset('unconfirmed isolation states', function (): iterable {
    yield 'null state' => [null];
    yield 'late failure' => ['08006'];
});

test('positive isolation exec without confirmed state cannot begin', function (?string $state): void {
    $statement = $this->createMock(PDOStatement::class);
    $statement->method('execute')->willReturn(true);
    $statement->method('errorCode')->willReturn('00000');
    $statement->method('closeCursor')->willReturn(true);
    $rows = [];
    foreach (['settings', 'user_auth', 'settings_user', 'user_log'] as $table) {
        $rows[] = ['Create Table' => 'CREATE TABLE `' . $table . '` (id INTEGER) ENGINE=InnoDB'];
        $rows[] = ['Name' => $table, 'Engine' => 'InnoDB'];
        $rows[] = false;
    }
    $statement->method('fetch')->willReturnOnConsecutiveCalls(...$rows);
    $pdo = $this->createMock(PDO::class);
    $pdo->method('getAttribute')->willReturn('mysql');
    $pdo->method('inTransaction')->willReturn(false);
    $pdo->method('prepare')->willReturn($statement);
    $pdo->expects($this->once())->method('exec')->with('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')->willReturn(0);
    $pdo->method('errorCode')->willReturn($state);
    $pdo->method('errorInfo')->willReturn([$state, 7, 'late isolation failure']);
    $pdo->expects($this->never())->method('beginTransaction');
    $connection = $this->createMock(DatabaseConnection::class);
    $connection->method('get')->willReturn($pdo);
    $_SERVER['REMOTE_USER'] = 'account';
    $_SERVER['PHP_AUTH_USER'] = 'account';
    $request = Request::create('/about', 'GET', [], [], [], $_SERVER);
    expect(fn() => authentication($request, $connection)->restore())->toThrow(function (PDOException $failure) use (&$state): void {
        expect($failure->errorInfo)->toBe([$state, 7, 'late isolation failure']);
    }, message: 'Unknown isolation state must not begin a mutation.');
})->with('unconfirmed isolation states');
