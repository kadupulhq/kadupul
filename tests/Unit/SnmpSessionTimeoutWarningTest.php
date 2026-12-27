<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Runtime regression test for the SNMP timeout warnings in lib/snmp.php.
 *
 * The bundled SNMP class stores the session timeout in milliseconds. The
 * walk, get and getnext helpers used to divide it by 1000 again, so a 500 ms
 * timeout was logged as 0.5 ms or 1 ms. This test loads the three production
 * functions into this namespace, runs them against a session that reports a
 * timeout, and checks the logged line.
 */

namespace SnmpSessionTimeoutWarningTest;

require_once __DIR__ . '/../Helpers/PhpSource.php';

const POLLER_VERBOSITY_HIGH = 4;
const POLLER_VERBOSITY_DEBUG = 5;
const SNMP_STRING_OUTPUT_GUESS = 1;

final class SNMP
{
    public const ERRNO_TIMEOUT = 2;
}

/**
 * A session whose every request fails with a timeout.
 */
final class TimedOutSession
{
    public array $info = ['timeout' => 500, 'hostname' => 'router-1'];
    public int $bulk_walk_size = 10;
    public $value_output_format;

    public function walk($oid, $suffix_as_key = false, $max_repetitions = -1, $non_repeaters = 0)
    {
        return false;
    }

    public function get($oid)
    {
        return false;
    }

    public function getnext($oid)
    {
        return false;
    }

    public function getErrno(): int
    {
        return SNMP::ERRNO_TIMEOUT;
    }
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '')
{
    $GLOBALS['snmp_timeout_warning_logs'][] = [$message, $output, $environ, $level];
}

function cacti_sizeof($value)
{
    return is_countable($value) ? count($value) : 0;
}

function format_snmp_string($string, $snmp_oid_included, $value_output_format = SNMP_STRING_OUTPUT_GUESS, $strip_alpha = false)
{
    return $string;
}

$snmpSource = file_get_contents(__DIR__ . '/../../lib/snmp.php');

/* eval() runs only function source read from lib/snmp.php in this repository,
 * never external input, so the test exercises the production code without
 * loading lib/snmp.php's include-time setup. */
foreach (['cacti_snmp_timeout_ms', 'cacti_snmp_session_read', 'cacti_snmp_log_session_error', 'cacti_snmp_session_walk', 'cacti_snmp_session_get', 'cacti_snmp_session_getnext'] as $snmpFunction) {
    if (!function_exists(__NAMESPACE__ . '\\' . $snmpFunction)) {
        eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source($snmpSource, $snmpFunction)); // nosemgrep: php.lang.security.eval-use.eval-use
    }
}

beforeEach(function () {
    $GLOBALS['snmp_timeout_warning_logs'] = [];
});

test('walk logs the configured timeout in milliseconds', function () {
    expect(cacti_snmp_session_walk(new TimedOutSession(), '.1.3.6.1.2.1.1.1'))->toBe([]);

    expect($GLOBALS['snmp_timeout_warning_logs'])->toBe([
        ["WARNING: SNMP Error:'Timeout (500 ms)', Device:'router-1', OID:'.1.3.6.1.2.1.1.1'", false, 'SNMP', POLLER_VERBOSITY_HIGH],
    ]);
});

test('get logs the configured timeout in milliseconds', function () {
    expect(cacti_snmp_session_get(new TimedOutSession(), '.1.3.6.1.2.1.1.3.0'))->toBeFalse();

    expect($GLOBALS['snmp_timeout_warning_logs'])->toBe([
        ["WARNING: SNMP Error:'Timeout (500 ms)', Device:'router-1', OID:'.1.3.6.1.2.1.1.3.0'", false, 'SNMP', POLLER_VERBOSITY_HIGH],
    ]);
});

test('getnext logs the configured timeout in milliseconds', function () {
    expect(cacti_snmp_session_getnext(new TimedOutSession(), '.1.3.6.1.2.1.1.5'))->toBeFalse();

    expect($GLOBALS['snmp_timeout_warning_logs'])->toBe([
        ["WARNING: SNMP Error:'Timeout (500 ms)', Device:'router-1', OID:'.1.3.6.1.2.1.1.5'", false, 'SNMP', POLLER_VERBOSITY_HIGH],
    ]);
});

if (class_exists('\SNMP')) {
    /**
     * Native ext-snmp session whose info['timeout'] stays in microseconds,
     * unlike the bundled TimedOutSession above. Mirrors the public
     * bulk_walk_size and value_output_format properties phpsnmp\SNMP's
     * extension.php wrapper declares on top of the native class.
     */
    final class NativeTimedOutSession extends \SNMP
    {
        public $bulk_walk_size = 10;
        public $value_output_format;

        public function walk($oid, $suffix_as_key = false, $max_repetitions = -1, $non_repeaters = 0): array|false
        {
            return false;
        }

        public function get($oid, $preserve_keys = false): mixed
        {
            return false;
        }

        public function getnext($oid): mixed
        {
            return false;
        }

        public function getErrno(): int
        {
            return SNMP::ERRNO_TIMEOUT;
        }
    }
}

test('walk logs the native SNMP extension timeout in milliseconds, not microseconds', function () {
    $session = new NativeTimedOutSession(\SNMP::VERSION_2c, '127.0.0.1', 'public', 500000, 0);

    expect(cacti_snmp_session_walk($session, '.1.3.6.1.2.1.1.1'))->toBe([]);

    expect($GLOBALS['snmp_timeout_warning_logs'])->toBe([
        ["WARNING: SNMP Error:'Timeout (500 ms)', Device:'127.0.0.1', OID:'.1.3.6.1.2.1.1.1'", false, 'SNMP', POLLER_VERBOSITY_HIGH],
    ]);
})->skip(!class_exists('\SNMP'), 'ext-snmp is not loaded');

test('get logs the native SNMP extension timeout in milliseconds, not microseconds', function () {
    $session = new NativeTimedOutSession(\SNMP::VERSION_2c, '127.0.0.1', 'public', 500000, 0);

    expect(cacti_snmp_session_get($session, '.1.3.6.1.2.1.1.3.0'))->toBeFalse();

    expect($GLOBALS['snmp_timeout_warning_logs'])->toBe([
        ["WARNING: SNMP Error:'Timeout (500 ms)', Device:'127.0.0.1', OID:'.1.3.6.1.2.1.1.3.0'", false, 'SNMP', POLLER_VERBOSITY_HIGH],
    ]);
})->skip(!class_exists('\SNMP'), 'ext-snmp is not loaded');

test('getnext logs the native SNMP extension timeout in milliseconds, not microseconds', function () {
    $session = new NativeTimedOutSession(\SNMP::VERSION_2c, '127.0.0.1', 'public', 500000, 0);

    expect(cacti_snmp_session_getnext($session, '.1.3.6.1.2.1.1.5'))->toBeFalse();

    expect($GLOBALS['snmp_timeout_warning_logs'])->toBe([
        ["WARNING: SNMP Error:'Timeout (500 ms)', Device:'127.0.0.1', OID:'.1.3.6.1.2.1.1.5'", false, 'SNMP', POLLER_VERBOSITY_HIGH],
    ]);
})->skip(!class_exists('\SNMP'), 'ext-snmp is not loaded');

final class FailedReadSession
{
    public array $info = ['hostname' => 'router-2', 'timeout' => 500];
    public int $bulk_walk_size = 10;
    public $value_output_format;

    public function getErrno(): int
    {
        return 9;
    }

    public function getError(): string
    {
        return $this->error;
    }

    public function __construct(private string $error = '') {}

    public function walk($oid, $suffix_as_key = false, $max_repetitions = -1, $non_repeaters = 0)
    {
        return false;
    }

    public function get($oid)
    {
        trigger_error('Transport unavailable', E_USER_WARNING);
        throw new \RuntimeException('Read failed');
    }

    public function getnext($oid)
    {
        return false;
    }
}

test('non-timeout reads report a single native diagnostic at debug level', function () {
    $session = new FailedReadSession("Invalid address\r\nPermission denied");
    expect(cacti_snmp_session_get($session, ['.1', '.2']))->toBeFalse()
        ->and($GLOBALS['snmp_timeout_warning_logs'])->toBe([
            ["WARNING: SNMP Error:'Invalid address  Permission denied', Device:'router-2', OID:'.1,.2'", false, 'SNMP', POLLER_VERBOSITY_DEBUG],
        ]);
});

test('a warning before an exception is retained and the previous handler is restored', function () {
    $seen = [];
    set_error_handler(static function ($level, $message) use (&$seen) {
        $seen[] = $message;
        return true;
    });
    try {
        $value = cacti_snmp_session_get(new FailedReadSession(), '.3');
        trigger_error('after read', E_USER_WARNING);
    } finally {
        restore_error_handler();
    }

    expect($value)->toBeFalse()
        ->and($seen)->toBe(['after read'])
        ->and($GLOBALS['snmp_timeout_warning_logs'][0][0])->toContain('Transport unavailable');
});

test('walk and multi-OID getnext report the error number when the agent gives no reason', function () {
    $session = new FailedReadSession();
    expect(cacti_snmp_session_walk($session, '.4'))->toBe([])
        ->and(cacti_snmp_session_getnext($session, ['.5', '.6']))->toBeFalse()
        ->and($GLOBALS['snmp_timeout_warning_logs'])->toHaveCount(2)
        ->and($GLOBALS['snmp_timeout_warning_logs'][0][0])->toContain('Error Number 9')
        ->and($GLOBALS['snmp_timeout_warning_logs'][1][0])->toContain("OID:'.5,.6'");
});

test('known optional walk failures stay quiet', function () {
    expect(cacti_snmp_session_walk(new FailedReadSession(), '.1.3.6.1.2.1.47.1.1.1.1.2'))->toBe([])
        ->and($GLOBALS['snmp_timeout_warning_logs'])->toBe([]);
});
