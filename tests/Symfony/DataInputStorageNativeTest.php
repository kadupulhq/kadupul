<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\DataInputStorageNative;

use Kadupul\DataInput\Application\DataInputDenied;
use Kadupul\DataInput\Infrastructure\Legacy\LegacyDataInputAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;

beforeEach(function (): void {
    $this->database = null;
    $this->name = '';
    $this->directory = '';
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!$dsn) {
        $this->markTestSkipped('Native MySQL/MariaDB DSN is required.');
    }
    $this->root = dirname(__DIR__, 2);
    $this->database = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->name = 'data_input_list_' . bin2hex(random_bytes(8));
    $this->database->exec('CREATE DATABASE `' . $this->name . '`');
    $this->database->exec('USE `' . $this->name . '`');
    $this->database->exec("CREATE TABLE settings(name VARCHAR(100) PRIMARY KEY,value TEXT) ENGINE=InnoDB;
            INSERT INTO settings VALUES('auth_method','1'),('guest_user','0');
            CREATE TABLE user_auth(id INT PRIMARY KEY,username TEXT,enabled TEXT,locked TEXT,must_change_password TEXT,password_change TEXT) ENGINE=InnoDB;
            INSERT INTO user_auth VALUES(9,'operator','on','','','');
            CREATE TABLE user_auth_realm(user_id INT,realm_id INT,PRIMARY KEY(user_id,realm_id)) ENGINE=InnoDB;
            INSERT INTO user_auth_realm VALUES(9,8),(9,2);
            CREATE TABLE user_auth_group(id INT PRIMARY KEY,enabled TEXT) ENGINE=InnoDB;
            CREATE TABLE user_auth_group_members(group_id INT,user_id INT,PRIMARY KEY(group_id,user_id)) ENGINE=InnoDB;
            CREATE TABLE user_auth_group_realm(group_id INT,realm_id INT,PRIMARY KEY(group_id,realm_id)) ENGINE=InnoDB;
            CREATE TABLE settings_user(user_id INT,name VARCHAR(100),value TEXT,PRIMARY KEY(user_id,name)) ENGINE=InnoDB;
            INSERT INTO settings_user VALUES(9,'twig_data_input_filter','original');
            CREATE TABLE data_input(id INT PRIMARY KEY,hash VARCHAR(32),name TEXT,type_id INT,input_string TEXT) ENGINE=InnoDB;
            INSERT INTO data_input VALUES(3,'11111111111111111111111111111111','Fixture',1,'fixture command');
            CREATE TABLE data_template_data(id INT PRIMARY KEY,local_data_id INT,data_input_id INT) ENGINE=InnoDB;");
    foreach (['data_input_fields', 'data_input_data', 'data_template_rrd'] as $table) {
        $this->database->exec('CREATE TABLE ' . $table . ' (id INT PRIMARY KEY) ENGINE=InnoDB');
    }
    $this->directory = sys_get_temp_dir() . '/' . $this->name;
    foreach (['', '/bin', '/include', '/lib'] as $folder) {
        mkdir($this->directory . $folder, 0700);
    }
    copy($this->root . '/bin/legacy-data-input.php', $this->directory . '/bin/legacy-data-input.php');
    copy($this->root . '/bin/worker-io.php', $this->directory . '/bin/worker-io.php');
    expect(hash_file('sha256', $this->directory . '/bin/legacy-data-input.php'))->toBe(hash_file('sha256', $this->root . '/bin/legacy-data-input.php'));
    copy($this->root . '/tests/Fixtures/data-input-list-native.php', $this->directory . '/include/cli_check.php');
    file_put_contents($this->directory . '/source.json', json_encode($this->root, JSON_THROW_ON_ERROR));
    file_put_contents($this->directory . '/database', $this->name);
    foreach (['api_data_source', 'poller', 'template', 'utility'] as $library) {
        file_put_contents($this->directory . '/lib/' . $library . '.php', '<?php');
    }
    file_put_contents($this->directory . '/lib/data_input_worker.php', '<?php require ' . var_export($this->root . '/lib/data_input_worker.php', true) . ';');
});

afterEach(function (): void {
    if ($this->database === null) {
        return;
    }
    $this->database->exec('DROP DATABASE IF EXISTS `' . $this->name . '`');
    if ($this->directory !== '') {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }
});

test('actual list worker persists only confirmed transactional preferences', function (string $engine, bool $fail, bool $allowed): void {
    $this->database->exec('ALTER TABLE settings_user ENGINE=' . $engine);
    if (!$allowed) {
        $this->database->exec('DELETE FROM user_auth_realm WHERE realm_id=2');
    }
    $scenario = ['engine' => $engine, 'fail_plugin' => $fail, 'allowed' => $allowed];
    $before = preferences();
    $result = worker($scenario);
    if ($engine !== 'InnoDB') {
        expect(preferences())->toBe($before, 'Nontransactional preferences must never survive a rejected list operation.');
    }
    if (!$allowed) {
        expect($result['status'])->toBe('denied')
            ->and($this->directory . '/preference-write')->not->toBeFile();
    } elseif ($engine !== 'InnoDB') {
        expect($result['status'])->toBe('failed')
            ->and($this->directory . '/preference-write')->not->toBeFile();
    } else {
        expect($result['status'])->toBe($fail ? 'failed' : 'ok')
            ->and($this->directory . '/preference-write')->toBeFile();
    }
    if ($allowed && $engine === 'InnoDB' && !$fail) {
        expect(preferences())->toBe(['twig_data_input_direction' => 'ASC', 'twig_data_input_filter' => 'Fixture', 'twig_data_input_rows' => '-1', 'twig_data_input_sort' => 'name'])
            ->and($result['result']['total'])->toBe(1);
    } else {
        expect(preferences())->toBe($before);
    }
})->with('list cases');

dataset('list cases', function (): array {
    return [['MyISAM', true, true], ['MyISAM', false, true], ['InnoDB', true, true], ['InnoDB', false, true], ['MyISAM', false, false]];
});

test('native group table probes preserve grant and missing table outcomes', function (?string $missing): void {
    $this->database->exec("DELETE FROM user_auth_realm WHERE realm_id=2;
            INSERT INTO user_auth_group VALUES(3,'on');
            INSERT INTO user_auth_group_members VALUES(3,9);
            INSERT INTO user_auth_group_realm VALUES(3,2);");
    if ($missing !== null) {
        $this->database->exec('DROP TABLE ' . $missing);
    }
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn(new Actor(9, 'operator'));
    $observed = tracedConnection();
    $connection = new readonly class ($observed) implements DatabaseConnection {
        public function __construct(private \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $access = new LegacyDataInputAccess($console, $connection);
    if ($missing !== null) {
        expect(fn() => $access->authorize())->toThrow(function (DataInputDenied $error): void {
            expect($error->anonymous)->toBeFalse();
        }, message: 'Missing native group table admitted a grant.');
        $tables = ['user_auth_group_realm', 'user_auth_group_members', 'user_auth_group'];
        expect($observed->probes)->toBe(array_map(static fn($table) => "SHOW TABLES LIKE '" . $table . "'", array_slice($tables, 0, array_search($missing, $tables, true) + 1)));
        return;
    }
    expect($access->authorize()->id)->toBe(9);
    $observed->beginTransaction();
    try {
        $access->assertCurrent(9);
    } finally {
        $observed->rollBack();
    }
    expect($observed->probes)->toBe(array_merge(...array_fill(0, 2, ["SHOW TABLES LIKE 'user_auth_group_realm'", "SHOW TABLES LIKE 'user_auth_group_members'", "SHOW TABLES LIKE 'user_auth_group'"])));
})->with('group table cases');

test('native group probe query exception retains denied outcome', function (): void {
    $observed = tracedConnection();
    $this->database->exec('DROP DATABASE `' . $this->name . '`');
    $console = $this->createMock(ConsoleAccess::class);
    $connection = new readonly class ($observed) implements DatabaseConnection {
        public function __construct(private \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $access = new LegacyDataInputAccess($console, $connection);
    $method = new \ReflectionMethod($access, 'groupTablesExist');
    expect($method->invoke($access, $observed))->toBeFalse()
        ->and($observed->probes)->toBe(["SHOW TABLES LIKE 'user_auth_group_realm'"]);
});

function tracedConnection(): \PDO
{
    $db = new class (getenv('KADUPUL_TEST_MYSQL_DSN'), getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]) extends \PDO {
        public array $probes = [];
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
        {
            if (str_starts_with($query, 'SHOW TABLES LIKE ')) {
                $this->probes[] = $query;
            }
            return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
        }
    };
    $db->exec('USE `' . test()->name . '`');
    return $db;
}

dataset('group table cases', function (): array {
    return [[null], ['user_auth_group_realm'], ['user_auth_group_members'], ['user_auth_group']];
});

function preferences(): array
{
    return test()->database->query('SELECT name,value FROM settings_user WHERE user_id=9 ORDER BY name')->fetchAll(\PDO::FETCH_KEY_PAIR);
}

test('child coverage excludes only the owned var directory', function (): void {
    foreach ([$this->root, '/var/www/html[fixture]~'] as $root) {
        $exclude = coverageExclusion($root);
        expect(preg_match($exclude, $root . '/lib/data_input_worker.php'))->toBe(0)
            ->and(preg_match($exclude, $root . '/bin/legacy-data-input.php'))->toBe(0)
            ->and(preg_match($exclude, $root . '/var/cache/container.php'))->toBe(1)
            ->and(preg_match($exclude, $root . '/include/vendor/autoload.php'))->toBe(1)
            ->and(preg_match($exclude, $root . '/tests/Fixtures/data-input-list-native.php'))->toBe(1)
            ->and(preg_match($exclude, $root . '-sibling/var/application.php'))->toBe(0)
            ->and(preg_match($exclude, '/var/another-application/lib/worker.php'))->toBe(0);
    }
});

function coverageExclusion(string $root): string
{
    return '~/(include/vendor|tests)/|^' . preg_quote($root . '/var/', '~') . '~';
}

function worker(array $scenario): array
{
    file_put_contents(test()->directory . '/scenario.json', json_encode($scenario, JSON_THROW_ON_ERROR));
    $coverage = \PHPUnit\Runner\CodeCoverage::instance()->isActive() ? \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage() : null;
    $environment = getenv();
    if ($coverage !== null) {
        $environment['KADUPUL_LIST_NATIVE_COVERAGE'] = '1';
    }
    $command = [PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcov.directory=/', '-d', 'pcov.exclude=' . coverageExclusion(test()->root), test()->directory . '/bin/legacy-data-input.php'];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    expect($process)->toBeResource();
    fwrite($pipes[0], json_encode(['actor' => 9, 'id' => 0, 'nonce' => 'native-list', 'action' => 'list', 'payload' => ['filter' => 'Fixture']], JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    expect($errors)->toBe('')
        ->and($out)->toMatch('/^KADUPUL_DATA_INPUT_RESULT=(\{[^\r\n]+\})\n$/');
    $result = json_decode(substr($out, strlen('KADUPUL_DATA_INPUT_RESULT=')), true, flags: JSON_THROW_ON_ERROR);
    expect($status)->toBe($result['status'] === 'ok' ? 0 : 1);
    if ($coverage !== null) {
        require_once test()->root . '/tests/Helpers/NativeChildCoverageEvidence.php';
        $reports = glob(test()->directory . '/*.coverage');
        expect($reports)->toHaveCount(1);
        $sources = ['composer.lock', 'tests/composer.lock', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'tests/Symfony/DataInputStorageNativeTest.php', 'bin/legacy-data-input.php', 'lib/data_input_worker.php', 'src/DataInput/Domain/DataInputState.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php'];
        $markers = ['actual-list-worker-terminated'];
        $hits = ['bin/legacy-data-input.php', 'lib/data_input_worker.php'];
        $child = \NativeChildCoverageEvidence::load($reports[0], test()->root, 'tests/Fixtures/data-input-list-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $sources, $markers, $hits);
        static $verified = false;
        if (!$verified) {
            expect(\NativeChildCoverageEvidence::verifyRejections($reports[0], test()->root, 'tests/Fixtures/data-input-list-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $sources, $markers, $hits, 'lib/boost.php'))->toBe(28);
            $verified = true;
        }
        $coverage->merge($child);
    }
    return $result;
}
