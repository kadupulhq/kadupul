<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once __DIR__ . '/../Helpers/ProfileDeletionContract.php';

abstract class ProfileDeletionDatabaseFixture extends ProfileDeletionContract
{
    protected function setUp(): void
    {
        if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
        }
    }

    protected function useMysql(): bool
    {
        return true;
    }

    public static function migrationIndexCases(): array
    {
        return ['creates missing index' => ['index-missing', true], 'existing full index' => ['', true], 'equivalent composite' => ['index-equivalent', true], 'wrong column' => ['index-wrong-column', false], 'wrong leading column' => ['index-composite', false], 'prefix' => ['index-prefix', false], 'unique' => ['index-unique', false], 'hidden' => ['index-hidden', false]];
    }

    public static function boundedBatchCases(): array
    {
        return ['2001 rows' => [['batch_rows' => 2001], 2001, true], 'payload limit' => [['batch_rows' => 200, 'name_bytes' => 6000], 200, true], 'parameter limit' => [['batch_rows' => 1000, 'extra_columns' => 64], 1000, true], 'late write' => [['batch_rows' => 2001, 'failure' => 'batch-late'], 1, false], 'late corruption' => [['batch_rows' => 2001, 'failure' => 'batch-corrupt'], 1, false], 'oversized row' => [['batch_rows' => 1, 'name_bytes' => 600000, 'failure' => 'batch-oversized'], 1, false], 'duplicate key' => [['batch_rows' => 1, 'failure' => 'batch-duplicate'], 1, false], 'empty replacement' => [['batch_rows' => 0], 0, true], 'excluded update field' => [['collector' => 'device', 'batch_rows' => 1, 'failure' => 'batch-excluded', 'exclude' => ['name']], 1, true]];
    }

    public static function equivalentIndexClasses(): array
    {
        return array('all' => array('all'), 'settings' => array('settings'), 'data' => array('data'));
    }

    public static function remoteGuardPreflightScenarios(): array
    {
        $cases = array();
        foreach (array('all', 'settings', 'data') as $class) {
            foreach (array('guard-missing', 'guard-modified', 'index-missing', 'index-wrong-column', 'index-composite', 'index-hidden') as $failure) {
                $cases[$class . ' ' . $failure] = array($class, $failure);
            }
        }
        return $cases;
    }

    public static function sourceDefinitionInserts(): array
    {
        return array('RRA insertion' => array('rra'), 'CF insertion' => array('cf'));
    }

    public static function collectorScenarios(): array
    {
        $cases = array();
        foreach (array('bulk', 'device') as $mode) {
            foreach (array('', 'copy', 'missing', 'rra', 'cf', 'corrupt', 'missing-rra', 'missing-cf', 'collision', 'engine', 'child-write', 'child-late', 'child-schema', 'child-engine', 'child-corrupt', 'guard-missing', 'guard-modified', 'source-engine', 'source-guard-missing', 'source-guard-modified') as $failure) {
                $cases[$mode . ' ' . ($failure ?: 'custom profile')] = array($mode, $failure);
            }
        }
        $cases['bulk child-delete'] = array('bulk', 'child-delete');
        return $cases;
    }

    public static function collectorEntryPointScenarios(): array
    {
        return array_merge(self::collectorScenarios(), array('bulk retry-state' => array('bulk', 'retry-state'), 'device retry-state' => array('device', 'retry-state'), 'bulk-data retry-state' => array('bulk', 'retry-state', 'data'), 'bulk-data success' => array('bulk', '', 'data'), 'bulk connection failure' => array('bulk', 'connect'), 'bulk-data connection failure' => array('bulk', 'connect', 'data'), 'device connection failure' => array('device', 'connect'), 'device unavailable' => array('device', 'unavailable')));
    }

    public static function deletionOutcomes(): array
    {
        $cases = array();
        foreach (array('commit', 'rollback') as $outcome) {
            foreach (array('insert', 'update', 'upsert', 'rra-insert', 'rra-update', 'rra-upsert', 'cf-insert', 'cf-update', 'cf-upsert') as $writer) {
                $cases[$outcome . ' ' . $writer] = array($outcome, $writer);
            }
        }
        return $cases;
    }
}

pest()->extend(ProfileDeletionDatabaseFixture::class);

registerProfileDeletionContract();

dataset('migration index cases', ProfileDeletionDatabaseFixture::migrationIndexCases(...));

dataset('bounded batch cases', ProfileDeletionDatabaseFixture::boundedBatchCases(...));

dataset('remote guard preflight scenarios', ProfileDeletionDatabaseFixture::remoteGuardPreflightScenarios(...));

dataset('equivalent index classes', ProfileDeletionDatabaseFixture::equivalentIndexClasses(...));

dataset('source definition inserts', ProfileDeletionDatabaseFixture::sourceDefinitionInserts(...));

dataset('collector scenarios', ProfileDeletionDatabaseFixture::collectorScenarios(...));

dataset('collector entry point scenarios', ProfileDeletionDatabaseFixture::collectorEntryPointScenarios(...));

dataset('deletion outcomes', ProfileDeletionDatabaseFixture::deletionOutcomes(...));

test('historical profile installer records version only for a usable reference index', function (string $failure, bool $ready): void {
    $state = $this->runNative(['collector' => 'bulk', 'upgrade_entry' => true, 'failure' => $failure]);
    expect($state['upgrade_target'])->toBe('1.2.34', 'This profile-only schema tests the historical profile migration, not current forward repairs');
    expect($state['migration_version'])->toBe('1.2.33', 'Migration alone must not publish the final release');
    expect($state['remote_version'])->toBe($ready ? '1.2.34' : '1.2.33');
    if ($ready) {
        expect($state['upgrade_error'])->toBeNull();
        expect($state['version_confirmation'])->toBeTrue('The actual public writer confirms the persistent final marker');
        expect($state['result'])->toBeFalse('The actual migration returned no upgrade error');
    } else {
        expect($state['version_confirmation'])->toBeNull('Refused migration cannot invoke final confirmation');
        expect($state['upgrade_error'])->toContain('reference index is missing or incompatible');
        expect(array_filter($state['calls'], static fn($call) => str_starts_with($call[1], 'UPDATE version')))->toBe([]);
    }
})->with('migration index cases');

test('historical profile installer retries after an incompatible index is corrected', function (): void {
    $state = $this->runNative(['collector' => 'bulk', 'upgrade_entry' => true, 'upgrade_retry' => true, 'failure' => 'index-wrong-column']);
    expect($state['upgrade_target'])->toBe('1.2.34');
    expect($state['retry_initial']['version'])->toBe('1.2.33');
    expect($state['retry_initial']['result'])->toBeFalse();
    expect($state['retry_initial']['error'])->toContain('reference index is missing or incompatible');
    expect($state['upgrade_error'])->toBeNull();
    expect($state['result'])->toBeFalse();
    expect($state['migration_version'])->toBe('1.2.33', 'The successful migration still defers the final release marker');
    expect($state['version_confirmation'])->toBeTrue();
    expect($state['remote_version'])->toBe('1.2.34');
    expect(array_filter($state['calls'], static fn($call) => str_starts_with($call[1], 'ALTER TABLE data_template_data ADD INDEX data_source_profile_id')))->toHaveCount(1);
});

test('reference delivery uses bounded batches and retains old rows on refusal', function (array $scenario, int $expectedRows, bool $success): void {
    $state = $this->runNative($scenario + ['collector' => 'bulk']);
    expect($state['result'])->toBe($success);
    expect($state['rows'])->toHaveCount($expectedRows);
    $writes = array_values(array_filter($state['calls'], static fn($call) => $call[0] === 'remote' && str_starts_with($call[1], 'INSERT INTO data_template_data')));
    $reads = array_values(array_filter($state['calls'], static fn($call) => $call[0] === 'remote' && str_starts_with($call[1], 'SELECT * FROM data_template_data WHERE id')));
    if (!$success) {
        expect($state['rows'])->toBe([['id' => 1, 'data_source_profile_id' => 1, 'name' => 'existing']]);
        if (in_array($scenario['failure'], ['batch-late', 'batch-corrupt'], true)) {
            expect($writes)->toHaveCount(2, 'The refusal occurs after an earlier batch was delivered');
        }
    } elseif (($scenario['failure'] ?? '') === 'batch-excluded') {
        expect($state['rows'][0]['name'])->toBe('existing');
        expect($state['rows'][0]['data_source_profile_id'])->toBe(77);
    } elseif ($expectedRows > 0) {
        expect(array_column($state['rows'], 'id'))->toBe(range(2, $expectedRows + 1));
        expect(array_values(array_unique(array_column($state['rows'], 'data_source_profile_id'))))->toBe([77]);
    }
    if ($success && $scenario['batch_rows'] === 2001) {
        expect($writes)->toHaveCount(3);
        expect($reads)->toHaveCount(3);
    }
    foreach ($writes as $write) {
        self::assertLessThanOrEqual(60000, $write[2]);
        self::assertLessThanOrEqual(1048576, $write[3] + strlen($write[1]));
    }
    foreach ($reads as $read) {
        self::assertLessThanOrEqual(1000, $read[2]);
    }
    if (!empty($scenario['name_bytes']) && $success) {
        expect(count($writes))->toBeGreaterThan(1, 'Payload size splits batches before the row limit');
    }
})->with('bounded batch cases');

test('guard preflight preserves collector version before every mutation', function (string $class, string $failure): void {
    $state = $this->runNative(array('collector' => 'bulk', 'failure' => $failure, 'entrypoint' => true, 'class' => $class));
    expect($state['remote_version'])->toBe('1.2.33');
    expect($state['result'])->toBeFalse();
    expect($state['sync'])->toBe(array($class === 'settings' ? '' : 'on', 'on'));
    expect(array_filter($state['calls'], static fn($call) => $call[0] === 'remote' && preg_match('/^\s*(INSERT|REPLACE|UPDATE|DELETE|CREATE|DROP|ALTER|TRUNCATE)\b/i', $call[1])))->toBe(array());
    expect(implode('\n', $state['log']))->toContain('schema version was retained');
})->with('remote guard preflight scenarios');

test('collector accepts an equivalent full leading column index', function (string $class): void {
    $state = $this->runNative(array('collector' => 'bulk', 'failure' => 'index-equivalent', 'entrypoint' => true, 'class' => $class));
    expect($state['result'])->toBeTrue();
    expect($state['remote_version'])->toBe('1.2.33');
    expect(array_filter($state['calls'], static fn($call) => preg_match('/\bversion\b/', $call[1])))->toBe(array());
    expect($state['sync'])->toBe(array('', 'on'));
})->with('equivalent index classes');

test('collector captures one locked source definition snapshot', function (): void {
    $state = $this->runNative(array('collector' => 'bulk', 'failure' => '', 'snapshot_edit' => true));
    expect($state['snapshot_blocked'])->toBeTrue();
    expect($state['source_active'])->toBeFalse();
    expect((int) $state['remote_step'])->toBe(60);
    expect($state['rras'])->toHaveCount(4);
});

test('collector preserves caller owned source transaction', function (): void {
    $state = $this->runNative(array('collector' => 'device', 'failure' => '', 'snapshot_edit' => true, 'source_active' => true));
    expect($state['snapshot_blocked'])->toBeTrue();
    expect($state['source_active'])->toBeTrue();
    expect((int) $state['caller_before'])->toBe(301);
    expect((int) $state['caller_after'])->toBe(300);
    expect((int) $state['remote_step'])->toBe(60);
    expect(array_map('intval', array_column($state['rows'], 'id')))->toBe(array(1, 2));
});

test('read committed source snapshot blocks definition insert', function (string $kind): void {
    $state = $this->runNative(array('collector' => 'device', 'failure' => '', 'snapshot_edit' => true, 'source_active' => true, 'source_insert' => $kind));
    expect($state['snapshot_blocked'])->toBeTrue();
    expect($state['source_active'])->toBeTrue();
    expect((int) $state['caller_before'])->toBe(301);
    expect((int) $state['caller_after'])->toBe(300);
    expect($state['rras'])->toHaveCount(4);
    expect(array_values(array_unique(array_map('intval', array_column($state['rras'], 'consolidation_function_id')))))->toBe(array(1,3));
})->with('source definition inserts');

test('read committed caller refuses missing source guard without changing its transaction', function (): void {
    $state = $this->runNative(array('collector' => 'device', 'failure' => 'source-guard-missing', 'source_active' => true, 'entrypoint' => true));
    expect($state['result'])->toBeFalse();
    expect($state['source_active'])->toBeTrue();
    expect((int) $state['caller_before'])->toBe(301);
    expect((int) $state['caller_after'])->toBe(300);
    expect($state['parent'])->toBeFalse();
    expect(implode('\n', $state['log']))->toContain('Source profile catalogs require InnoDB and intact definition guards');
});

test('unupgraded collector version is preserved before any bulk replication', function (): void {
    foreach (array('engine', 'guard-missing', 'guard-modified') as $failure) {
        $state = $this->runNative(array('collector' => 'bulk', 'failure' => $failure, 'entrypoint' => true, 'class' => 'all'));
        expect($state['result'])->toBeFalse();
        expect($state['remote_version'])->toBe('1.2.33');
        expect($state['sync'])->toBe(array('on', 'on'));
        self::assertNotContains('poller_sync', $state['messages']);
        self::assertContains('poller_sync_failed', $state['messages']);
        expect(implode('\n', $state['log']))->toContain('schema version was retained');
        expect(array_filter($state['calls'], static fn($call) => str_contains($call[1], 'FROM version')
            || ($call[0] === 'remote' && preg_match('/^(?:INSERT|REPLACE|TRUNCATE|UPDATE|DELETE|DROP|CREATE|ALTER)\b/i', trim($call[1])))))->toBe(array());
    }
});

test('collector completion refusal retains retry ownership', function (): void {
    foreach (array('all', 'data') as $class) {
        $state = $this->runNative(array('collector' => 'bulk', 'failure' => 'completion-state', 'entrypoint' => true, 'class' => $class));
        expect($state['result'])->toBeFalse();
        expect($state['sync'])->toBe(array('on', 'on'));
        expect($state['source_active'])->toBeFalse();
        expect((int) $state['parent'])->toBe(77);
        self::assertNotContains('poller_sync', $state['messages']);
        expect(implode('\n', $state['log']))->toContain('completion-state write failed');
    }
});

test('collector copies parents before data definitions', function (string $mode, string $failure): void {
    $state = $this->runNative(array('collector' => $mode, 'failure' => $failure));
    if ($failure !== '') {
        expect(array_map('intval', array_column($state['rows'], 'id')))->toBe(array(1));
        if (str_starts_with($failure, 'child-') && $failure !== 'child-engine') {
            expect((int) $state['parent'])->toBe(77);
        } else {
            expect($state['parent'])->toBeFalse();
        }
        if (!str_starts_with($failure, 'child-')) {
            expect(implode('\n', $state['log']))->toContain('existing collector data-source definitions were retained');
        }
        expect(array_filter($state['calls'], static fn($call) => $call[0] === 'remote' && str_starts_with($call[1], 'TRUNCATE')))->toBe(array());
    } else {
        expect($state['rras'])->toHaveCount(4);
        expect(array_values(array_unique(array_map('intval', array_column($state['rras'], 'consolidation_function_id')))))->toBe(array(1,3));
        expect((int) $state['parent'])->toBe(77);
        expect(array_map('intval', array_column($state['rows'], 'id')))->toBe($mode === 'bulk' ? array(2) : array(1,2));
        expect((int) end($state['rows'])['data_source_profile_id'])->toBe(77);
    }
})->with('collector scenarios');

test('collector entry points report replication outcome', function (string $mode, string $failure, string $class = 'all'): void {
    $state = $this->runNative(array('collector' => $mode, 'failure' => $failure, 'entrypoint' => true, 'class' => $class));
    expect($state['result'])->toBe($failure === '');
    if ($mode === 'bulk' && $failure === '' && $class === 'all') {
        expect($state['remote_version'])->toBe('1.2.33');
        expect(array_filter($state['calls'], static fn($call) => preg_match('/\bversion\b/', $call[1])))->toBe(array());
    }
    if ($failure !== 'retry-state') {
        expect($state['sync'])->toBe(array($mode === 'bulk' && $failure === '' ? '' : 'on', 'on'));
    }
    if ($failure === 'retry-state') {
        expect($state['sync'])->toBe(array('', 'on'));
        expect($state['hooks'])->toBe(array());
        expect(array_map('intval', array_column($state['rows'], 'id')))->toBe(array(1));
        expect(implode('\n', $state['log']))->toContain('Unable to mark Poller');
        expect(array_filter($state['calls'], static fn($call) => $call[0] === 'remote' || $call[0] === 'availability' || $call[0] === 'connect'))->toBe(array());
        return;
    }
    if (in_array($failure, array('connect', 'unavailable'), true)) {
        expect($state['hooks'])->toBe(array());
        expect(array_filter($state['calls'], static fn($call) => $call[0] === 'remote'))->toBe(array());
        expect(array_map('intval', array_column($state['rows'], 'id')))->toBe(array(1));
        return;
    }
    if ($failure !== '') {
        expect($state['hooks'])->toBe(array());
        self::assertNotContains('poller_sync', $state['messages']);
        expect(implode('\n', $state['log']))->toContain('failed while replicating data-source definitions');
        expect(array_map('intval', array_column($state['rows'], 'id')))->toBe(array(1));
        expect(array_filter($state['calls'], static fn($call) => str_contains($call[1], 'FROM data_template_rrd') || str_contains($call[1], 'SUM(CASE')))->toBe(array());
        if ($mode === 'bulk') {
            self::assertContains('poller_sync_failed', $state['messages']);
        }
    } else {
        if ($class === 'all') {
            self::assertNotEmpty($state['hooks']);
        }
        if ($mode === 'bulk') {
            self::assertContains('poller_sync', $state['messages']);
        }
    }
})->with('collector entry point scenarios');

test('collector cli retains failed synchronization and exits with failure', function (): void {
    foreach (array(false, true) as $failure) {
        $state = $this->runNative(array('collector' => 'bulk', 'cli' => true, 'failure' => $failure));
        expect($state['status'])->toBe($failure ? 1 : 0);
        expect($state['stdout'])->toBe('');
        expect($state['stderr'])->toBe('');
        expect($state['unregistered'])->toBeTrue();
        expect(array_column(array_column($state['calls'], 1), 0))->toBe($failure ? array(3) : array(2, 3));
        expect(str_contains(implode('\n', $state['log']), 'replication failed'))->toBe($failure);
        expect(str_contains(implode('\n', $state['log']), 'Poller ID 2 fully Replicated'))->toBe(!$failure);
    }
});

test('concurrent writer checks parent after deletion finishes', function (string $outcome, string $writer): void {
    $state = $this->runNative(array('reference_guard' => $outcome, 'writer' => $writer));
    expect($state['available'])->toBeTrue();
    expect($state['waiting'])->toBeTrue();
    expect($state['orphans'])->toBe(0);
    expect($state['legacyName'])->toBe('upserted');
    expect($state['zero'])->toBe(0);
    expect($state['rejected'])->toBe(array(true, true, true));
    expect($state['missingRejected'])->toBeTrue();
    expect($state['modifiedRejected'])->toBeTrue();
    if ($outcome === 'commit') {
        expect($state['writer'])->toBe(array('inserted' => false, 'sqlstate' => '45000'));
    } else {
        expect($state['writer'])->toBe(array('inserted' => true));
    }
})->with('deletion outcomes');
