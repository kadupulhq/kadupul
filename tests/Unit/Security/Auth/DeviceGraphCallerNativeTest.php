<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 3) . '/Helpers/DeviceGraphCallerNativeHarness.php';
require_once dirname(__DIR__, 3) . '/Helpers/DeviceGraphCallerCoverageRegistration.php';
require_once dirname(__DIR__, 3) . '/Helpers/NativeChildCoverageEvidence.php';

require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';
use PHPUnit\Framework\TestCase;

final class DeviceGraphCallerNativeTest extends TestCase
{
    use \PestCodeCoverageCompatibility;
    private function runCaller(array $scenario): array
    {
        $state = DeviceGraphCallerNativeHarness::run($scenario, $this->getTestResultObject()->getCodeCoverage());
        self::assertNull($state['fatal']);
        self::assertDoesNotMatchRegularExpression('/(?:PHP (?:Warning|Fatal|Notice)|Uncaught)/', $state['stderr']);
        return $state;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('apiCases')]
    public function testActualWebApiGuardAndWriterPersistAdmittedDevicesAndRefuseBeforeMutation(int|string $id, bool $allowed, bool $failure): void
    {
        $state = $this->runCaller(['api' => true,'id' => $id,'api_save_failure' => $failure]);
        self::assertSame('cli-server', $state['sapi']);
        self::assertNull($state['api_error']);
        if (!$allowed) {
            self::assertFalse($state['api_result']);
            self::assertSame('AUTH', $state['logs'][0][1]);
            self::assertSame([], $state['events']);
        } elseif ($failure) {
            self::assertFalse($state['api_result']);
            self::assertSame('B allowed disabled device', $state['hosts'][1]['description']);
        } else {
            self::assertGreaterThan(0, $state['api_result']);
            self::assertSame('API changed', $state['hosts'][$id === 0 ? 3 : 1]['description']);
        }
    }
    // GHSA-m3fh-gxqj-76hq (upstream Cacti #8152): SNMP credentials reach net-snmp command lines.
    public function testActualWebApiStoresSnmpCredentialsWithoutControlCharacters(): void
    {
        $credentials = ['snmp_community' => "pub\nlic", 'snmp_username' => "op\x01erator", 'snmp_password' => "pass\rword1", 'snmp_priv_passphrase' => "priv\x7fphrase", 'snmp_context' => "ctx\t", 'snmp_engine_id' => "800\x1b0"];
        $state = $this->runCaller(['api' => true,'id' => 12,'api_values' => ['snmp_version' => 3,'snmp_auth_protocol' => 'SHA','snmp_priv_protocol' => 'AES'] + $credentials]);
        self::assertNull($state['api_error']);
        self::assertGreaterThan(0, $state['api_result']);
        $host = $state['hosts'][1];
        self::assertSame(['public', 'operator', 'password1', 'privphrase', 'ctx', '8000'], array_map(static fn(string $field): string => (string) $host[$field], array_keys($credentials)));
    }

    public static function apiCases(): iterable
    {
        yield 'permitted web save' => [12,true,false];
        yield 'denied web save' => [13,false,false];
        yield 'new device' => [0,true,false];
        yield 'failed persistence' => [12,true,true];
        yield 'invalid SQL-shaped identifier' => ['12 OR 1=1',false,false];
    }

    public function testActualCliApiRetainsTrustedForeignDeviceAndNewDeviceCompatibility(): void
    {
        foreach ([13,0] as $id) {
            $state = DeviceGraphCallerNativeHarness::runCliApi(['id' => $id], $this->getTestResultObject()->getCodeCoverage());
            self::assertSame('cli', $state['sapi']);
            self::assertNull($state['fatal']);
            self::assertNull($state['api_error']);
            self::assertSame('', $state['stderr']);
            self::assertSame('', $state['stdout']);
            self::assertSame([], $state['logs']);
            self::assertGreaterThan(0, $state['api_result']);
            self::assertSame('API changed', $state['hosts'][$id === 0 ? 3 : 2]['description']);
        }
    }

}
