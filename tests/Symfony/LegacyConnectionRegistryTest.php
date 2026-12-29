<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyConnectionRegistry;

use Kadupul\Platform\Infrastructure\Legacy\LegacyConnectionRegistry;
use Kadupul\Tests\FailureTrace;

require_once __DIR__ . '/FailureTrace.php';

// lib/database.php takes its connection state from LegacyConnectionRegistry
// instead of declaring it global, and the registry reads the globals when it
// is called, so code that assigns them keeps working. DatabaseConnectionStateTest
// and tests/integration/DatabaseConnectionStateDatabaseTest hold the helpers'
// behaviour to what it was before.

const STATE = ['database_sessions', 'database_details', 'database_hostname', 'database_port', 'database_default', 'database_username', 'database_password', 'database_persist', 'local_db_cnn_id', 'remote_db_cnn_id'];

beforeEach(function (): void {
    $this->saved = [];
    foreach (STATE as $name) {
        if (\array_key_exists($name, $GLOBALS)) {
            $this->saved[$name] = $GLOBALS[$name];
        }
        unset($GLOBALS[$name]);
    }
});

afterEach(function (): void {
    foreach (STATE as $name) {
        unset($GLOBALS[$name]);
    }
    foreach ($this->saved as $name => $value) {
        $GLOBALS[$name] = $value;
    }
});

test('lib database no longer declares the connection state', function (): void {
    $declared = [];
    $named = [];
    $tokens = token_get_all((string) file_get_contents(\dirname(__DIR__, 2) . '/lib/database.php'), TOKEN_PARSE);
    $function = '';
    foreach ($tokens as $index => $token) {
        if (!\is_array($token)) {
            continue;
        }
        if ($token[0] === T_FUNCTION) {
            $next = $tokens[$index + 2] ?? null;
            $function = \is_array($next) ? $next[1] : $function;
        } elseif ($token[0] === T_GLOBAL) {
            for ($i = $index + 1; ($tokens[$i] ?? ';') !== ';'; $i++) {
                if (\is_array($tokens[$i]) && $tokens[$i][0] === T_VARIABLE && \in_array(substr($tokens[$i][1], 1), STATE, true)) {
                    $declared[$function][] = substr($tokens[$i][1], 1);
                }
            }
        } elseif ($token[0] === T_VARIABLE) {
            $named[$token[1]] = true;
        }
    }

    // db_check_reconnect_handle() still writes these globals when config.php is
    // missing, so that fallback keeps its declarations, and db_dump_data()
    // keeps reading the account it hands to the client unchanged.
    expect($declared)->toBe([
        'db_check_reconnect_handle' => ['database_hostname', 'database_username', 'database_password', 'database_default', 'database_port'],
        'db_dump_data' => ['database_default', 'database_username', 'database_password'],
    ]);
    foreach (['$database_sessions', '$database_details', '$local_db_cnn_id', '$remote_db_cnn_id'] as $variable) {
        \PHPUnit\Framework\Assert::assertArrayNotHasKey($variable, $named, $variable . ' is reached only through LegacyConnectionRegistry');
    }
});

test('the default session is read when the registry is called', function (): void {
    $first = new \PDO('sqlite::memory:');
    $second = new \PDO('sqlite::memory:');
    $GLOBALS['database_hostname'] = 'probe';
    $GLOBALS['database_port'] = 0;
    $GLOBALS['database_default'] = 'state';
    $GLOBALS['database_sessions'] = ['probe:0:state' => $first];
    expect(LegacyConnectionRegistry::defaultKey())->toBe('probe:0:state')
        ->and(LegacyConnectionRegistry::defaultTarget())->toBe(['probe', 0, 'state'])
        ->and(LegacyConnectionRegistry::select(false))->toBe($first)
        ->and(LegacyConnectionRegistry::select($second))->toBe($second);

    // A plain assignment after the first read is seen by the next one.
    $GLOBALS['database_sessions']['probe:0:state'] = $second;
    expect(LegacyConnectionRegistry::select(null))->toBe($second);
    $GLOBALS['database_default'] = 'moved';
    $GLOBALS['database_sessions']['probe:0:moved'] = $first;
    expect(LegacyConnectionRegistry::select(false))->toBe($first);

    LegacyConnectionRegistry::setDefaultSession(null);
    expect(\array_key_exists('probe:0:moved', $GLOBALS['database_sessions']))->toBeTrue()
        ->and(LegacyConnectionRegistry::hasSession('probe:0:moved'))->toBeFalse();
});

test('registering a session writes the legacy tables', function (): void {
    $pdo = new \PDO('sqlite::memory:');
    LegacyConnectionRegistry::remember('h:1:d', $pdo, ['database_conn' => $pdo, 'database_password' => 'kept-for-reconnect']);
    expect($GLOBALS['database_sessions'])->toBe(['h:1:d' => $pdo])
        ->and($GLOBALS['database_details'])->toBe([spl_object_id($pdo) => ['database_conn' => $pdo, 'database_password' => 'kept-for-reconnect']])
        ->and(LegacyConnectionRegistry::settings())->toBe($GLOBALS['database_details']);
});

test('reading a missing global creates it as null as global did', function (): void {
    expect(LegacyConnectionRegistry::persist())->toBeNull()
        ->and(LegacyConnectionRegistry::handles())->toBe(['local' => null, 'remote' => null])
        ->and(LegacyConnectionRegistry::hasSession('none'))->toBeFalse();
    foreach (['database_persist', 'local_db_cnn_id', 'remote_db_cnn_id', 'database_sessions', 'database_details'] as $name) {
        expect(\array_key_exists($name, $GLOBALS))->toBeTrue($name)
            ->and($GLOBALS[$name])->toBeNull($name);
    }

    $warnings = [];
    set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
        $warnings[] = [$errno, $errstr];

        return true;
    });
    try {
        expect(LegacyConnectionRegistry::select(false))->toBeNull();
        $GLOBALS['database_sessions'] = [];
        expect(LegacyConnectionRegistry::select(false))->toBeNull();
    } finally {
        restore_error_handler();
    }
    expect($warnings)->toBe([[E_WARNING, 'Trying to access array offset on null'], [E_WARNING, 'Undefined array key "::"']]);
});

test('the registry holds nothing that can leak credentials', function (): void {
    $class = new \ReflectionClass(LegacyConnectionRegistry::class);
    expect($class->getProperties())->toBe([])
        ->and($class->isInstantiable())->toBeFalse()
        ->and($class->getConstants())->toBe([]);
    $details = (new \ReflectionMethod(LegacyConnectionRegistry::class, 'remember'))->getParameters()[2];
    expect($details->getAttributes(\SensitiveParameter::class))->not->toBe([]);

    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        [$secret, $error] = rememberThroughAFailingCall();
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previous);
    }
    $trace = $error->getTraceAsString() . FailureTrace::printed($error) . $error;
    expect($trace)->not->toContain($secret)
        ->toContain('SensitiveParameterValue');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('database_details', array_filter($GLOBALS, static fn(mixed $value): bool => $value !== null));
});

/**
 * The secret is made here and travels only as remember()'s argument, so
 * no other frame, and no property of the test, can show it.
 *
 * @return array{string, \TypeError}
 */
function rememberThroughAFailingCall(): array
{
    $secret = 'registry-' . bin2hex(random_bytes(8));
    $remember = [LegacyConnectionRegistry::class, 'remember'];
    try {
        $remember('h:1:d', 'not a connection', ['database_password' => $secret]);
    } catch (\TypeError $error) {
        return [$secret, $error];
    }
    test()->fail('remember() accepts only a PDO');
}
