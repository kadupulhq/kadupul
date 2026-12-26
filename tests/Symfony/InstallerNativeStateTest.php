<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallerNativeState;

use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\Platform\Infrastructure\Legacy\LegacyConnectionRegistry;
use Kadupul\Platform\Infrastructure\Legacy\NativeInstallerBackend;
use Kadupul\Platform\Infrastructure\Legacy\NativeInstallerFunctions;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $this->created = false;
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
        $this->markTestSkipped('An explicitly configured disposable MySQL/MariaDB server is required.');
    }
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
    $this->database = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->peer = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->schema = 'kadupul_installer13_' . bin2hex(random_bytes(12));
    $this->database->exec('CREATE DATABASE ' . $this->schema . ' CHARACTER SET utf8mb4');
    $this->created = true;
    $this->database->exec('USE ' . $this->schema);
    $this->peer->exec('USE ' . $this->schema);
    $source = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($source)->toBeString();
    foreach (['settings', 'version'] as $table) {
        expect(preg_match('~CREATE TABLE [`]?' . preg_quote($table, '~') . '[`]?\\s*\\(.*?;~s', $source, $match))->toBe(1);
        $this->database->exec($match[0]);
    }
    $this->database->exec("INSERT INTO version (cacti) VALUES ('new_install')");
    define('CACTI_VERSION', trim(file_get_contents(dirname(__DIR__, 2) . '/include/cacti_version')));
    $GLOBALS['database_hostname'] = 'installer-fixture';
    $GLOBALS['database_port'] = '0';
    $GLOBALS['database_default'] = $this->schema;
    $GLOBALS['local_db_cnn_id'] = null;
    LegacyConnectionRegistry::setDefaultSession($this->database);
    $this->backend = new NativeInstallerBackend(dirname(__DIR__, 2), $this->createMock(ConsoleOperator::class), new NativeInstallerFunctions());
});

afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    if ($this->created) {
        if ($this->database->inTransaction()) {
            $this->database->rollBack();
        }
        $this->database->exec('DROP DATABASE ' . $this->schema);
    }
});

function store(string $name, string $value): void
{
    $statement = test()->database->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)');
    $statement->execute([$name, $value]);
}

function job(string $state, ?string $target = null): string
{
    return json_encode(['state' => $state, 'token' => str_repeat('a', 32), 'actor' => 'fixture-admin',
        'actor_id' => 1, 'revision' => str_repeat('a', 64), 'target' => $target ?? CACTI_VERSION, 'started' => 1, 'attempt' => 1], JSON_THROW_ON_ERROR);
}

test('status preserves failure and does not mutate settings', function (): void {
    isolated(function (): void {
        store('installer_v13_job', job('failed'));
        store('install_progress', '41');
        store('install_error', 'private-diagnostic-canary');
        $before = $this->database->query('SELECT name, value FROM settings ORDER BY name')->fetchAll();
        $status = $this->backend->status();
        expect($status['state'])->toBe('failed')
            ->and($status['progress'])->toBe(41)
            ->and(json_encode($status))->not->toContain('private-diagnostic-canary')
            ->and($this->database->query('SELECT name, value FROM settings ORDER BY name')->fetchAll())->toBe($before);
    });
});

test('health uses the configured poller and stored completion without writes', function (): void {
    isolated(function (): void {
        $GLOBALS['config'] = ['poller_id' => 2];
        $this->database->prepare('UPDATE version SET cacti = ?')->execute([CACTI_VERSION]);
        store('poller_lastrun_1', (string) time());
        store('poller_lastrun_2', (string) (time() - 1000));
        store('cron_interval', '300');
        store('poller_interval', '300');
        foreach (['succeeded', 'partial'] as $state) {
            $job = json_decode(job($state), true, 32, JSON_THROW_ON_ERROR);
            $job['pending_collectors'] = $state === 'partial' ? 2 : 0;
            store('installer_v13_job', json_encode($job, JSON_THROW_ON_ERROR));
            $before = $this->database->query('SELECT name, value FROM settings ORDER BY name')->fetchAll();
            $status = $this->backend->status();
            expect($status['state'])->toBe($state)
                ->and(array_slice(array_column($status['health'], 'status'), 0, 3))->toBe($state === 'succeeded' ? ['verified', 'verified', 'verified'] : ['verified', 'action_required', 'action_required'])
                ->and($status['health'][3]['status'])->toBe('action_required', 'Primary-poller activity must not mask stale local-collector activity.')
                ->and($status['health'][4]['status'])->toBe('not_assessed')
                ->and($status['health'][5]['status'])->toBe('not_assessed')
                ->and($this->database->query('SELECT name, value FROM settings ORDER BY name')->fetchAll())->toBe($before);
        }
        store('poller_lastrun_2', (string) time());
        expect($this->backend->status()['health'][3]['status'])->toBe('verified');
    });
});

test('the actual lock excludes another session and releases after nested use', function (): void {
    isolated(function (): void {
        $lock = new \ReflectionMethod(NativeInstallerBackend::class, 'locked');
        $entered = 0;
        $lock->invoke($this->backend, function () use ($lock, &$entered): void {
            expect($lock->invoke($this->backend, static fn(): int => 37))->toBe(37);
            LegacyConnectionRegistry::setDefaultSession($this->peer);
            try {
                $lock->invoke($this->backend, function () use (&$entered): void {
                    ++$entered;
                });
                $this->fail('A second connection entered the live worker lock.');
            } catch (\RuntimeException $error) {
                expect($error->getMessage())->toContain('busy');
            } finally {
                LegacyConnectionRegistry::setDefaultSession($this->database);
            }
        });
        expect($entered)->toBe(0);
        LegacyConnectionRegistry::setDefaultSession($this->peer);
        expect($lock->invoke($this->backend, static fn(): int => 99))->toBe(99);
    });
});

test('operation failure preserves the callers open transaction', function (): void {
    isolated(function (): void {
        $this->database->beginTransaction();
        store('caller_owned', 'keep');
        $lock = new \ReflectionMethod(NativeInstallerBackend::class, 'locked');
        expect(fn() => $lock->invoke($this->backend, static function (): never {
            throw new \RuntimeException('operation failed');
        }))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toBe('operation failed');
        }, message: 'Expected the original operation failure.');
        expect($this->database->inTransaction())->toBeTrue()
            ->and($this->database->query("SELECT value FROM settings WHERE name = 'caller_owned'")->fetchColumn())->toBe('keep');
    });
});

test('status rejects divergent local and default mutation sessions', function (): void {
    isolated(function (): void {
        $GLOBALS['local_db_cnn_id'] = $this->peer;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('local mutation connection');
        $this->backend->status();
    });
});

test('configuration rejects a temporary shadow of the real inno db settings table', function (): void {
    isolated(function (): void {
        $definition = $this->database->query('SHOW CREATE TABLE settings')->fetch(\PDO::FETCH_ASSOC)['Create Table'];
        $this->database->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $definition));
        $this->database->beginTransaction();
        try {
            (new \ReflectionMethod(NativeInstallerBackend::class, 'configurationStorage'))->invoke($this->backend);
            $this->fail('Temporary settings shadow was admitted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('persistent InnoDB')
                ->and($this->database->inTransaction())->toBeTrue();
        } finally {
            $this->database->rollBack();
            $this->database->exec('DROP TEMPORARY TABLE settings');
        }
    });
});

dataset('malformed jobs', function (): iterable {
    yield 'array' => ['[]'];
    yield 'truncated receipt' => ['{"state":"succeeded"}'];
    yield 'invalid JSON' => ['{broken'];
});

test('malformed job cannot publish success or overwrite evidence', function (string $value): void {
    isolated(function () use ($value): void {
        store('installer_v13_job', $value);
        try {
            $this->backend->status();
            $this->fail('Invalid job receipt was admitted.');
        } catch (\RuntimeException|\JsonException) {
            expect($this->database->query("SELECT value FROM settings WHERE name = 'installer_v13_job'")->fetchColumn())->toBe($value);
        }
    });
})->with('malformed jobs');

test('completed job from an earlier target does not claim the next upgrade is done', function (): void {
    isolated(function (): void {
        store('installer_v13_job', job('succeeded', '0.0.0'));
        store('install_progress', '100');
        $status = $this->backend->status();
        expect($status['state'])->toBe('not_started')
            ->and($status['progress'])->toBe(0)
            ->and($status['schema'])->toBe('new_install')
            ->and($this->database->query("SELECT value FROM settings WHERE name = 'installer_v13_job'")->fetchColumn())->toContain('0.0.0');
    });
});

test('success receipt cannot override the actual schema version', function (): void {
    isolated(function (): void {
        $receipt = job('succeeded');
        store('installer_v13_job', $receipt);
        expect($this->backend->status()['state'])->toBe('failed')
            ->and($this->database->query("SELECT value FROM settings WHERE name = 'installer_v13_job'")->fetchColumn())->toBe($receipt);
    });
});

test('partial receipt cannot claim that an incomplete schema is installed', function (): void {
    isolated(function (): void {
        $receipt = job('partial');
        store('installer_v13_job', $receipt);
        $status = $this->backend->status();
        expect($status['state'])->toBe('failed')
            ->and($status['error'])->not->toContain('The database is installed')
            ->and($this->database->query("SELECT value FROM settings WHERE name = 'installer_v13_job'")->fetchColumn())->toBe($receipt);
    });
});

test('state writes confirm exact persisted bytes and permit unchanged values', function (): void {
    isolated(function (): void {
        $write = new \ReflectionMethod(NativeInstallerBackend::class, 'write');
        $write->invoke($this->backend, 'fixture_receipt', 'Confirmed');
        $write->invoke($this->backend, 'fixture_receipt', 'Confirmed');
        expect($this->database->query("SELECT value FROM settings WHERE name = 'fixture_receipt'")->fetchColumn())->toBe('Confirmed');
        $this->database->exec("CREATE TRIGGER fixture_coercion BEFORE UPDATE ON settings FOR EACH ROW SET NEW.value = LOWER(NEW.value)");
        expect(fn() => $write->invoke($this->backend, 'fixture_receipt', 'Changed'))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('persistence could not be confirmed');
        }, message: 'A coerced receipt was reported as confirmed.');
        expect($this->database->query("SELECT value FROM settings WHERE name = 'fixture_receipt'")->fetchColumn())->toBe('changed');
    });
});

test('native completion retains current and previous workflow receipts', function (): void {
    isolated(function (): void {
        $GLOBALS['installer_fixture_database'] = $this->database;
        $GLOBALS['installer_fixture_cleanup_calls'] = 0;
        eval('function db_execute($sql) { return $GLOBALS["installer_fixture_database"]->exec($sql) !== false; }
            function api_plugin_uninstall_integrated() { ++$GLOBALS["installer_fixture_cleanup_calls"]; }');
        require dirname(__DIR__, 2) . '/lib/installer.php';
        store('install_step', '98');
        store('install_snmp_option_snmp_community', 'private-cleanup-canary');
        store('installer_v13_job', 'current-receipt');
        store('installer_v13_previous_job', 'previous-receipt');
        \Installer::finishReviewedInstallation();
        $rows = $this->database->query('SELECT name, value FROM settings ORDER BY name')->fetchAll(\PDO::FETCH_KEY_PAIR);
        expect($rows)->toBe(['installer_v13_job' => 'current-receipt', 'installer_v13_previous_job' => 'previous-receipt'])
            ->and($GLOBALS['installer_fixture_cleanup_calls'])->toBe(1);
    });
});

dataset('session eligibility', function (): iterable {
    yield 'eligible' => [0, true];
    yield 'credential revoked' => [401, false];
    yield 'account disabled' => [403, false];
});

test('every nonzero native eligibility outcome denies before realm lookup', function (int $outcome, bool $allowed): void {
    isolated(function () use ($outcome, $allowed): void {
        define('IN_CACTI_INSTALL', true);
        define('KADUPUL_INSTALLER_WEB', true);
        $_SESSION = ['sess_user_id' => 1];
        $GLOBALS['installer_fixture_eligibility'] = $outcome;
        $GLOBALS['installer_fixture_realm_calls'] = 0;
        eval('function read_config_option($name) { return 1; }
            function auth_session_check_eligibility($method) { return $GLOBALS["installer_fixture_eligibility"]; }
            function is_realm_allowed($realm, $id) { ++$GLOBALS["installer_fixture_realm_calls"]; return true; }');
        try {
            $this->backend->authorize();
            expect($allowed)->toBeTrue('A revoked native session was admitted.');
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {
            expect($allowed)->toBeFalse('An eligible session was rejected.');
        }
        expect($GLOBALS['installer_fixture_realm_calls'])->toBe($allowed ? 1 : 0);
    });
})->with('session eligibility');

test('disabled authentication cannot borrow an earlier session identity', function (): void {
    isolated(function (): void {
        define('IN_CACTI_INSTALL', true);
        define('KADUPUL_INSTALLER_WEB', true);
        $_SESSION = ['sess_user_id' => 1];
        eval('function read_config_option($name) { return 0; }
            function auth_session_check_eligibility($method) { return 0; }
            function is_realm_allowed($realm, $id) { return true; }');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
        $this->backend->authorize();
    });
});

test('worker refuses an uncommitted reservation without touching caller work', function (): void {
    isolated(function (): void {
        $this->database->beginTransaction();
        store('caller_owned', 'retained');
        expect(fn() => $this->backend->execute(str_repeat('a', 32)))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('caller-owned transaction');
        }, message: 'Worker accepted a caller-owned transaction.');
        expect($this->database->inTransaction())->toBeTrue()
            ->and($this->database->query("SELECT value FROM settings WHERE name='caller_owned'")->fetchColumn())->toBe('retained');
    });
});

test('explicit retry cannot replace an active reservation', function (): void {
    isolated(function (): void {
        define('IN_CACTI_INSTALL', true);
        define('KADUPUL_INSTALLER_WEB', true);
        $_SESSION = ['sess_user_id' => 1];
        eval('function read_config_option($name) { return 1; }
            function auth_session_check_eligibility($method) { return 0; }
            function is_realm_allowed($realm, $id) { return true; }');
        $receipt = job('waiting');
        store('installer_v13_job', $receipt);
        expect(fn() => $this->backend->start(str_repeat('a', 64), true, true))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('still active');
        }, message: 'Retry overwrote an active reservation.');
        expect($this->database->query("SELECT value FROM settings WHERE name='installer_v13_job'")->fetchColumn())->toBe($receipt);
    });
});

test('worker rejects disabled autocommit before its first table read', function (): void {
    isolated(function (): void {
        $this->database->exec('SET SESSION autocommit = 0');
        expect($this->database->inTransaction())->toBeFalse();
        try {
            $this->backend->execute(str_repeat('a', 32));
            $this->fail('Worker accepted a session that would leave its receipt uncommitted.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('require autocommit')
                ->and($this->database->inTransaction())->toBeFalse();
        } finally {
            $this->database->exec('SET SESSION autocommit = 1');
        }
        expect($this->database->query('SELECT name FROM settings')->fetchAll())->toBe([]);
    });
});

test('native snmp override accepts explicit zero and retains omitted values', function (): void {
    isolated(function (): void {
        $GLOBALS['local_db_cnn_id'] = $this->database;
        require_once dirname(__DIR__) . '/Helpers/PhpSource.php';
        $source = file_get_contents(dirname(__DIR__, 2) . '/install/functions.php');
        expect($source)->toBeString();
        eval(\test_php_function_source($source, 'set_install_config_option'));
        eval('function db_execute_prepared($sql, $parameters, $log = false, $database = null) { return $database->prepare($sql)->execute($parameters); }
            function log_install_high(...$arguments) {}
            function log_install_medium(...$arguments) {}');
        require dirname(__DIR__, 2) . '/lib/installer.php';
        $installer = (new \ReflectionClass(\Installer::class))->newInstanceWithoutConstructor();
        $setter = new \ReflectionMethod(\Installer::class, 'setAutomationOverride');
        $setter->invoke($installer, 1);
        $setter->invoke($installer, null);
        expect($this->database->query("SELECT value FROM settings WHERE name='install_automation_override'")->fetchColumn())->toBe('1');
        $setter->invoke($installer, 0);
        expect($this->database->query("SELECT value FROM settings WHERE name='install_automation_override'")->fetchColumn())->toBe('0')
            ->and((new \ReflectionProperty(\Installer::class, 'automationOverride'))->getValue($installer))->toBeFalse();
    });
});
