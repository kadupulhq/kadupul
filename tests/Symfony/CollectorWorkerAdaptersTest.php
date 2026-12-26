<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CollectorWorkerAdapters;

use Kadupul\Collection\Infrastructure\Legacy\LegacyCollectorSynchronizer;
use Kadupul\Collection\Infrastructure\Network\PdoCollectorConnectionTester;
use Kadupul\Collection\Infrastructure\Network\PhpCollectorAddressResolver;
use Kadupul\Platform\Contract\LegacyWorkerRunner;

// The Full Sync worker handoff, the Test Connection adapter and the address resolver, without a remote database or DNS.

const SETTINGS = ['dbhost' => 'db.example.net', 'dbuser' => 'cactiuser', 'dbdefault' => 'cacti', 'dbport' => 3306, 'dbretries' => 5,
    'dbssl' => false, 'dbsslkey' => '', 'dbsslcert' => '', 'dbsslca' => ''];

test('a partial synchronization reports each collector', function (): void {
    $calls = [];
    $runner = runner(['status' => 'ok', 'synchronized' => [2], 'failed' => [3], 'skipped' => [1]], true, $calls);
    expect((new LegacyCollectorSynchronizer($runner))->synchronize(7, [1, 2, 3]))->toBe(['synchronized' => [2], 'failed' => [3], 'skipped' => [1]])
        ->and($calls)->toBe([['legacy-collector-sync.php', LegacyCollectorSynchronizer::MARKER, ['actor' => 7, 'ids' => [1, 2, 3]], LegacyCollectorSynchronizer::TIMEOUT]]);
});

dataset('unknown outcomes', function (): iterable {
    $unknown = 'The synchronization outcome is unknown.';
    yield 'not the primary' => [['status' => 'not_primary', 'synchronized' => [], 'failed' => [], 'skipped' => []], false, 'Data Collector synchronization must be initiated from the main Kadupul server.'];
    yield 'worker failed' => [['status' => 'failed', 'synchronized' => [2], 'failed' => [], 'skipped' => []], false, $unknown];
    yield 'nonzero exit' => [['status' => 'ok', 'synchronized' => [2], 'failed' => [], 'skipped' => []], false, $unknown];
    yield 'no result' => [[], true, $unknown];
    yield 'unselected id' => [['status' => 'ok', 'synchronized' => [9], 'failed' => [], 'skipped' => []], true, $unknown];
    yield 'string id' => [['status' => 'ok', 'synchronized' => ['2'], 'failed' => [], 'skipped' => []], true, $unknown];
    yield 'map instead of list' => [['status' => 'ok', 'synchronized' => [5 => 2], 'failed' => [], 'skipped' => []], true, $unknown];
});

test('an unknown or refused outcome is never reported as success', function (array $result, bool $ok, string $message): void {
    $calls = [];
    $this->expectExceptionObject(new \RuntimeException($message));
    (new LegacyCollectorSynchronizer(runner($result, $ok, $calls)))->synchronize(7, [2]);
})->with('unknown outcomes');

test('the connection test caps retries and uses the submitted settings', function (): void {
    $attempts = [];
    $tester = new PdoCollectorConnectionTester(static function (string $dsn, string $user, string $password, array $options) use (&$attempts): object {
        $attempts[] = [$dsn, $user, $password, $options[\PDO::ATTR_TIMEOUT]];
        throw new \PDOException('refused');
    });
    expect($tester->connects(SETTINGS, 'secret'))->toBeFalse()
        ->and($attempts)->toHaveCount(PdoCollectorConnectionTester::MAX_ATTEMPTS)
        ->and($attempts[0])->toBe(['mysql:host=db.example.net;port=3306;dbname=cacti;charset=utf8', 'cactiuser', 'secret', 2]);

    $succeeded = new PdoCollectorConnectionTester(static fn(): object => new \stdClass());
    expect($succeeded->connects(SETTINGS, ''))->toBeTrue();
});

test('the connection test bounds reads and stops retrying after the window', function (): void {
    $before = ini_get('mysqlnd.net_read_timeout');
    $seen = [];
    $now = 0.0;
    $slow = new PdoCollectorConnectionTester(static function () use (&$seen, &$now): object {
        $seen[] = ini_get('mysqlnd.net_read_timeout');
        // Each attempt uses up the retry window, as a hung server would.
        $now += PdoCollectorConnectionTester::RETRY_WINDOW;
        throw new \PDOException('timed out');
    }, static function () use (&$now): float {
        return $now;
    });
    expect($slow->connects(SETTINGS, ''))->toBeFalse()
        ->and($seen)->toBe([(string) PdoCollectorConnectionTester::TIMEOUT])
        ->and(ini_get('mysqlnd.net_read_timeout'))->toBe($before);
});

test('the connection test never reaches a local socket or adds dsn options', function (): void {
    $attempts = 0;
    $tester = new PdoCollectorConnectionTester(static function () use (&$attempts): object {
        $attempts++;
        return new \stdClass();
    });
    expect($tester->connects(['dbhost' => 'LocalHost'] + SETTINGS, ''))->toBeFalse();
    foreach (['dbhost' => 'db.example.net;unix_socket=/tmp/mysql.sock', 'dbdefault' => "cacti\0"] as $field => $value) {
        expect(fn() => $tester->connects([$field => $value] + SETTINGS, ''))->toThrow(\InvalidArgumentException::class, message: $field . ' was accepted.');
    }
    expect($attempts)->toBe(0);
});

test('the connection test passes only ssl files that exist', function (): void {
    $directory = sys_get_temp_dir() . '/collector-ssl-' . bin2hex(random_bytes(6));
    expect(mkdir($directory, 0700))->toBeTrue();
    try {
        foreach (['ca.pem', 'key.pem', 'cert.pem'] as $file) {
            expect(file_put_contents($directory . '/' . $file, 'fixture'))->not->toBeFalse();
        }
        $seen = [];
        $tester = new PdoCollectorConnectionTester(static function (string $dsn, string $user, string $password, array $options) use (&$seen): object {
            $seen[] = array_intersect_key($options, array_flip([\Pdo\Mysql::ATTR_SSL_CA, \Pdo\Mysql::ATTR_SSL_KEY, \Pdo\Mysql::ATTR_SSL_CERT]));
            return new \stdClass();
        });
        $ssl = ['dbssl' => true, 'dbsslca' => $directory . '/ca.pem', 'dbsslkey' => $directory . '/key.pem', 'dbsslcert' => $directory . '/cert.pem'] + SETTINGS;
        expect($tester->connects($ssl, ''))->toBeTrue();
        // A key without its certificate, or files that are not there, are left out as db_connect_real() did.
        expect($tester->connects(['dbsslcert' => $directory . '/missing.pem', 'dbsslca' => $directory . '/missing-ca.pem'] + $ssl, ''))->toBeTrue();
        // SSL off ignores the paths.
        expect($tester->connects(['dbssl' => false] + $ssl, ''))->toBeTrue()
            ->and($seen)->toBe([
                [\Pdo\Mysql::ATTR_SSL_CA => $directory . '/ca.pem', \Pdo\Mysql::ATTR_SSL_KEY => $directory . '/key.pem', \Pdo\Mysql::ATTR_SSL_CERT => $directory . '/cert.pem'],
                [],
                [],
            ]);
    } finally {
        array_map('unlink', glob($directory . '/*') ?: []);
        rmdir($directory);
    }
});

test('the resolver falls back to the input and keeps only named record fields', function (): void {
    $lookups = [];
    $resolver = new PhpCollectorAddressResolver(static function (string $name) use (&$lookups): array|false {
        $lookups[] = $name;
        return $name === 'db.example.net' ? [['host' => 'db.example.net', 'class' => 'IN', 'ttl' => 300, 'type' => 'A', 'ip' => '192.0.2.5', 0 => 'unnamed']] : false;
    });
    // Neither call reaches a resolver: the first is not an address, the second is longer than any host name.
    expect($resolver->reverse('not-an-address'))->toBe('not-an-address');
    $long = str_repeat('a', 256);
    expect($resolver->forward($long))->toBe($long)
        ->and($resolver->records('db.example.net'))->toBe([['host' => 'db.example.net', 'class' => 'IN', 'ttl' => 300, 'type' => 'A', 'ip' => '192.0.2.5']])
        ->and($resolver->records('unresolved.example.net'))->toBe([])
        ->and($lookups)->toBe(['db.example.net', 'unresolved.example.net']);
});

/**
 * @param array<string, mixed> $result
 * @param list<list<mixed>> $calls
 */
function runner(array $result, bool $ok, array &$calls): LegacyWorkerRunner
{
    return new class ($result, $ok, $calls) implements LegacyWorkerRunner {
        /**
         * @param array<string, mixed> $result
         * @param list<list<mixed>> $calls
         */
        public function __construct(private array $result, private bool $ok, private array &$calls) {}

        public function run(string $script, string $marker, array $command, ?float $timeout, ?\Closure $progress = null): array
        {
            $this->calls[] = [$script, $marker, $command, $timeout];
            return ['output' => '', 'errors' => '', 'ok' => $this->ok, 'result' => $this->result];
        }
    };
}
