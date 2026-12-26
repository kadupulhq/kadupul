<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// The shipped database session handler under the strict mode that
// include/global.php enables, served by php -S with several workers so that
// concurrent requests reach the store at the same time.

function strictSessionRequest(string $address, string $action, string $id): array
{
    $body = file_get_contents('http://' . $address . '/?' . http_build_query(['action' => $action, 'id' => $id]), false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
    $headers = http_get_last_response_headers() ?? [];
    expect($headers[0] ?? '')->toContain('200');
    expect(is_string($body) && str_starts_with($body, '{'))->toBeTrue('fixture response: ' . var_export($body, true));
    return json_decode($body, true, 8, JSON_THROW_ON_ERROR);
}

test('strict mode keeps presented IDs, replaces unusable ones, and detects collisions only for generated IDs', function (): void {
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) $this->markTestSkipped('Disposable MySQL required.');
    $dsn = 'mysql:' . implode(';', array_filter(explode(';', substr($dsn, 6)), static fn(string $part): bool => !str_starts_with($part, 'dbname=')));
    $fixtureUser = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') !== false ? getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') : (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
    $fixturePassword = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') !== false ? getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') : (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
    $database = new PDO($dsn, $fixtureUser, $fixturePassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $schema = 'session_strict_' . bin2hex(random_bytes(8));
    $root = dirname(__DIR__, 2);
    $server = null;
    $created = false;
    try {
        $database->exec('CREATE DATABASE `' . $schema . '`');
        $created = true;
        $database->exec('USE `' . $schema . '`');
        $sql = file_get_contents($root . '/cacti.sql');
        expect(is_string($sql))->toBeTrue();
        expect(preg_match('/CREATE TABLE `sessions`\s*\([^;]*;/s', $sql, $match))->toBe(1);
        $database->exec($match[0]);
        $rows = static function (string $id) use ($database): int {
            $statement = $database->prepare('SELECT COUNT(*) FROM sessions WHERE BINARY id = BINARY ?');
            $statement->execute([$id]);
            return (int) $statement->fetchColumn();
        };

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        expect(is_resource($socket))->toBeTrue();
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $environment = getenv();
        foreach (['KADUPUL_TEST_MYSQL_ADMIN_USER', 'KADUPUL_TEST_MYSQL_USER'] as $key) $environment[$key] = $fixtureUser;
        foreach (['KADUPUL_TEST_MYSQL_ADMIN_PASSWORD', 'KADUPUL_TEST_MYSQL_PASSWORD'] as $key) $environment[$key] = $fixturePassword;
        $environment['KADUPUL_SESSION_FIXTURE_DSN'] = $dsn . ';dbname=' . $schema;
        $environment['PHP_CLI_SERVER_WORKERS'] = '4';
        // The server's workers outlive a signal sent to it alone, so it gets a process group of its own.
        $php = getenv('KADUPUL_TEST_SESSION_PHP') ?: PHP_BINARY;
        $server = proc_open([PHP_BINARY, '-r', 'posix_setsid(); pcntl_exec($argv[1], array_slice($argv, 2));', '--', $php, '-d', 'error_reporting=32767', '-S', $address, $root . '/tests/Fixtures/database-session-registration-web.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, $root, $environment);
        expect(is_resource($server))->toBeTrue();
        $ready = false;
        $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previous): bool {
            if ($severity === E_WARNING && str_starts_with($message, 'stream_socket_client(): Unable to connect to tcp://127.0.0.1:') && str_contains($message, 'Connection refused')) return true;
            return $previous !== null && $previous($severity, $message, $file, $line) !== false;
        });
        try {
            for ($attempt = 0; $attempt < 100; $attempt++) {
                $connection = stream_socket_client('tcp://' . $address, timeout: 0.05);
                if (is_resource($connection)) {
                    fclose($connection);
                    $ready = true;
                    break;
                }
                usleep(10000);
            }
        } finally {
            restore_error_handler();
        }
        expect($ready)->toBeTrue();
        // PHP's own generator: session.sid_length characters, 4 bits each by default.
        expect((int) ini_get('session.sid_bits_per_character'))->toBe(4);
        $format = '/\A[0-9a-f]{' . (int) ini_get('session.sid_length') . '}\z/';

        // A presented ID is kept as before validateId() existed: the store
        // writes no anonymous rows, so replacing unknown IDs would issue a new
        // ID on every anonymous request and break the login form's CSRF token.
        $presented = 'presentedsessionidpresentedsess1';
        $anonymous = strictSessionRequest($address, 'strict-anonymous', $presented);
        $repeat = strictSessionRequest($address, 'strict-read', $presented);
        expect($anonymous['started'])->toBe($presented)->and($repeat['started'])->toBe($presented)
            ->and($rows($presented))->toBe(0);

        // An anonymous ID generated in this request survives a close and
        // reopen; it is not mistaken for a collision probe.
        $restart = strictSessionRequest($address, 'strict-restart', '');
        expect($restart['started'])->toMatch($format)->and($restart['created'])->toBe($restart['started']);

        // An ID the store cannot hold is replaced instead of failing the request.
        $overlong = str_repeat('a', 40);
        $replaced = strictSessionRequest($address, 'strict-read', $overlong);
        expect($replaced['started'])->not->toBe($overlong)->toMatch($format)->and($replaced['value'])->toBeNull();

        // Without a presented ID the handler generates one; an authenticated
        // session is stored and read back under it.
        $first = strictSessionRequest($address, 'strict-write', '');
        expect($first['started'])->toMatch($format)->and($rows($first['started']))->toBe(1);
        $again = strictSessionRequest($address, 'strict-read', $first['started']);
        expect($again)->toBe(['started' => $first['started'], 'regenerated' => null, 'created' => null, 'value' => 'strict retained value']);

        // Regeneration asks validateId() about each new ID. A fresh ID must
        // not be reported as taken, and the stored row moves to it.
        $regenerated = strictSessionRequest($address, 'strict-regenerate', $first['started']);
        expect($regenerated['started'])->toBe($first['started'])
            ->and($regenerated['regenerated'])->toMatch($format)->not->toBe($first['started'])
            ->and($regenerated['value'])->toBe('strict retained value')
            ->and($rows($first['started']))->toBe(0)
            ->and($rows($regenerated['regenerated']))->toBe(1);

        $create = strictSessionRequest($address, 'strict-create', $regenerated['regenerated']);
        expect($create['created'])->toMatch($format)->not->toBe($regenerated['regenerated']);

        // A generated ID that is already stored is a collision; an unstored one
        // is free, and a presented one is accepted without a lookup.
        $collision = strictSessionRequest($address, 'strict-collision', $regenerated['regenerated']);
        expect($collision['created'])->toBe(['stored' => true, 'fresh' => false, 'presented' => true]);

        // Concurrent requests with one stored ID all keep it, and no request
        // replaces it with a fresh ID or duplicates the row.
        $children = [];
        $url = 'http://' . $address . '/?' . http_build_query(['action' => 'strict-slow', 'id' => $regenerated['regenerated']]);
        for ($index = 0; $index < 6; $index++) {
            $child = proc_open([PHP_BINARY, '-r', 'echo file_get_contents($argv[1]);', $url], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $childPipes);
            expect(is_resource($child))->toBeTrue();
            $children[] = [$child, $childPipes];
        }
        foreach ($children as [$child, $childPipes]) {
            $output = stream_get_contents($childPipes[1]);
            $error = stream_get_contents($childPipes[2]);
            fclose($childPipes[1]);
            fclose($childPipes[2]);
            expect(proc_close($child))->toBe(0)->and($error)->toBe('');
            expect(json_decode((string) $output, true, 8, JSON_THROW_ON_ERROR))
                ->toBe(['started' => $regenerated['regenerated'], 'regenerated' => null, 'created' => null, 'value' => 'strict retained value']);
        }
        expect($rows($regenerated['regenerated']))->toBe(1);
    } finally {
        if (is_resource($server)) {
            $group = proc_get_status($server)['pid'];
            posix_kill(-$group, SIGTERM);
            proc_close($server);
            for ($attempt = 0; $attempt < 200 && posix_kill(-$group, 0); $attempt++) usleep(10000);
            $stopped = !posix_kill(-$group, 0);
        }
        if ($created) $database->exec('DROP DATABASE `' . $schema . '`');
    }
    expect($stopped)->toBeTrue('a server worker is still running');
});
