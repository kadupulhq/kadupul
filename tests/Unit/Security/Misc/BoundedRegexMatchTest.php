<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * A log viewer's filter is a regular expression from the request. Every match
 * against one runs through bounded_preg_match(), which lowers the backtracking
 * limit for that match only. A match that fails is no match for an inclusion
 * filter and hides the line for an exclusion filter. The shipped functions run
 * in this namespace, and the shipped files run in a child process.
 */

namespace BoundedRegexMatchTest;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';
require_once dirname(__DIR__, 3) . '/Helpers/ChildProcessCoverage.php';

if (!function_exists(__NAMESPACE__ . '\bounded_preg_match')) {
    $root = dirname(__DIR__, 4);

    foreach (array(array('lib/html_utility.php', array('validate_is_regex', 'regex_usable_error', 'is_usable_regex', 'bounded_preg_match')), array('lib/functions.php', array('determine_display_log_entry')), array('lib/clog_webapi.php', array('clog_line_is_excluded'))) as [$file, $names]) {
        foreach ($names as $name) {
            // test-only eval of source read from this repository, not external input
            eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source(file_get_contents($root . '/' . $file), $name)); // nosemgrep: php.lang.security.eval-use.eval-use
        }
    }
}

function __($text, ...$arguments)
{
    return $arguments ? vsprintf($text, $arguments) : $text;
}

function api_plugin_is_enabled($plugin)
{
    return false;
}

/* (a+)+$ against this many letters and a mismatch takes between 100,000 and 1,000,000 backtracking steps */
const BETWEEN_THE_LIMITS = 17;

beforeEach(function () {
    $this->savedIni = array('pcre.jit' => ini_get('pcre.jit'), 'pcre.backtrack_limit' => ini_get('pcre.backtrack_limit'));
});

afterEach(function () {
    foreach ($this->savedIni as $name => $value) {
        ini_set($name, $value);
    }
});

test('an ordinary expression matches as preg_match() does', function (string $regex, string $subject, string $open, string $close, int $matched) {
    expect(bounded_preg_match($regex, $subject, $open, $close))->toBe($matched)
        ->and(preg_match($open . $regex . $close, $subject))->toBe($matched);
})->with(array(
    'wrapped hit' => array('d.sk', 'ERROR: disk Full', '/', '/i', 1),
    'wrapped miss' => array('zzz', 'ERROR: disk Full', '/', '/i', 0),
    'as written hit' => array('/(Admin|Login)/', 'Admin login', '', '', 1),
    'as written miss' => array('/(Admin|Login)/', 'Poller finished', '', '', 0),
));

/* without JIT, so the step count does not depend on whether the build has one */
test('a match the configured limit allows fails at the lowered limit, which is then restored', function () {
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1000000');
    $subject = str_repeat('a', BETWEEN_THE_LIMITS) . 'b';

    /* unbounded, the configured limit lets the match finish */
    expect(preg_match('/(a+)+$/i', $subject))->toBe(0);
    $result = bounded_preg_match('(a+)+$', $subject, '/', '/i');
    // Assertion helpers can run another regular expression and overwrite this error.
    $error = preg_last_error();
    expect($result)->toBeFalse()
        ->and($error)->toBe(PREG_BACKTRACK_LIMIT_ERROR)
        ->and(ini_get('pcre.backtrack_limit'))->toBe('1000000');
});

test('a catastrophic expression against a long line fails and a raised limit is restored', function () {
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '5000000');

    expect(bounded_preg_match('(a+)+$', str_repeat('a', 5000) . 'b', '/', '/i'))->toBeFalse()
        ->and(preg_last_error())->toBe(PREG_BACKTRACK_LIMIT_ERROR)
        ->and(ini_get('pcre.backtrack_limit'))->toBe('5000000');
});

test('a lower configured limit is kept and restored', function () {
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '10');

    expect(bounded_preg_match('(a+)+$', str_repeat('a', 8) . 'b', '/', '/i'))->toBeFalse()
        ->and(ini_get('pcre.backtrack_limit'))->toBe('10');
});

test('an expression longer than the validator allows is not run', function () {
    expect(bounded_preg_match(str_repeat('a', 51), str_repeat('a', 51), '/', '/i'))->toBeFalse();
});

test('the log tail filter treats a failed match as no match and a failed exclusion as hidden', function (bool $matches, string $filter, string $line, bool $shown) {
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1000000');

    expect(determine_display_log_entry(99, $line, $filter, $matches) !== false)->toBe($shown);
})->with(array(
    'including, the match fails' => array(true, '(a+)+$', str_repeat('a', BETWEEN_THE_LIMITS) . 'b', false),
    'including, an ordinary hit' => array(true, 'd.sk', 'ERROR: disk Full', true),
    /* before, preg_match() returned false and the negation showed the line */
    'excluding, the match fails' => array(false, '(a+)+$', str_repeat('a', BETWEEN_THE_LIMITS) . 'b', false),
    'excluding, an ordinary miss' => array(false, 'zzz', 'ERROR: disk Full', true),
    'excluding, an ordinary hit' => array(false, 'd.sk', 'ERROR: disk Full', false),
));

test('the exclusion setting hides a line its match fails on at the configured limit', function () {
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1000000');

    expect(clog_line_is_excluded('/(a+)+$/', str_repeat('a', BETWEEN_THE_LIMITS) . 'b'))->toBeTrue()
        ->and(clog_line_is_excluded('/SNMP community/', 'Poller finished'))->toBeFalse();
});

test('the shipped helpers filter log lines as the tail view applies them', function () {
    $root = dirname(__DIR__, 4);
    $program = <<<'PHP'
function __($text, ...$arguments) { return $arguments ? vsprintf($text, $arguments) : $text; }
function api_plugin_is_enabled($plugin) { return false; }
require $argv[1] . '/lib/functions.php';
require $argv[1] . '/lib/html_utility.php';
ini_set('pcre.jit', '0');
ini_set('pcre.backtrack_limit', '1000000');
$failing = str_repeat('a', 17) . 'b';
$result = array(
    'including, the match fails' => determine_display_log_entry(-1, $failing, '(a+)+$', true),
    'including, an ordinary hit' => determine_display_log_entry(-1, 'ERROR: disk Full', 'd.sk', true),
    'excluding, the match fails' => determine_display_log_entry(-1, $failing, '(a+)+$', false),
    'excluding, an ordinary miss' => determine_display_log_entry(-1, 'ERROR: disk Full', 'zzz', false),
    'too long' => bounded_preg_match(str_repeat('a', 51), 'a'),
    'unusable' => regex_usable_error('a;b'),
    'validated only' => regex_usable_error('Admin|Login'),
    'limit' => ini_get('pcre.backtrack_limit'),
);
/* the helpers ran; the results are asserted by the parent */
$GLOBALS['nativeChildCoverageMarkers'][] = 'bounded-regex-filtered';
print json_encode($result, JSON_THROW_ON_ERROR);
PHP;
    $registration = child_coverage_registration(__FILE__, 'bounded-regex-native', array('log-tail-filter'), array('bounded-regex-filtered'), array('lib/html_utility.php', 'lib/functions.php'));
    $process = proc_open(
        child_coverage_command(array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $program, $root), $coverage_dir, $registration),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes
    );
    expect(is_resource($process))->toBeTrue();
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $stderr . $stdout)->and($stderr)->toBe('');
    child_coverage_collect($coverage_dir);

    expect(json_decode($stdout, true, 8, JSON_THROW_ON_ERROR))->toBe(array(
        'including, the match fails' => false,
        'including, an ordinary hit' => 'ERROR: disk Full',
        'excluding, the match fails' => false,
        'excluding, an ordinary miss' => 'ERROR: disk Full',
        'too long' => false,
        'unusable' => 'Kadupul regular expressions cannot include the semicolon character.',
        'validated only' => null,
        'limit' => '1000000',
    ));
});

test('log search matches any listed device, honors message types and returns the original line', function () {
    $devices = [7 => 'Rack A & B', 8 => 'Downstairs', 9 => 'Unrelated'];
    $line = 'ERROR: Device[8, 7] timed out';
    expect(determine_display_log_entry(4, $line, '^rack a & b$', true, $devices))->toBe($line)
        ->and(determine_display_log_entry(4, $line, 'rack', false, $devices))->toBeFalse()
        ->and(determine_display_log_entry(4, $line, 'unrelated', false, $devices))->toBe($line)
        ->and(determine_display_log_entry(4, $line, 'unrelated', true, $devices))->toBeFalse()
        ->and(determine_display_log_entry(2, $line, 'rack', true, $devices))->toBeFalse()
        ->and(determine_display_log_entry(4, $line, 'timed out', true, $devices))->toBe($line)
        ->and(determine_display_log_entry(4, 'ERROR: Device[17]', 'rack', true, $devices))->toBeFalse();
});

test('punctuation in a device name matches consistently in both filter modes', function () {
    $line = 'Device[7] timed out';
    foreach (['Rack (7)', 'Site [West]', 'Server + Storage', 'Edge/Dist'] as $description) {
        $devices = [7 => $description];
        expect(determine_display_log_entry(-1, $line, $description, true, $devices))->toBe($line)
            ->and(determine_display_log_entry(-1, $line, $description, false, $devices))->toBeFalse();
    }
});
