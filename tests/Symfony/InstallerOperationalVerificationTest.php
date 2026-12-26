<?php

declare(strict_types=1);

/* SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallerOperationalVerification;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\Platform\Application\Installer\OperationalEvidence;
use Kadupul\Platform\Application\Installer\VerifyInstallationOperation;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Kadupul\Platform\Domain\Installer\OperationalVerificationRequest;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperationalVerificationClient;
use Kadupul\Platform\Infrastructure\Legacy\OperationalVerificationProcess;
use Kadupul\Platform\Infrastructure\Symfony\Console\InstallerVerifyCommand;
use Symfony\Component\Console\Tester\CommandTester;

dataset('invalid ids', function (): iterable {
    foreach ([['0'], ['-1'], ['1.0'], ['1e2'], [' 1'], ['4294967296'], [[1]], array_fill(0, 21, '1')] as $ids) {
        yield [$ids];
    }
});

test('invalid ids are rejected before any worker', function (array $ids): void {
    $this->expectException(\InvalidArgumentException::class);
    OperationalVerificationRequest::fromGraphIds($ids);
})->with('invalid ids');

test('explicit consent and both operator gates precede evidence reads', function (): void {
    foreach (['consent', 'identity', 'upgrade', 'graph'] as $gate) {
        $operator = $this->createMock(ConsoleOperator::class);
        $actor = new Actor(7, 'fixture-operator');
        $operator->method('actor')->willReturn($gate === 'identity' ? null : $actor);
        $operator->method('canUpgradeInstallation')->willReturn($gate !== 'upgrade');
        $operator->method('canManageGraphs')->willReturn($gate !== 'graph');
        $evidence = $this->createMock(OperationalEvidence::class);
        $evidence->expects($this->never())->method('inspect');
        try {
            (new VerifyInstallationOperation($operator, $evidence))->run(null, [1], $gate !== 'consent');
            $this->fail('Denied operational assessment was admitted.');
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            expect($error->getMessage())->not->toBe('');
        }
    }
});

test('admitted use case deduplicates requested graphs', function (): void {
    $operator = $this->createMock(ConsoleOperator::class);
    $operator->method('actor')->willReturn(new Actor(7, 'fixture-operator'));
    $operator->method('canUpgradeInstallation')->willReturn(true);
    $operator->method('canManageGraphs')->willReturn(true);
    $evidence = $this->createMock(OperationalEvidence::class);
    $evidence->expects($this->once())->method('inspect')->with(7, [1, 2])->willReturn(['read_only' => true]);
    expect((new VerifyInstallationOperation($operator, $evidence))->run(null, ['1', 1, 2], true))->toBe(['read_only' => true]);
});

test('command does not start a worker without consent and returns attention as failure', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->once())->method('run')->willReturn(receipt('action_required'));
    $tester = new CommandTester(new InstallerVerifyCommand(new LegacyOperationalVerificationClient($worker)));
    expect($tester->execute(['--output' => 'json']))->toBe(2)
        ->and($tester->execute(['--acknowledge-read-only' => true, '--output' => 'json']))->toBe(1);
    $report = json_decode($tester->getDisplay(), true, 32, JSON_THROW_ON_ERROR);
    expect($report['operational_health_confirmed'])->toBeFalse()
        ->and($report['scheduler']['status'])->toBe('action_required')
        ->and($tester->getDisplay())->not->toContain('private-worker-value');
});

test('client rejects an unrecognized status without printing private worker fields', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturn(receipt('healthy'));
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('malformed or unconfirmed');
    (new LegacyOperationalVerificationClient($worker))->request(null, []);
});

function receipt(string $scheduler): array
{
    return ['output' => '', 'errors' => '', 'ok' => true, 'result' => ['status' => 'ok', 'data' => [
        'version' => 1, 'read_only' => true, 'operational_health_confirmed' => false, 'sampled_at' => 1000, 'poller_id' => 1,
        'scheduler' => ['status' => $scheduler, 'reason' => $scheduler === 'verified' ? 'persisted_start_within_native_tolerance' : 'persisted_start_stale_future_or_invalid'],
        'collection' => ['status' => 'absent', 'reason' => 'no_persisted_completed_cycle'], 'graphs' => [], 'private' => 'private-worker-value',
    ]]];
}

test('unassessed collection can complete without claiming overall health', function (): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturn(receipt('verified'));
    $tester = new CommandTester(new InstallerVerifyCommand(new LegacyOperationalVerificationClient($worker)));
    expect($tester->execute(['--acknowledge-read-only' => true, '--output' => 'json']))->toBe(0)
        ->and(json_decode($tester->getDisplay(), true, 32, JSON_THROW_ON_ERROR)['operational_health_confirmed'])->toBeFalse();
});

dataset('malformed graphs', function (): iterable {
    yield 'rendering claim' => [['id' => 1, 'metadata' => 'observed', 'rendering' => 'verified', 'sources' => []]];
    yield 'empty metadata success' => [['id' => 1, 'metadata' => 'observed', 'rendering' => 'not_assessed', 'sources' => []]];
    foreach ([['status' => 'observed', 'reason' => 'local_rrd_timestamp_read', 'local_data_id' => 1],
        ['status' => 'failed', 'reason' => 'graph_source_reference_missing', 'local_data_id' => 'private-canary'],
        ['status' => 'verified', 'reason' => 'local_rrd_timestamp_read', 'local_data_id' => 1, 'last_update' => 1000]] as $source) {
        yield [['id' => 1, 'metadata' => 'observed', 'rendering' => 'not_assessed', 'sources' => [$source]]];
    }
});

test('client rejects malformed graph evidence', function (array $graph): void {
    $receipt = receipt('verified');
    $receipt['result']['data']['graphs'] = [$graph];
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturn($receipt);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('malformed or unconfirmed');
    (new LegacyOperationalVerificationClient($worker))->request(null, [1]);
})->with('malformed graphs');

dataset('private worker failures', function (): iterable {
    yield 'stdout overflow' => ['echo str_repeat("private-canary", 12000);', 2.0];
    yield 'stderr overflow' => ['fwrite(STDERR, str_repeat("private-canary", 1000));', 2.0];
    yield 'partial protocol' => ['echo "KADUPUL_OPERATIONAL_RESULT={";', 2.0];
    yield 'timeout' => ['usleep(5000000);', 0.1];
    yield 'private exception' => ['throw new RuntimeException("private-canary");', 2.0];
    yield 'nonzero false acknowledgement' => ['echo "KADUPUL_OPERATIONAL_RESULT={\"status\":\"ok\",\"data\":{}}\\n"; exit(1);', 2.0];
});

test('bounded worker admits a complete successful protocol', function (): void {
    $directory = sys_get_temp_dir() . '/operational-transport-' . bin2hex(random_bytes(12));
    mkdir($directory, 0700);
    mkdir($directory . '/bin', 0700);
    $file = $directory . '/bin/legacy-installer-verification.php';
    $frame = "KADUPUL_OPERATIONAL_RESULT={\"status\":\"ok\",\"data\":{\"read_only\":true}}\n";
    file_put_contents($file, '<?php fwrite(STDOUT, ' . var_export($frame, true) . ');');
    try {
        $result = (new OperationalVerificationProcess($directory))->run('legacy-installer-verification.php', 'KADUPUL_OPERATIONAL_RESULT', [], 2.0);
        expect($result['ok'])->toBeTrue()
            ->and($result['result']['data'])->toBe(['read_only' => true]);
    } finally {
        unlink($file);
        rmdir($directory . '/bin');
        rmdir($directory);
    }
});

test('worker output and timeout are bounded and private', function (string $body, float $timeout): void {
    $directory = sys_get_temp_dir() . '/operational-transport-' . bin2hex(random_bytes(12));
    mkdir($directory, 0700);
    mkdir($directory . '/bin', 0700);
    $file = $directory . '/bin/legacy-installer-verification.php';
    file_put_contents($file, '<?php ' . $body);
    $started = microtime(true);
    try {
        $result = (new OperationalVerificationProcess($directory))->run('legacy-installer-verification.php', 'KADUPUL_OPERATIONAL_RESULT', [], $timeout);
        expect($result['ok'])->toBeFalse()
            ->and($result['output'])->toBe('')
            ->and($result['errors'])->toBe('')
            ->and($result['result'])->toBe([])
            ->and(microtime(true) - $started)->toBeLessThan(3.0);
    } finally {
        unlink($file);
        rmdir($directory . '/bin');
        rmdir($directory);
    }
})->with('private worker failures');
