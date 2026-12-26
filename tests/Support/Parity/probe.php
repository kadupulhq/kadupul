<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Application\Port\UpdateEntry;
use Kadupul\Graphing\Infrastructure\Persistence\DbalTreeAccess;
use Kadupul\Graphing\Infrastructure\Rrd\RrdUpdateFormatter;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Monitoring\Contract\RrdDataSourceType;
use Kadupul\Telemetry\Contract\GaugeValue;
use Kadupul\Telemetry\Contract\UnknownValue;
use Kadupul\Tests\Graphing\Fakes\FixedClock;
use Kadupul\Tests\Graphing\GraphingSamples;

require dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

date_default_timezone_set('UTC');
mt_srand(12345);
set_error_handler(static function (int $level, string $message): never {
    throw new ErrorException($message, 0, $level);
});

final class ProbeState
{
    public static string $toolVersion = '1.7.2';
    public static int $reads = 0;
    public static string $kind;
    /** @var array{type:string,value:string} */
    public static array $row;
    /** @var list<list<string>> */
    public static array $commands = [];
    public static Doctrine\DBAL\Connection $connection;
}

function legacyFunction(string $name): callable
{
    if (!is_callable($name)) {
        throw new LogicException('Missing legacy entry point');
    }
    return $name;
}

function probeSource(string $file): string
{
    $source = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
    if ($source === false) {
        throw new RuntimeException('Missing legacy source');
    }
    return $source;
}

/** @param array<mixed> $items */
function cacti_sizeof(array $items): int
{
    return count($items);
}

function read_config_option(string $key): int
{
    return match ($key) {
        'auth_method' => 1,
        'storage_location' => 0,
        default => throw new LogicException('Unexpected configuration read'),
    };
}

function get_rrdtool_version(): string
{
    return ProbeState::$toolVersion;
}

function cacti_version_compare(string $a, string $b, string $op): bool
{
    return version_compare($a, $b, $op);
}

const RRDTOOL_OUTPUT_STDOUT = 1;

function rrdtool_execute(string $command): void
{
    ProbeState::$commands[] = explode(' ', $command);
}

/**
 * @param list<array{int,?string}> $input
 * @return list<list<string>>
 */
function updates(bool $legacy, array $input, string $source): array
{
    $rows = [];
    if ($legacy) {
        eval(test_php_function_source($source, 'rrdtool_function_update'));
        $times = [];
        foreach ($input as [$second, $value]) {
            $times[$second] = ['speed' => $value];
        }
        $update = legacyFunction('rrdtool_function_update');
        $processed = $update(['sample.rrd' => ['data_template_id' => 0, 'times' => $times]]);
        if ($processed !== count($input)) {
            throw new LogicException('Missing RRD updates');
        }
        foreach (ProbeState::$commands as $args) {
            if (array_slice($args, 0, 4) !== ['update', 'sample.rrd', '--skip-past-updates', '--template'] || count($args) !== 6) {
                throw new LogicException('Unexpected legacy command');
            }
            $rows[] = array_slice($args, 4);
        }
    } else {
        $entries = [];
        foreach ($input as $i => [$second, $value]) {
            $reading = $value === null ? UnknownValue::instance() : GaugeValue::fromString($value);
            $entries[] = new UpdateEntry($i, GraphingSamples::sample($reading, $second), 'speed', RrdDataSourceType::Gauge);
        }
        $formatter = new RrdUpdateFormatter(new FixedClock(GraphingSamples::at(1000003600)));
        $plan = $formatter->format($entries, null);
        if ($plan->rejections !== []) {
            throw new LogicException('Unexpected refusal');
        }
        foreach ($plan->updates as $update) {
            $args = $update->command->arguments;
            if ($update->command->verb !== 'update' || $args[0] !== '--template') {
                throw new LogicException('Unexpected modern command');
            }
            ProbeState::$commands[] = ['update', 'sample.rrd', ...$args];
            foreach (array_slice($args, 2) as $point) {
                $rows[] = [$args[1], $point];
            }
        }
    }
    return $rows;
}

function auth_perm_cache_check_reset(int $user): void
{
    // A fresh process starts with an empty permission cache.
}

/**
 * @param list<int|string> $parameters
 */
function db_fetch_cell_prepared(string $sql, array $parameters): mixed
{
    if (preg_replace('/\s+/', ' ', $sql) !== 'SELECT policy_trees FROM user_auth WHERE id = ?') {
        throw new LogicException('Unexpected policy lookup');
    }
    return ProbeState::$connection->fetchOne('SELECT policy_trees FROM user_auth WHERE id = ?', $parameters);
}

/**
 * @param list<int|string> $parameters
 * @return list<array<string,mixed>>
 */
function db_fetch_assoc_prepared(string $sql, array $parameters): array
{
    // Only the three literal, parameterized reads in is_tree_allowed are valid here.
    $direct = 'SELECT user_id FROM user_auth_perms WHERE user_id = ? AND type = 2 AND item_id = ?';
    $groups = "SELECT uag.id, uag.policy_trees FROM user_auth_group AS uag INNER JOIN user_auth_group_members AS uagm ON uag.id = uagm.group_id WHERE uag.enabled = 'on' AND uagm.user_id = ?";
    $exceptions = 'SELECT group_id FROM user_auth_group_perms WHERE group_id = ? AND type = 2 AND item_id = ?';
    return match (preg_replace('/\s+/', ' ', $sql)) {
        $direct => ProbeState::$connection->fetchAllAssociative($direct, $parameters),
        $groups => ProbeState::$connection->fetchAllAssociative($groups, $parameters),
        $exceptions => ProbeState::$connection->fetchAllAssociative($exceptions, $parameters),
        default => throw new LogicException('Unexpected tree permission query'),
    };
}

/**
 * A recorded storage boundary for get_cdef_item_name and get_vdef_item_name.
 * @param list<int> $arguments
 * @return array{type:string,value:string}
 */
function db_fetch_row_prepared(string $sql, array $arguments): array
{
    if ($sql !== 'SELECT type, value FROM ' . ProbeState::$kind . '_items WHERE id = ?' || $arguments !== [7] || ++ProbeState::$reads !== 1) {
        throw new LogicException('Unexpected graph definition query');
    }
    return ProbeState::$row;
}

/** @param array{int,string,string} $input */
function tokenValue(string $kind, bool $legacy, array $input): string
{
    [$type, $value, $version] = $input;
    if (!$legacy) {
        return $kind === 'cdef'
            ? Kadupul\GraphDefinition\Domain\CdefFunctions::rpn($type, $value, $version)
            : Kadupul\GraphDefinition\Domain\VdefFunctions::rrdValue($type, $value);
    }
    global $cdef_functions, $cdef_operators, $vdef_functions;
    ProbeState::$toolVersion = $version;
    ProbeState::$kind = $kind;
    $arrays = probeSource('include/global_arrays.php');
    $start = strpos($arrays, '$cdef_operators = array(');
    $end = strpos($arrays, '$vdef_item_types = array(');
    if ($start === false || $end === false || $start >= $end) {
        throw new LogicException('Legacy function vocabulary is unavailable');
    }
    eval(substr($arrays, $start, $end - $start));
    $function = 'get_' . $kind . '_item_name';
    eval(test_php_function_source(probeSource('lib/' . $kind . '.php'), $function));
    if (!is_callable($function)) {
        throw new LogicException('Missing legacy item lookup');
    }
    $token = $function(7);
    if (!is_string($token) || ProbeState::$reads !== 1) {
        throw new LogicException('Legacy lookup did not run');
    }
    return $token;
}

/**
 * @param array{int,bool,?string} $input
 * @return array{value:bool,before:array<mixed>,after:array<mixed>}
 */
function permission(bool $legacy, array $input, string $backend): array
{
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || preg_match('/^mysql:host=127[.]0[.]0[.]1;port=([0-9]+);dbname=cacti_boost_contract;charset=utf8mb4$/D', $dsn, $match) !== 1) {
        throw new RuntimeException('Expected the disposable CI MySQL service');
    }
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER');
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD');
    if ($user === false || $password === false) {
        throw new RuntimeException('Missing fixture credentials');
    }
    $params = ['driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => (int) $match[1],
        'user' => $user, 'password' => $password];
    $admin = DriverManager::getConnection($params);
    $version = $admin->fetchOne('SELECT VERSION()');
    if (!is_string($version)) {
        throw new RuntimeException('Missing engine identity');
    }
    $engine = str_contains($version, 'MariaDB') ? 'mariadb' : 'mysql';
    if ($backend !== $engine . ':' . implode('.', array_slice(explode('.', $version), 0, 2))) {
        throw new RuntimeException('Unexpected backend ' . $version);
    }
    $schema = 'kadupul_parity_' . bin2hex(random_bytes(12));
    $admin->createSchemaManager()->createDatabase($schema);
    try {
        $db = ProbeState::$connection = DriverManager::getConnection($params + ['dbname' => $schema]);
        $tables = [
            'user_auth' => 'id INT, policy_trees INT',
            'user_auth_perms' => 'user_id INT, type INT, item_id INT',
            'user_auth_group' => 'id INT, enabled VARCHAR(2), policy_trees INT',
            'user_auth_group_members' => 'group_id INT, user_id INT',
            'user_auth_group_perms' => 'group_id INT, type INT, item_id INT',
        ];
        foreach ($tables as $table => $columns) {
            $db->executeStatement("CREATE TABLE $table ($columns) ENGINE=InnoDB");
        }
        [$policy, $exception, $group] = $input;
        $db->executeStatement('INSERT INTO user_auth VALUES (5, ?)', [$policy]);
        if ($exception) {
            $db->executeStatement('INSERT INTO user_auth_perms VALUES (5,2,3)');
        }
        if ($group !== null) {
            $db->executeStatement('INSERT INTO user_auth_group VALUES (7,?,2)', [$group]);
            $db->executeStatement('INSERT INTO user_auth_group_members VALUES (7,5)');
            $db->executeStatement('INSERT INTO user_auth_group_perms VALUES (7,2,3)');
        }
        $snapshot = static fn() => [
            $db->fetchAllAssociative('SELECT * FROM user_auth'),
            $db->fetchAllAssociative('SELECT * FROM user_auth_perms'),
            $db->fetchAllAssociative('SELECT * FROM user_auth_group'),
            $db->fetchAllAssociative('SELECT * FROM user_auth_group_members'),
            $db->fetchAllAssociative('SELECT * FROM user_auth_group_perms'),
        ];
        $before = $snapshot();
        $db->executeStatement('START TRANSACTION READ ONLY');
        if ($legacy) {
            $_SESSION = [];
            $source = probeSource('lib/auth.php');
            foreach (['auth_check_perms', 'is_tree_allowed'] as $function) {
                eval(test_php_function_source($source, $function));
            }
            $allowed = legacyFunction('is_tree_allowed');
            if (!is_bool($value = $allowed(3, 5))) {
                throw new LogicException('Invalid tree policy response');
            }
        } else {
            $console = new class implements ConsoleAccess {
                public function consoleActor(): ?Actor
                {
                    throw new LogicException('Unexpected identity lookup');
                }

                public function canManageDevices(Actor $actor): bool
                {
                    throw new LogicException('Unexpected device permission check');
                }
            };
            $value = (new DbalTreeAccess($console, $db))->allowsTree(5, 3);
        }
        $after = $snapshot();
        $db->executeStatement('ROLLBACK');
        return compact('value', 'before', 'after');
    } finally {
        $admin->createSchemaManager()->dropDatabase($schema);
    }
}

$request = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (!is_array($request) || !array_is_list($request) || count($request) !== 5) {
    throw new InvalidArgumentException('Expected one probe request');
}
[$contract, $side, $input, $source, $backend] = $request;
if (!is_array($input) || !array_is_list($input) || !is_string($source) || !is_string($backend)) {
    throw new InvalidArgumentException('Invalid probe request');
}
$legacy = $side === 'legacy';
if ($contract === 'rrd.update' || $contract === 'rrd.graph') {
    $samples = [];
    foreach ($input as $sample) {
        if (!is_array($sample) || array_keys($sample) !== [0, 1] || !is_int($sample[0]) || !(is_string($sample[1]) || $sample[1] === null)) {
            throw new InvalidArgumentException('Expected timestamp and reading');
        }
        $samples[] = [$sample[0], $sample[1]];
    }
    file_put_contents('sample.rrd', 'fixture');
    $snapshot = static fn() => [scandir('.'), hash_file('sha256', 'sample.rrd')];
    $before = $snapshot();
    $value = updates($legacy, $samples, $source);
    if ($contract === 'rrd.graph') {
        $value = ProbeState::$commands;
    }
    $after = $snapshot();
    $result = compact('value', 'before', 'after');
} elseif (in_array($contract, ['cdef.token', 'vdef.token'], true)) {
    if (count($input) !== 3 || !is_int($input[0]) || !is_string($input[1]) || !is_string($input[2])) {
        throw new InvalidArgumentException('Invalid stored row');
    }
    ProbeState::$row = ['type' => (string) $input[0], 'value' => $input[1]];
    $before = [ProbeState::$row, scandir('.')];
    $value = tokenValue(explode('.', $contract)[0], $legacy, $input);
    $after = [ProbeState::$row, scandir('.')];
    $result = compact('value', 'before', 'after');
} elseif ($contract === 'permissions.tree') {
    if (count($input) !== 3 || !is_int($input[0]) || !is_bool($input[1]) || !(is_string($input[2]) || $input[2] === null)) {
        throw new InvalidArgumentException('Invalid permission inputs');
    }
    $result = permission($legacy, $input, $backend);
} else {
    throw new LogicException('Unknown contract');
}
print json_encode($result, JSON_THROW_ON_ERROR);
