<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace PollerAcknowledgement;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php'), 'normalize_poller_multi_value_result'));
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/poller.php'), 'poller_delete_output_rows'));
function db_affected_rows()
{
    return $GLOBALS['ack_db']->query('SELECT changes()')->fetchColumn();
}
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/poller.php'), 'process_poller_output'));
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/poller.php'), 'process_poller_output_page'));
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/poller_realtime.php'), 'process_poller_output_rt'));
function cacti_sizeof($v)
{
    return is_array($v) ? count($v) : 0;
}
function cacti_log(...$args) {}
function read_config_option($key)
{
    return $key === 'realtime_cache_path' ? $GLOBALS['ack_dir'] : '';
}
function get_data_source_path(...$args)
{
    return $GLOBALS['ack_dir'] . '/user_1_1.rrd';
}
function array_rekey($rows, $key, $value)
{
    $mapped = array();
    foreach ($rows as $row) {
        $mapped[$row[$key]] = is_array($value) ? array_intersect_key($row, array_flip($value)) : $row[$value];
    }
    return $mapped;
}
function is_hexadecimal($value)
{
    return ctype_xdigit($value);
}

function dsstats_poller_output(...$args) {}
function dsdebug_poller_output(...$args) {}
function api_plugin_hook_function(...$args) {}
function boost_poller_on_demand(...$args)
{
    return true;
}
function db_fetch_assoc_prepared($sql, $params = array())
{
    if (strpos($sql, 'poller_data_template_field_mappings') !== false) {
        if (isset($GLOBALS['ack_mapping_results'])) {
            return array_shift($GLOBALS['ack_mapping_results']);
        }
        return array(array('keyname' => '1_value', 'data_source_name' => 'value'), array('keyname' => '1_hidden', 'data_source_name' => 'hidden'));
    }
    $statement = $GLOBALS['ack_db']->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(\PDO::FETCH_ASSOC);
}
function db_fetch_assoc($sql)
{
    return db_fetch_assoc_prepared($sql);
}
function db_fetch_cell($sql)
{
    return $GLOBALS['ack_db']->query($sql)->fetchColumn();
}
function db_execute_prepared($sql, $params)
{
    // SQLite expresses MySQL's binary cast as a BLOB cast.
    $sql = preg_replace('/\bCAST\(CONVERT\((output|\?) USING utf8mb4\) AS BINARY\)/', 'CAST($1 AS BLOB)', $sql);
    if ($GLOBALS['ack_result'] === false) {
        throw new \RuntimeException('Deleted samples without acknowledgement');
    }
    $statement = $GLOBALS['ack_db']->prepare($sql);
    return $statement->execute($params);
}
function rrdtool_function_update($updates, $pipe = false, &$completed = null, &$rejected = null, $rraBase = null)
{
    $rejected = [];
    if ($GLOBALS['ack_table'] === 'poller_output_realtime') {
        expect($rraBase)->toBe($GLOBALS['ack_dir']);
    }
    $GLOBALS['ack_updates'] = $updates;
    // A new timestamp arrives after selection but before the write completes.
    $GLOBALS['ack_db']->exec("INSERT INTO " . $GLOBALS['ack_table'] . " VALUES (1,'value','2020-01-02','43'" . ($GLOBALS['ack_table'] === 'poller_output_realtime' ? ',1' : '') . ")");
    $completed = array();
    if ($GLOBALS['ack_result'] !== false) {
        foreach ($updates as $path => $fields) {
            foreach ($fields['times'] as $time => $values) {
                $completed[$path][$time] = true;
            }
        }
    }
    return $GLOBALS['ack_result'];
}
beforeEach(function () {
    $this->pollerKeys = ['ack_mapping_results', 'ack_db', 'ack_dir', 'ack_result', 'ack_table', 'ack_updates', 'config', 'debug'];
    $this->savedPollerGlobals = array_intersect_key($GLOBALS, array_flip($this->pollerKeys));
    foreach (array('SQL_NO_CACHE' => '','POLLER_VERBOSITY_HIGH' => 4) as $key => $value) {
        if (!defined($key)) {
            define($key, $value);
        }
    }
    $GLOBALS['ack_dir'] = sys_get_temp_dir() . '/poller-ack-' . bin2hex(random_bytes(8));
    mkdir($GLOBALS['ack_dir'], 0700);
    file_put_contents($GLOBALS['ack_dir'] . '/rrd.php', '<?php');
    file_put_contents($GLOBALS['ack_dir'] . '/user_1_1.rrd', 'fixture');
    $GLOBALS['config'] = array('library_path' => $GLOBALS['ack_dir']);
    $GLOBALS['ack_db'] = new \Pdo\Sqlite('sqlite::memory:');
    $GLOBALS['ack_db']->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $GLOBALS['ack_db']->createFunction('UNIX_TIMESTAMP', 'strtotime', 1);
    $GLOBALS['ack_db']->exec("CREATE TABLE data_local(id INTEGER,data_template_id INTEGER); INSERT INTO data_local VALUES(1,0)");
    $GLOBALS['ack_db']->exec("CREATE TABLE poller_item(local_data_id INTEGER,rrd_name TEXT,rrd_num INTEGER,rrd_path TEXT); INSERT INTO poller_item VALUES(1,'value',1,'fixture.rrd')");
    $GLOBALS['ack_db']->exec('CREATE TABLE poller_output(local_data_id INTEGER,rrd_name TEXT,time TEXT,output TEXT)');
    $GLOBALS['ack_db']->exec('CREATE TABLE poller_output_realtime(local_data_id INTEGER,rrd_name TEXT,time TEXT,output TEXT,poller_id INTEGER)');
});
afterEach(function () {
    try {
        foreach (glob($GLOBALS['ack_dir'] . '/*') as $file) {
            unlink($file);
        }
        rmdir($GLOBALS['ack_dir']);
    } finally {
        foreach ($this->pollerKeys as $key) {
            unset($GLOBALS[$key]);
            if (array_key_exists($key, $this->savedPollerGlobals)) {
                $GLOBALS[$key] = $this->savedPollerGlobals[$key];
            }
        }
    }
});
test('normal and realtime processors delete only acknowledged samples and retain concurrent arrivals', function ($realtime, $result) {
    $GLOBALS['ack_table'] = $realtime ? 'poller_output_realtime' : 'poller_output';
    $GLOBALS['ack_result'] = $result;
    $GLOBALS['ack_db']->exec("INSERT INTO " . $GLOBALS['ack_table'] . " VALUES(1,'value','2020-01-01','42'" . ($realtime ? ',1' : '') . ")");
    $pipe = true;
    $actual = $realtime ? process_poller_output_rt($pipe, 1, 5) : process_poller_output($pipe, 1);
    expect($actual)->toBe($result);
    $values = $GLOBALS['ack_db']->query('SELECT output FROM ' . $GLOBALS['ack_table'] . ' ORDER BY time')->fetchAll(\PDO::FETCH_COLUMN);
    expect($values)->toBe($result === false ? array('42','43') : array('43'));
})->with(array(array(false,false),array(false,1),array(true,false),array(true,1)));

test('MULTI completeness counts active fields while retaining genuinely partial timestamps', function ($unused, $recent) {
    $db = $GLOBALS['ack_db'];
    $GLOBALS['debug'] = false;
    $GLOBALS['ack_table'] = 'poller_output';
    $GLOBALS['ack_result'] = 1;
    $db->exec("UPDATE data_local SET data_template_id=1; UPDATE poller_item SET rrd_name='',rrd_num=2");
    $db->exec('CREATE TABLE data_template_rrd(id INTEGER,local_data_id INTEGER,data_source_name TEXT,data_input_field_id INTEGER)');
    $db->exec("INSERT INTO data_template_rrd VALUES(1,1,'value',1),(2,1,'hidden',2)");
    $db->exec('CREATE TABLE graph_templates_item(task_item_id INTEGER); INSERT INTO graph_templates_item VALUES(1)');
    if (!$unused) {
        $db->exec('INSERT INTO graph_templates_item VALUES(2)');
    }
    // A partial group is retained while it may still complete, then discarded.
    $time = $recent ? date('Y-m-d H:i:s', time() - 60) : '2020-01-01';
    $db->exec("INSERT INTO poller_output VALUES(1,'','$time','value:42')");
    $pipe = true;
    process_poller_output($pipe, 1);
    $remaining = (int) $db->query("SELECT COUNT(*) FROM poller_output WHERE time='$time'")->fetchColumn();
    expect($remaining)->toBe($unused || !$recent ? 0 : 1);
    $sample = $GLOBALS['ack_updates']['fixture.rrd']['times'][strtotime($time)] ?? null;
    expect($sample)->toBe($unused ? array('value' => '42') : null);
})->with(array(true, false))->with(array('recent' => true, 'expired' => false));

test('an unparseable MULTI sample does not discard earlier complete samples for the same RRD', function () {
    $db = $GLOBALS['ack_db'];
    $GLOBALS['debug'] = false;
    $GLOBALS['ack_table'] = 'poller_output';
    $GLOBALS['ack_result'] = 1;
    $db->exec("UPDATE data_local SET data_template_id=1; UPDATE poller_item SET rrd_name='',rrd_num=1");
    $db->exec("CREATE TABLE data_template_rrd(id INTEGER,local_data_id INTEGER,data_source_name TEXT,data_input_field_id INTEGER); INSERT INTO data_template_rrd VALUES(1,1,'value',1)");
    $db->exec("CREATE TABLE data_input_fields(id INTEGER,data_name TEXT); INSERT INTO data_input_fields VALUES(1,'value')");
    $db->exec('CREATE TABLE graph_templates_item(task_item_id INTEGER); INSERT INTO graph_templates_item VALUES(1)');
    // Both samples are older than the expiry window; only the second has no mapped field.
    $db->exec("INSERT INTO poller_output VALUES(1,'','2020-01-01 00:00:00','value:42'),(1,'','2020-01-01 00:05:00','bogus:7')");
    $pipe = true;
    expect(process_poller_output($pipe, 1))->toBe(1);
    expect($GLOBALS['ack_updates']['fixture.rrd']['times'])->toBe(array(strtotime('2020-01-01 00:00:00') => array('value' => '42')));
    expect($db->query("SELECT COUNT(*) FROM poller_output WHERE rrd_name=''")->fetchColumn())->toBe(0);
});

test('malformed MULTI samples never manufacture unknown values or acknowledge an unwritten timestamp', function (string $output, bool $recent) {
    $db = $GLOBALS['ack_db'];
    $GLOBALS['debug'] = false;
    $GLOBALS['ack_table'] = 'poller_output';
    $GLOBALS['ack_result'] = 1;
    $db->exec("UPDATE data_local SET data_template_id=1; UPDATE poller_item SET rrd_name='',rrd_num=1");
    $db->exec("CREATE TABLE data_template_rrd(id INTEGER,local_data_id INTEGER,data_source_name TEXT,data_input_field_id INTEGER); INSERT INTO data_template_rrd VALUES(1,1,'value',1)");
    $db->exec("CREATE TABLE data_input_fields(id INTEGER,data_name TEXT); INSERT INTO data_input_fields VALUES(1,'value')");
    $db->exec('CREATE TABLE graph_templates_item(task_item_id INTEGER); INSERT INTO graph_templates_item VALUES(1)');
    $badTime = $recent ? date('Y-m-d H:i:s', time() - 60) : '2020-01-01 00:05:00';
    $insert = $db->prepare("INSERT INTO poller_output VALUES(1,'',?,?)");
    $insert->execute(['2020-01-01 00:00:00', 'value:42']);
    $insert->execute([$badTime, $output]);
    $pipe = true;

    expect(process_poller_output($pipe, 2))->toBe(1);
    expect($GLOBALS['ack_updates']['fixture.rrd']['times'])->toBe([
        strtotime('2020-01-01 00:00:00') => ['value' => '42'],
    ]);
    $remaining = $db->query("SELECT output FROM poller_output WHERE rrd_name='' ORDER BY time")->fetchAll(\PDO::FETCH_COLUMN);
    expect($remaining)->toBe($recent ? [$output] : []);
})->with(['empty' => '', 'whitespace' => ' ', 'diagnostic' => 'failed', 'extra colon' => 'value:bad:token', 'unmapped field' => 'bogus:7'])
    ->with(['recent' => true, 'expired' => false]);

test('a bare U MULTI sample is written as unknown for every mapped field and acknowledged', function (string $output, bool $recent) {
    $db = $GLOBALS['ack_db'];
    $GLOBALS['debug'] = false;
    $GLOBALS['ack_table'] = 'poller_output';
    $GLOBALS['ack_result'] = 1;
    $db->exec("UPDATE data_local SET data_template_id=1; UPDATE poller_item SET rrd_name='',rrd_num=1");
    $db->exec("CREATE TABLE data_template_rrd(id INTEGER,local_data_id INTEGER,data_source_name TEXT,data_input_field_id INTEGER); INSERT INTO data_template_rrd VALUES(1,1,'value',1)");
    $db->exec("CREATE TABLE data_input_fields(id INTEGER,data_name TEXT); INSERT INTO data_input_fields VALUES(1,'value')");
    $db->exec('CREATE TABLE graph_templates_item(task_item_id INTEGER); INSERT INTO graph_templates_item VALUES(1)');
    // cmd.php and Spine write a bare U when a MULTI script fails or times out.
    $unknownTime = $recent ? date('Y-m-d H:i:s', time() - 60) : '2020-01-01 00:05:00';
    $insert = $db->prepare("INSERT INTO poller_output VALUES(1,'',?,?)");
    $insert->execute(['2020-01-01 00:00:00', 'value:42']);
    $insert->execute([$unknownTime, $output]);
    $pipe = true;

    expect(process_poller_output($pipe, 2))->toBe(2);
    expect($GLOBALS['ack_updates']['fixture.rrd']['times'])->toBe([
        strtotime('2020-01-01 00:00:00') => ['value' => '42'],
        strtotime($unknownTime) => ['value' => 'U'],
    ]);
    expect($db->query("SELECT COUNT(*) FROM poller_output WHERE rrd_name=''")->fetchColumn())->toBe(0);
})->with(['bare' => 'U', 'padded' => ' U '])->with(['recent' => true, 'expired' => false]);

test('malformed MULTI tokens preserve sibling values and rows wait for write acknowledgement', function (string $output, array $expected, bool $written) {
    $db = $GLOBALS['ack_db'];
    $GLOBALS['debug'] = false;
    $GLOBALS['ack_table'] = 'poller_output';
    $GLOBALS['ack_result'] = $written ? 1 : false;
    $db->exec("UPDATE data_local SET data_template_id=1; UPDATE poller_item SET rrd_name='',rrd_num=2");
    $db->exec("CREATE TABLE data_template_rrd(id INTEGER,local_data_id INTEGER,data_source_name TEXT,data_input_field_id INTEGER); INSERT INTO data_template_rrd VALUES(1,1,'value',1),(2,1,'hidden',2)");
    $db->exec('CREATE TABLE graph_templates_item(task_item_id INTEGER); INSERT INTO graph_templates_item VALUES(1),(2)');
    $insert = $db->prepare("INSERT INTO poller_output VALUES(1,'','2020-01-01',?)");
    $insert->execute([$output]);
    $pipe = true;

    expect(process_poller_output($pipe, 1))->toBe($written ? 1 : false);
    expect($GLOBALS['ack_updates']['fixture.rrd']['times'][strtotime('2020-01-01')])->toBe($expected);
    expect($db->query("SELECT output FROM poller_output WHERE rrd_name=''")->fetchAll(\PDO::FETCH_COLUMN))->toBe($written ? [] : [$output]);
})->with([
    'bare token between valid fields' => ['value:42 broken hidden:13', ['value' => '42', 'hidden' => '13']],
    'extra colon after valid fields' => ['value:42 hidden:13 value:bad:token', ['value' => '42', 'hidden' => '13']],
    'zero and explicit unknown' => ['broken value:0 hidden:U', ['value' => '0', 'hidden' => 'U']],
])->with(['written' => true, 'write failed' => false]);

test('named scalar samples retain their numeric and unknown behavior', function (string $output, string $expected) {
    $db = $GLOBALS['ack_db'];
    $GLOBALS['debug'] = false;
    $GLOBALS['ack_table'] = 'poller_output';
    $GLOBALS['ack_result'] = 1;
    $db->exec("CREATE TABLE data_template_rrd(id INTEGER,local_data_id INTEGER,data_source_name TEXT,data_input_field_id INTEGER); INSERT INTO data_template_rrd VALUES(1,1,'value',1)");
    $db->exec("CREATE TABLE data_input_fields(id INTEGER,data_name TEXT); INSERT INTO data_input_fields VALUES(1,'value')");
    $insert = $db->prepare("INSERT INTO poller_output VALUES(1,'value','2020-01-01',?)");
    $insert->execute([$output]);
    $pipe = true;

    expect(process_poller_output($pipe, 1))->toBe(1);
    expect($GLOBALS['ack_updates']['fixture.rrd']['times'][strtotime('2020-01-01')])->toBe(['value' => $expected]);
    expect($db->query("SELECT COUNT(*) FROM poller_output WHERE time='2020-01-01'")->fetchColumn())->toBe(0);
})->with(['zero' => ['0', '0'], 'explicit unknown' => ['U', 'U'], 'invalid scalar' => ['not-a-number', 'U']]);

test('a failed mapping lookup retains samples until a later drain succeeds', function () {
    $GLOBALS['ack_mapping_results'] = [false, []];
    $GLOBALS['ack_table'] = 'poller_output';
    $GLOBALS['ack_result'] = 1;
    $GLOBALS['ack_db']->exec("INSERT INTO poller_output VALUES(1,'value','2020-01-01','42')");
    $pipe = true;

    expect(process_poller_output($pipe))->toBeFalse()
        ->and($GLOBALS['ack_db']->query('SELECT output FROM poller_output')->fetchColumn())->toBe('42')
        ->and(process_poller_output($pipe))->toBe(1)
        ->and($GLOBALS['ack_mapping_results'])->toBe([]);
});

test('pages of one drain reuse a successful empty mapping lookup', function () {
    $GLOBALS['ack_mapping_results'] = [[], false];
    $pipe = true;
    $blocked = [];
    $mappings = null;
    for ($page = 0; $page < 2; $page++) {
        expect(process_poller_output_page($pipe, 1, null, $count, $blocked, $next, $mappings))->toBe(0);
    }
    expect($GLOBALS['ack_mapping_results'])->toBe([false]);
});
