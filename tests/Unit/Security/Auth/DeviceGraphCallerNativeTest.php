<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\Security\Auth\DeviceGraphCallerNative;

use DeviceGraphCallerNativeHarness;

require_once dirname(__DIR__, 3) . '/Helpers/DeviceGraphCallerNativeHarness.php';
require_once dirname(__DIR__, 3) . '/Helpers/DeviceGraphCallerCoverageRegistration.php';
require_once dirname(__DIR__, 3) . '/Helpers/NativeChildCoverageEvidence.php';
require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';

function runCaller(array $scenario): array
{
    $state = DeviceGraphCallerNativeHarness::run($scenario, test()->getTestResultObject()->getCodeCoverage());
    expect($state['fatal'])->toBeNull()
        ->and($state['stderr'])->not->toMatch('/(?:PHP (?:Warning|Fatal|Notice)|Uncaught)/');
    return $state;
}

test('actual web api guard and writer persist admitted devices and refuse before mutation', function (int|string $id, bool $allowed, bool $failure): void {
    $state = runCaller(['api' => true,'id' => $id,'api_save_failure' => $failure]);
    expect($state['sapi'])->toBe('cli-server')
        ->and($state['api_error'])->toBeNull();
    if (!$allowed) {
        expect($state['api_result'])->toBeFalse()
            ->and($state['logs'][0][1])->toBe('AUTH')
            ->and($state['events'])->toBe([]);
    } elseif ($failure) {
        expect($state['api_result'])->toBeFalse()
            ->and($state['hosts'][1]['description'])->toBe('B allowed disabled device');
    } else {
        expect($state['api_result'])->toBeGreaterThan(0)
            ->and($state['hosts'][$id === 0 ? 3 : 1]['description'])->toBe('API changed');
    }
})->with('api cases');

// GHSA-m3fh-gxqj-76hq (upstream Cacti #8152): SNMP credentials reach net-snmp command lines.
test('actual web api stores snmp credentials without control characters', function (): void {
    $credentials = ['snmp_community' => "pub\nlic", 'snmp_username' => "op\x01erator", 'snmp_password' => "pass\rword1", 'snmp_priv_passphrase' => "priv\x7fphrase", 'snmp_context' => "ctx\t", 'snmp_engine_id' => "800\x1b0"];
    $state = runCaller(['api' => true,'id' => 12,'api_values' => ['snmp_version' => 3,'snmp_auth_protocol' => 'SHA','snmp_priv_protocol' => 'AES'] + $credentials]);
    expect($state['api_error'])->toBeNull()
        ->and($state['api_result'])->toBeGreaterThan(0);
    $host = $state['hosts'][1];
    expect(array_map(static fn(string $field): string => (string) $host[$field], array_keys($credentials)))->toBe(['public', 'operator', 'password1', 'privphrase', 'ctx', '8000']);
});

dataset('api cases', function (): iterable {
    yield 'permitted web save' => [12,true,false];
    yield 'denied web save' => [13,false,false];
    yield 'new device' => [0,true,false];
    yield 'failed persistence' => [12,true,true];
    yield 'invalid SQL-shaped identifier' => ['12 OR 1=1',false,false];
});

test('actual cli api retains trusted foreign device and new device compatibility', function (): void {
    foreach ([13,0] as $id) {
        $state = DeviceGraphCallerNativeHarness::runCliApi(['id' => $id], $this->getTestResultObject()->getCodeCoverage());
        expect($state['sapi'])->toBe('cli')
            ->and($state['fatal'])->toBeNull()
            ->and($state['api_error'])->toBeNull()
            ->and($state['stderr'])->toBe('')
            ->and($state['stdout'])->toBe('')
            ->and($state['logs'])->toBe([])
            ->and($state['api_result'])->toBeGreaterThan(0)
            ->and($state['hosts'][$id === 0 ? 3 : 2]['description'])->toBe('API changed');
    }
});
