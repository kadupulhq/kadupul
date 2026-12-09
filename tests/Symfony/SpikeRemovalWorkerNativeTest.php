<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs bin/legacy-spike-removal.php unmodified through the real legacy
 * bootstrap, against a disposable schema and a temporary RRA directory.
 */
final class SpikeRemovalWorkerNativeTest extends TestCase
{
    use NativeLegacyInstallation;

    private string $outside = '';

    protected function setUp(): void
    {
        $rrdtool = getenv('RRDTOOL_TEST_BINARY') ?: trim((string) shell_exec('command -v rrdtool'));
        if ($rrdtool === '' || !is_executable($rrdtool)) {
            $this->markTestSkipped('rrdtool is required for the native spike removal worker.');
        }
        $this->installLegacy('spike-worker', ['legacy-spike-removal.php']);
        $this->outside = $this->directory . '-outside';
        self::assertTrue(mkdir($this->outside, 0700));
        self::assertTrue(mkdir($this->directory . '/backup', 0700));
        $settings = $this->database->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
        foreach (['path_rrdtool' => $rrdtool, 'graph_auth_method' => '1',
            'spikekill_method' => '2', 'spikekill_avgnan' => 'avg', 'spikekill_deviations' => '10', 'spikekill_backupdir' => $this->directory . '/backup'] as $name => $value) {
            self::assertTrue($settings->execute([$name, $value]));
        }
        // 42 may remove spikes; 43 lacks the realm; 44 has it but no graph.
        $this->database->exec("INSERT INTO user_auth (id, username, password, enabled, realm, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES
            (42, 'operator', 'x', 'on', 0, 1, 1, 1, 1), (43, 'viewer', 'x', 'on', 0, 1, 1, 1, 1), (44, 'restricted', 'x', 'on', 0, 2, 2, 2, 2)");
        $this->database->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (42, 1043), (44, 1043)');
        $this->database->exec("INSERT INTO settings_user (user_id, name, value) VALUES (42, 'spikekill_deviations', '7'), (42, 'spikekill_avgnan', 'nan')");
        $this->database->exec("INSERT INTO host (id, description, hostname) VALUES (1, 'spike host', 'localhost')");
        $this->database->exec('INSERT INTO graph_local (id, host_id, graph_template_id) VALUES (100, 1, 0), (101, 1, 0)');
        $this->database->exec("INSERT INTO graph_templates_graph (local_graph_id, title_cache) VALUES (100, 'inside'), (101, 'outside')");
        $this->database->exec('INSERT INTO data_local (id, host_id, data_template_id) VALUES (300, 1, 0), (301, 1, 0)');
        $data = $this->database->prepare('INSERT INTO data_template_data (local_data_id, name_cache, data_source_path) VALUES (?, ?, ?)');
        self::assertTrue($data->execute([300, 'inside', '<path_rra>/inside.rrd']));
        self::assertTrue($data->execute([301, 'outside', $this->outside . '/outside.rrd']));
        $this->database->exec("INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES (200, 300, 'traffic'), (201, 301, 'traffic')");
        $this->database->exec('INSERT INTO graph_templates_item (local_graph_id, task_item_id) VALUES (100, 200), (101, 201)');

        foreach ([$this->directory . '/rra/inside.rrd', $this->outside . '/outside.rrd'] as $file) {
            $create = new Process([$rrdtool, 'create', $file, '--start', '1700000000', '--step', '300', 'DS:traffic:GAUGE:600:U:U', 'RRA:AVERAGE:0.5:1:20']);
            $create->mustRun();
            $samples = [];
            for ($i = 1; $i <= 12; $i++) {
                $samples[] = (1700000000 + 300 * $i) . ':' . ($i === 6 ? 100000 : 10);
            }
            (new Process([$rrdtool, 'update', $file, ...$samples]))->mustRun();
        }
    }

    protected function tearDown(): void
    {
        $this->uninstallLegacy([$this->outside]);
    }

    public function testTheAccountsSpikeSettingsFillWhatTheRequestLeavesEmpty(): void
    {
        $result = $this->runWorker(['actor' => 42, 'graph' => 100, 'method' => 'stddev', 'dryrun' => true, 'avgnan' => '', 'outlier_start' => '', 'outlier_end' => '']);

        self::assertSame('ok', $result['status']);
        // The account's settings_user rows, not the global settings (10 deviations, Avg).
        self::assertStringContainsString('Standard Devs: 7', $result['results']);
        self::assertStringContainsString('Repair Type:   Nan', $result['results']);
        self::assertStringContainsString($this->directory . '/rra/inside.rrd', $result['results']);
    }

    public function testRequestParametersOverrideTheAccountsSettings(): void
    {
        $before = hash_file('sha256', $this->directory . '/rra/inside.rrd');
        $result = $this->runWorker(['actor' => 42, 'graph' => 100, 'method' => 'variance', 'dryrun' => true, 'avgnan' => 'last', 'outlier_start' => '1700000300', 'outlier_end' => '1700003600']);

        self::assertSame('ok', $result['status']);
        self::assertStringContainsString('Method:        Variance', $result['results']);
        self::assertStringContainsString('Repair Type:   Last', $result['results']);
        self::assertStringContainsString('Window Start:  1700000300', $result['results']);
        self::assertSame($before, hash_file('sha256', $this->directory . '/rra/inside.rrd'), 'A dry run must not rewrite the RRD file.');
    }

    public function testAPathOutsideTheRraDirectoryIsNeverHandedToTheEngine(): void
    {
        $file = $this->outside . '/outside.rrd';
        $before = [hash_file('sha256', $file), filemtime($file)];
        $result = $this->runWorker(['actor' => 42, 'graph' => 101, 'method' => 'stddev', 'dryrun' => false, 'avgnan' => 'avg', 'outlier_start' => '', 'outlier_end' => '']);

        self::assertSame(['status' => 'ok', 'results' => ''], $result);
        clearstatcache();
        self::assertSame($before, [hash_file('sha256', $file), filemtime($file)]);
        self::assertSame(['outside.rrd'], array_values(array_diff(scandir($this->outside), ['.', '..'])));
        self::assertStringContainsString('RRD path is outside the RRA directory', (string) file_get_contents($this->directory . '/log/cacti.log'));
    }

    public function testAccountsWithoutTheRealmOrTheGraphAreDenied(): void
    {
        $before = hash_file('sha256', $this->directory . '/rra/inside.rrd');
        foreach ([43, 44] as $actor) {
            $result = $this->runWorker(['actor' => $actor, 'graph' => 100, 'method' => 'stddev', 'dryrun' => false, 'avgnan' => 'avg', 'outlier_start' => '', 'outlier_end' => '']);
            self::assertSame(['status' => 'denied', 'results' => ''], $result, (string) $actor);
        }
        self::assertSame($before, hash_file('sha256', $this->directory . '/rra/inside.rrd'));
    }

    public function testGraphItemsWithoutADataSourceAreSkipped(): void
    {
        // A COMMENT or HRULE item has no data source; it joins to no RRD file.
        $this->database->exec('INSERT INTO graph_templates_item (local_graph_id, task_item_id) VALUES (100, 0), (100, 999)');
        $result = $this->runWorker(['actor' => 42, 'graph' => 100, 'method' => 'stddev', 'dryrun' => true, 'avgnan' => '', 'outlier_start' => '', 'outlier_end' => '']);

        self::assertSame('ok', $result['status']);
        self::assertStringContainsString($this->directory . '/rra/inside.rrd', $result['results']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidCommands(): iterable
    {
        $valid = ['actor' => 42, 'graph' => 100, 'method' => 'stddev', 'dryrun' => false, 'avgnan' => 'avg', 'outlier_start' => '', 'outlier_end' => ''];
        yield 'unknown key' => [$valid + ['path' => '/etc/passwd']];
        yield 'actor as text' => [['actor' => '42'] + $valid];
        yield 'graph zero' => [['graph' => 0] + $valid];
        yield 'unknown method' => [['method' => 'erase'] + $valid];
        yield 'dry run as text' => [['dryrun' => 'false'] + $valid];
        yield 'window as number' => [['outlier_start' => 1700000300] + $valid];
    }

    /** @param array<string, mixed> $command */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCommands')]
    public function testAnInvalidCommandChangesNoFile(array $command): void
    {
        $before = hash_file('sha256', $this->directory . '/rra/inside.rrd');
        $result = $this->runWorker($command);

        self::assertSame(['status' => 'failed', 'results' => ''], $result);
        self::assertSame($before, hash_file('sha256', $this->directory . '/rra/inside.rrd'));
        self::assertSame([], array_values(array_diff(scandir($this->directory . '/backup'), ['.', '..'])));
        self::assertStringContainsString('ERROR: Spike removal worker failed: RuntimeException', (string) file_get_contents($this->directory . '/log/cacti.log'));
    }

    public function testAnUnreadableDataSourceListChangesNoFile(): void
    {
        $before = hash_file('sha256', $this->directory . '/rra/inside.rrd');
        $this->database->exec('RENAME TABLE data_template_rrd TO data_template_rrd_hidden');
        $result = $this->runWorker(['actor' => 42, 'graph' => 100, 'method' => 'stddev', 'dryrun' => false, 'avgnan' => 'avg', 'outlier_start' => '', 'outlier_end' => '']);

        self::assertSame(['status' => 'failed', 'results' => ''], $result);
        self::assertSame($before, hash_file('sha256', $this->directory . '/rra/inside.rrd'));
        self::assertStringContainsString('ERROR: Spike removal worker failed: RuntimeException', (string) file_get_contents($this->directory . '/log/cacti.log'));
    }

    public function testAWebRequestIsRefusedBeforeTheWorkerReadsInputOrLoadsCacti(): void
    {
        [$head, $body] = explode("\r\n\r\n", $this->requestWorkerOverHttp('legacy-spike-removal.php'), 2);

        self::assertStringStartsWith('HTTP/1.0 404 Not Found', $head);
        self::assertSame('', $body);
        self::assertFileDoesNotExist($this->directory . '/log/cacti.log');
    }

    /** @return array{status: string, results: string} */
    private function runWorker(array $command): array
    {
        $process = $this->runMeasuredWorker('legacy-spike-removal.php', json_encode($command, JSON_THROW_ON_ERROR));
        $lines = preg_grep('/^KADUPUL_SPIKE_REMOVAL_RESULT=/', explode("\n", $process->getOutput()));
        self::assertCount(1, $lines, $process->getOutput() . $process->getErrorOutput());
        $result = json_decode(substr((string) reset($lines), strlen('KADUPUL_SPIKE_REMOVAL_RESULT=')), true, 4, JSON_THROW_ON_ERROR);
        self::assertSame($result['status'] === 'ok' ? 0 : 1, $process->getExitCode());

        return $result;
    }
}
