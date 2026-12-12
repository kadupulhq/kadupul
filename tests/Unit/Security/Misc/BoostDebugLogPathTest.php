<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Boost appends its debug output to path_boost_log, so the settings page must
 * refuse a name that does not end in .log, and Boost must ignore such a value
 * if one is already stored (GHSA-m6wx-f538-m6q3). The settings cases run the
 * shipped save rules; the Boost cases run the shipped functions in a child process.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function boost_log_child(string $program, array $input = array(), ?string $cwd = null): array
{
    $pipes = array();
    $process = proc_open(
        array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $program),
        array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes,
        $cwd
    );
    fwrite($pipes[0], json_encode($input));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    expect($stderr)->toBe('')->and($status)->toBe(0);

    return json_decode($stdout, true) ?? array('raw' => $stdout);
}

function boost_log_functions(string $file, array $names): string
{
    $source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);
    $code = '';

    foreach ($names as $name) {
        $code .= test_php_function_source($source, $name) . "\n";
    }

    return $code;
}

/**
 * Save path_boost_log through the settings rules the Symfony settings page
 * uses, in a child process, and report the writes, the settings.php message
 * IDs and the fields marked in error.
 */
function boost_log_settings_save(string $value): array
{
    return boost_log_child('require ' . var_export(dirname(__DIR__, 4) . '/include/vendor/autoload.php', true) . ';
        $value = json_decode(stream_get_contents(STDIN), true)["value"];
        $paths = new class implements \Kadupul\Platform\Domain\Settings\SettingsPaths {
            public function isDirectory(string $path): bool { return false; }
            public function exists(string $path): bool { return false; }
        };
        $field = new \Kadupul\Platform\Domain\Settings\SettingsField("path_boost_log", "filepath", "Boost debug log", "", "", "");
        $change = (new \Kadupul\Platform\Domain\Settings\SettingsSubmission($paths, static fn(): bool => false, static fn(): bool => true))->evaluate(array($field), array("path_boost_log" => $value), "");
        print json_encode(array(
            "calls" => array(
                "saved" => array_map(static fn(array $write): array => array($write["name"], $write["value"]), $change->writes),
                "messages" => $change->valid() ? array(1) : array(35, ...$change->errors),
            ),
            "error_fields" => $change->invalid,
        ));', array('value' => $value));
}

test('the settings page saves a blank or .log Boost debug log path', function (string $value) {
    $result = boost_log_settings_save($value);

    expect($result['calls']['saved'])->toBe(array(array('path_boost_log', $value)))
        ->and($result['error_fields'])->toBe(array())
        ->and($result['calls']['messages'])->toBe(array(1));
})->with(array('blank' => '', 'log file' => '/var/log/kadupul/boost.log'));

test('the settings page refuses a Boost debug log path that does not end in .log', function (string $value, int $error) {
    $result = boost_log_settings_save($value);

    expect($result['calls']['saved'])->toBe(array())
        ->and($result['error_fields'])->toBe(array('path_boost_log'))
        ->and($result['calls']['messages'])->toBe(array(35, $error));
})->with(array(
    'PHP file' => array('/var/www/kadupul/boost.php', 9),
    'no extension' => array('/var/log/kadupul/boost', 9),
    'upper case extension' => array('/var/log/kadupul/boost.LOG', 9),
    'log directory, other file' => array('/var/log/boost.log/boost.txt', 9),
));

test('a .log Boost debug log path still gets the path name check', function () {
    $result = boost_log_settings_save('/var/log/kadupul/boost log.log');

    expect($result['error_fields'])->toBe(array('path_boost_log'))
        ->and($result['calls']['messages'])->toBe(array(35, 36));
});

test('Boost ignores a stored debug log path that does not end in .log', function (string $stored, string $expected, bool $warned) {
    $program = '$GLOBALS["input"] = json_decode(stream_get_contents(STDIN), true); $GLOBALS["logged"] = array();'
        . 'function read_config_option($name, $force = false) { return $name === "path_boost_log" ? $GLOBALS["input"]["stored"] : ""; }'
        . 'function cacti_log($message, ...$args) { $GLOBALS["logged"][] = $message; }'
        . boost_log_functions('lib/boost.php', array('boost_debug_log_path'))
        . 'print json_encode(array("path" => boost_debug_log_path(), "logged" => $GLOBALS["logged"]));';

    $result = boost_log_child($program, array('stored' => $stored));

    expect($result['path'])->toBe($expected)
        ->and($result['logged'] !== array())->toBe($warned);
})->with(array(
    'blank' => array('', '', false),
    'log file' => array('/var/log/kadupul/boost.log', '/var/log/kadupul/boost.log', false),
    'PHP file' => array('/var/www/kadupul/boost.php', '', true),
));

test('Boost opens its debug log only through the checked path', function () {
    $root = dirname(__DIR__, 4);

    foreach (array('poller_boost.php', 'lib/boost.php') as $file) {
        $source = file_get_contents($root . '/' . $file);

        // Remaining direct reads only decide whether to print debug text.
        expect(preg_match_all("/\\\$\\w+\\s*=\\s*read_config_option\\('path_boost_log'\\)/", $source))->toBe(0, $file);
    }
});

test('the poller handoff refuses a stored non-log redirect and keeps an admitted log', function (string $suffix, bool $allowed) {
    $work = sys_get_temp_dir() . '/kadupul-boostredirect-' . bin2hex(random_bytes(6));
    mkdir($work . '/lib', 0700, true);
    file_put_contents($work . '/lib/poller.php', "<?php\n");
    $path = $work . '/boost.' . $suffix;
    file_put_contents($path, 'owned fixture');

    $library = file_get_contents(dirname(__DIR__, 4) . '/lib/boost.php');
    // The old caller reads the setting directly and has no helper dependency.
    // Keep it executable so the regression reaches the actual old handoff.
    $helper = '';
    try {
        $helper = test_php_function_source($library, 'boost_debug_log_path');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Function not found: boost_debug_log_path') {
            throw $error;
        }
    }

    $program = '$input = json_decode(stream_get_contents(STDIN), true);'
        . '$GLOBALS["input"] = $input; $GLOBALS["commands"] = array();'
        . '$config = array("base_path" => $input["base"], "library_path" => $input["base"] . "/lib", "cacti_server_os" => "unix");'
        . 'function read_config_option($name) { return array("boost_rrd_update_enable" => "on", "path_boost_log" => $GLOBALS["input"]["path"], "path_php_binary" => PHP_BINARY)[$name] ?? ""; }'
        . 'function boost_update_snmp_statistics() {}'
        . 'function boost_debug($message) {}'
        . 'function cacti_log(...$args) {}'
        . 'function cacti_escapeshellarg($value) { return escapeshellarg($value); }'
        . 'function exec_background(...$args) { $GLOBALS["commands"][] = $args; }'
        . $helper . "\n"
        . test_php_function_source($library, 'boost_poller_bottom') . "\n"
        . 'boost_poller_bottom(); print json_encode($GLOBALS["commands"]);';

    try {
        $calls = boost_log_child($program, array('base' => $work, 'path' => $path));
        expect($calls)->toHaveCount(1)
            ->and(str_contains($calls[0][1], '--debug'))->toBe($allowed);
        if ($allowed) {
            expect($calls[0][2])->toContain('>>')->toContain($path);
        } else {
            expect($calls[0][2])->toBe('');
        }
        expect(file_get_contents($path))->toBe('owned fixture');
    } finally {
        unlink($path);
        unlink($work . '/lib/poller.php');
        rmdir($work . '/lib');
        rmdir($work);
    }
})->with(array('stored PHP path' => array('php', false), 'admitted log path' => array('log', true)));
