<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Domain\DataSourceRejected;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyTemplateWorker;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Infrastructure\Legacy\LegacyWorkerProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Exercises the migrated identity and graphing bin/legacy-*.php workers as real
 * PHP subprocesses through LegacyWorkerProcess and LegacyTemplateWorker, both
 * with ordinary bootstrap output and with an unremovable output buffer.
 */
final class MigratedWorkersFramingTest extends TestCase
{
    private const array LIB_STUBS = [
        'lib/api_aggregate.php',
        'lib/api_automation.php',
        'lib/api_data_source.php',
        'lib/api_device.php',
        'lib/api_graph.php',
        'lib/api_tree.php',
        'lib/auth.php',
        'lib/auth_profile.php',
        'lib/data_input_worker.php',
        'lib/data_query.php',
        'lib/graph_data_removal.php',
        'lib/graph_item_editor.php',
        'lib/graph_template_input.php',
        'lib/graphs.php',
        'lib/html_form_template.php',
        'lib/html_graph.php',
        'lib/html_tree.php',
        'lib/poller.php',
        'lib/reports.php',
        'lib/rrd.php',
        'lib/snmp.php',
        'lib/sort.php',
        'lib/template.php',
        'lib/user_admin.php',
        'lib/user_group_admin.php',
        'lib/utility.php',
        'src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php',
        'src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php',
        'src/IdentityAccess/Infrastructure/Legacy/PermissionRealms.php',
    ];

    private string $root;

    private string $directory;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/migrated-worker-framing-' . bin2hex(random_bytes(8));
        foreach ([
            '',
            '/bin',
            '/include',
            '/lib',
            '/src',
            '/src/IdentityAccess',
            '/src/IdentityAccess/Infrastructure',
            '/src/IdentityAccess/Infrastructure/Legacy',
        ] as $folder) {
            self::assertTrue(mkdir($this->directory . $folder, 0700));
        }
        self::assertTrue(copy($this->root . '/bin/worker-io.php', $this->directory . '/bin/worker-io.php'));

        $bootstrap = sprintf(
            <<<'PHP'
            <?php
            require_once %s;
            $database_hostname = 'localhost';
            $database_port = '3306';
            $database_default = 'cacti';
            $database_sessions = [];
            function get_guest_account(): int { return 0; }
            function cacti_sizeof(mixed $value): int { return is_countable($value) ? count($value) : 0; }
            function db_fetch_row_prepared(string $sql, array $params = []): array {
                if (getenv('KADUPUL_TEST_WORKER_OK') === '1' && str_contains($sql, 'FROM user_auth')) {
                    return ['id' => 1, 'username' => 'admin', 'full_name' => 'Admin', 'email_address' => '', 'realm' => 0, 'enabled' => 'on', 'locked' => ''];
                }
                return [];
            }
            function db_fetch_cell_prepared(string $sql, array $params = []): mixed {
                return getenv('KADUPUL_TEST_WORKER_OK') === '1' ? 1 : false;
            }
            function db_fetch_assoc_prepared(string $sql, array $params = []): array { return []; }
            function is_realm_allowed(int $realm, int $userId = 0): bool { return getenv('KADUPUL_TEST_WORKER_OK') === '1'; }
            function read_config_option(string $name): string { return '0'; }
            function is_view_allowed(string $view): bool { return false; }
            function api_plugin_hook_function(string $hook, mixed $parm): mixed { return $parm; }
            function __(string $text, mixed ...$args): string { return $args === [] ? $text : vsprintf($text, $args); }
            PHP,
            var_export($this->root . '/tests/Fixtures/worker-output-buffer-bootstrap.php', true),
        );

        self::assertNotFalse(file_put_contents($this->directory . '/include/cli_check.php', $bootstrap));
        self::assertNotFalse(file_put_contents($this->directory . '/include/global.php', $bootstrap));
        foreach (self::LIB_STUBS as $stub) {
            self::assertNotFalse(file_put_contents($this->directory . '/' . $stub, '<?php'));
        }
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** @return iterable<string, array{string, string}> */
    public static function identityWorkers(): iterable
    {
        yield 'account profile' => ['legacy-account-profile.php', 'KADUPUL_ACCOUNT_PROFILE_RESULT'];
        yield 'user admin' => ['legacy-user-admin.php', 'KADUPUL_USER_ADMIN_RESULT'];
        yield 'user group admin' => ['legacy-user-group-admin.php', 'KADUPUL_USER_GROUP_RESULT'];
    }

    #[DataProvider('identityWorkers')]
    public function testIdentityWorkerFramesInvalidAndDeniedCommandsForLegacyWorkerProcess(string $script, string $marker): void
    {
        self::assertTrue(copy($this->root . '/bin/' . $script, $this->directory . '/bin/' . $script));
        $runner = new LegacyWorkerProcess($this->directory, PHP_BINARY);

        $invalid = $runner->run($script, $marker, [], 10.0);
        self::assertFalse($invalid['ok']);
        self::assertSame(['status' => 'failed'], $invalid['result']);
        self::assertSame('', $invalid['errors']);

        $denied = $runner->run($script, $marker, [
            'actor' => 1,
            'action' => 'find',
            'database' => 'web',
            'payload' => ['id' => 0, 'tab' => 'general'],
        ], 10.0);
        self::assertFalse($denied['ok']);
        self::assertSame('failed', $denied['result']['status'] ?? null);
        self::assertSame('', $denied['output']);
        self::assertSame('', $denied['errors']);
    }

    #[DataProvider('identityWorkers')]
    public function testIdentityWorkerSucceedsThroughLegacyWorkerProcessAndFailsOnUnremovableBuffer(string $script, string $marker): void
    {
        self::assertTrue(copy($this->root . '/bin/' . $script, $this->directory . '/bin/' . $script));

        $okProcess = new Process(
            [PHP_BINARY, $this->directory . '/bin/' . $script],
            $this->directory,
            [
                'KADUPUL_OUTPUT_BUFFER_FIXTURE' => $this->directory,
                'KADUPUL_OUTPUT_BUFFER_UNREMOVABLE' => '0',
                'KADUPUL_TEST_WORKER_OK' => '1',
            ],
            json_encode([
                'actor' => 1,
                'action' => 'find',
                'database' => 'web',
                'payload' => ['id' => 0, 'tab' => 'general'],
            ], JSON_THROW_ON_ERROR),
            10.0,
        );
        $okProcess->run();
        self::assertSame(0, $okProcess->getExitCode(), $okProcess->getErrorOutput());
        self::assertStringStartsWith($marker . '={"status":"ok"', $okProcess->getOutput());

        $unremovableProcess = new Process(
            [PHP_BINARY, $this->directory . '/bin/' . $script],
            $this->directory,
            [
                'KADUPUL_OUTPUT_BUFFER_FIXTURE' => $this->directory,
                'KADUPUL_OUTPUT_BUFFER_UNREMOVABLE' => '1',
                'KADUPUL_TEST_WORKER_OK' => '1',
            ],
            json_encode([
                'actor' => 1,
                'action' => 'find',
                'database' => 'web',
                'payload' => ['id' => 0, 'tab' => 'general'],
            ], JSON_THROW_ON_ERROR),
            10.0,
        );
        $unremovableProcess->run();
        self::assertSame(1, $unremovableProcess->getExitCode());
        self::assertSame('bootstrap outputunremovable output' . $marker . '={"status":"failed"}' . "\n", $unremovableProcess->getOutput());
    }

    /** @return iterable<string, array{string, string, class-string<\Throwable>}> */
    public static function graphingTemplateWorkers(): iterable
    {
        yield 'data source editor' => ['legacy-data-source-editor.php', 'KADUPUL_DATA_SOURCE_RESULT', DataSourceRejected::class];
        yield 'graph editor' => ['legacy-graph-editor.php', 'KADUPUL_GRAPH_EDITOR_RESULT', GraphRejected::class];
        yield 'graph create' => ['legacy-graph-create.php', 'KADUPUL_GRAPH_CREATE_RESULT', GraphRejected::class];
    }

    /**
     * @param class-string<\Throwable> $expectedException
     */
    #[DataProvider('graphingTemplateWorkers')]
    public function testGraphingWorkerFramesEnvelopeForLegacyTemplateWorkerAndHandlesUnremovableBuffer(
        string $script,
        string $marker,
        string $expectedException,
    ): void {
        self::assertTrue(copy($this->root . '/bin/' . $script, $this->directory . '/bin/' . $script));

        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute(['path_php_binary', PHP_BINARY]);
        $db = new class ($pdo) implements DatabaseConnection {
            public function __construct(private readonly \PDO $pdo) {}

            #[\Override]
            public function get(): \PDO
            {
                return $this->pdo;
            }
        };

        $templateWorker = new LegacyTemplateWorker($db, $this->directory);
        $nonce = str_repeat('a', 32);

        $caught = null;
        try {
            $templateWorker->run(
                $script,
                $marker,
                7,
                'unknown_action',
                12,
                [],
                $nonce,
                10.0,
                [
                    'rejected' => static fn(array $r): \Throwable => new $expectedException(
                        is_string($r['message'] ?? null) ? $r['message'] : 'Rejected.',
                    ),
                ],
            );
        } catch (\Throwable $error) {
            $caught = $error;
        }
        self::assertInstanceOf($expectedException, $caught);
        self::assertSame('Invalid command.', $caught->getMessage());

        $unremovable = new Process(
            [PHP_BINARY, $this->directory . '/bin/' . $script],
            $this->directory,
            [
                'KADUPUL_OUTPUT_BUFFER_FIXTURE' => $this->directory,
                'KADUPUL_OUTPUT_BUFFER_UNREMOVABLE' => '1',
            ],
            json_encode([
                'actor' => 7,
                'action' => 'unknown_action',
                'id' => 12,
                'nonce' => $nonce,
                'payload' => [],
            ], JSON_THROW_ON_ERROR),
            10.0,
        );
        $unremovable->run();
        self::assertSame(1, $unremovable->getExitCode());
        self::assertSame(
            'bootstrap outputunremovable output' . $marker . '={"actor":7,"action":"unknown_action","request_id":12,"nonce":"' . $nonce . '","status":"failed","result":[]}' . "\n",
            $unremovable->getOutput(),
        );
    }
}
