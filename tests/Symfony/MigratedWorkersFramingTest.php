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
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAccountProfileGateway;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyIdentityWorker;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyUserAdminGateway;
use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyWorkerProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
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
            '/src/Platform',
            '/src/Platform/Infrastructure',
            '/src/Platform/Infrastructure/Legacy',
        ] as $folder) {
            self::assertTrue(mkdir($this->directory . $folder, 0700));
        }
        foreach (['worker-io.php', 'worker-identity.php', 'worker-main-database.php'] as $shared) {
            self::assertTrue(copy($this->root . '/bin/' . $shared, $this->directory . '/bin/' . $shared));
        }
        self::assertNotFalse(file_put_contents(
            $this->directory . '/src/Platform/Infrastructure/Legacy/BrowserWorkerSession.php',
            '<?php require_once ' . var_export($this->root . '/src/Platform/Infrastructure/Legacy/BrowserWorkerSession.php', true) . ';',
        ));
        self::assertNotFalse(file_put_contents(
            $this->directory . '/src/Platform/Infrastructure/Legacy/LegacyConnectionRegistry.php',
            '<?php require_once ' . var_export($this->root . '/src/Platform/Infrastructure/Legacy/LegacyConnectionRegistry.php', true) . ';',
        ));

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

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDatabaseBackedSessionMintsPluginCsrfPreservesMetadataAndInvalidatesCachesAcrossWorkers(): void
    {
        self::assertTrue(copy($this->root . '/bin/legacy-account-profile.php', $this->directory . '/bin/legacy-account-profile.php'));
        self::assertTrue(copy($this->root . '/bin/legacy-user-admin.php', $this->directory . '/bin/legacy-user-admin.php'));
        self::assertTrue(copy($this->root . '/include/session.php', $this->directory . '/include/session.php'));
        self::assertTrue(copy($this->root . '/include/csrf.php', $this->directory . '/include/csrf.php'));

        $sqlitePath = $this->directory . '/sessions.sqlite';
        $pdo = new \PDO('sqlite:' . $sqlitePath);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE sessions (id TEXT PRIMARY KEY, remote_addr TEXT NOT NULL, access INTEGER NOT NULL, data TEXT NOT NULL, user_id INTEGER NOT NULL, user_agent TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $pdo->exec("INSERT INTO settings (name, value) VALUES ('force_https', 'on')");

        $sid = 'dbSessionId12345678901234';
        $encodeSession = static function (array $payload) use ($sid): string {
            session_set_save_handler(new class () implements \SessionHandlerInterface {
                #[\Override]
                public function open(string $path, string $name): bool
                {
                    return true;
                }

                #[\Override]
                public function close(): bool
                {
                    return true;
                }

                #[\Override]
                public function read(string $id): string
                {
                    return '';
                }

                #[\Override]
                public function write(string $id, string $data): bool
                {
                    return true;
                }

                #[\Override]
                public function destroy(string $id): bool
                {
                    return true;
                }

                #[\Override]
                public function gc(int $max_lifetime): int
                {
                    return 0;
                }
            }, false);
            session_name('Cacti');
            session_id($sid);
            session_start(['use_cookies' => false, 'use_strict_mode' => false]);
            $_SESSION = $payload;
            $encoded = session_encode();
            session_abort();

            return is_string($encoded) ? $encoded : '';
        };

        $initialData = $encodeSession([
            'cacti_cwd' => $this->directory,
            'sess_user_id' => 1,
            'sess_user_language' => 'fr-FR',
            'sess_user_config_array' => ['x' => '1'],
            'selected_theme' => 'modern',
            'sess_messages' => [1 => ['message' => 'Saved earlier', 'level' => 1]],
        ]);
        $pdo->prepare('INSERT INTO sessions (id, remote_addr, access, data, user_id, user_agent) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$sid, '198.51.100.42', time(), $initialData, 1, 'KadupulBrowser/2.0']);

        $sessionStoreStub = <<<'PHP'
<?php
final class CactiSessionData
{
    public static function monotonic(string $stored, string $data, string $serializer): string|false
    {
        return $data;
    }
}

final class CactiSessionStore
{
    /** @var array<string, bool> */
    private array $confirmed = [];

    public function __construct(
        private PDO $database,
        private string $schema,
        private string $serializer,
        private Closure $selected,
    ) {}

    public static function validId(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9,-]{1,32}\z/D', $id) === 1;
    }

    public function ensureColumns(): bool
    {
        return $this->schema === 'remote_primary' && ($this->selected)() === $this->database;
    }

    public function open(): bool
    {
        return $this->ensureColumns();
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        if (!$this->ensureColumns()) {
            return false;
        }
        $stmt = $this->database->prepare('SELECT data FROM sessions WHERE id = ?');
        $stmt->execute([$id]);
        $data = $stmt->fetchColumn();

        return is_string($data) ? $data : '';
    }

    public function exists(string $id): bool
    {
        return $this->read($id) !== '';
    }

    public function write(string $id, string $data, string $address, string $agent): bool
    {
        if (!$this->ensureColumns()) {
            return false;
        }
        $flag = $this->database->query("SELECT value FROM settings WHERE name = 'test_unconfirmed_write'")->fetchColumn();
        $stmt = $this->database->prepare('UPDATE sessions SET data = ?, remote_addr = ?, user_agent = ?, access = ? WHERE id = ?');
        $ok = $stmt->execute([$data, $address, $agent, time(), $id]);
        $this->confirmed[$id] = $ok && $flag !== '1';

        return $ok;
    }

    public function writeConfirmed(string $id): bool
    {
        return ($this->selected)() === $this->database && ($this->confirmed[$id] ?? false);
    }

    public function destroy(string $id): bool
    {
        return $this->database->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
    }

    public function clean(int $max): bool
    {
        return true;
    }
}
PHP;
        self::assertNotFalse(file_put_contents($this->directory . '/lib/session_store.php', $sessionStoreStub));

        $dbGlobal = sprintf(
            <<<'PHP'
<?php
require_once %s;
$bootstrapHttpsObserved = $_SERVER['HTTPS'] ?? 'missing';
$cacti_db_session = true;
$cacti_session_name = 'Cacti';
$config = ['poller_id' => 2, 'connection' => 'online', 'url_path' => '/', 'proxy_headers' => [], 'proxy_trusted_addresses' => []];
$database_hostname = 'local-collector';
$database_port = '3306';
$database_default = 'local_collector';
$database_username = 'u';
$database_password = 'p';
$database_type = 'mysql';
$database_retries = 1;
$database_ssl = false;
$database_ssl_key = '';
$database_ssl_cert = '';
$database_ssl_ca = '';
$rdatabase_hostname = 'primary-db';
$rdatabase_port = '3306';
$rdatabase_default = 'remote_primary';
$rdatabase_username = 'ru';
$rdatabase_password = 'rp';
$rdatabase_type = 'mysql';
$rdatabase_retries = 1;
$rdatabase_ssl = false;
$rdatabase_ssl_key = '';
$rdatabase_ssl_cert = '';
$rdatabase_ssl_ca = '';
$database_sessions = [];

function db_connect_real(string $host, mixed $user, mixed $pass, string $db, mixed $type, mixed $port): PDO {
    $pdo = new PDO('sqlite:' . %s);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    \Kadupul\Platform\Infrastructure\Legacy\LegacyConnectionRegistry::setSession("$host:$port:$db", $pdo);
    return $pdo;
}
$local_db_cnn_id = db_connect_real($database_hostname, $database_username, $database_password, $database_default, $database_type, $database_port);
$remote_db_cnn_id = db_connect_real($rdatabase_hostname, $rdatabase_username, $rdatabase_password, $rdatabase_default, $rdatabase_type, $rdatabase_port);

function db_table_exists(string $table): bool { return $table === 'sessions'; }
function get_client_addr(): string|false {
    $peer = $_SERVER['REMOTE_ADDR'] ?? '';
    return is_string($peer) && filter_var($peer, FILTER_VALIDATE_IP) !== false ? $peer : false;
}
function get_guest_account(): int { return 0; }
function cacti_sizeof(mixed $value): int { return is_countable($value) ? count($value) : 0; }
function db_fetch_row_prepared(string $sql, array $params = []): array {
    if (str_contains($sql, 'FROM user_auth')) {
        return ['id' => 1, 'username' => 'admin', 'full_name' => 'Admin', 'email_address' => '', 'realm' => 0, 'enabled' => 'on', 'locked' => '', 'password' => 'hash'];
    }
    if (str_contains($sql, 'FROM sessions')) {
        $pdo = \Kadupul\Platform\Infrastructure\Legacy\LegacyConnectionRegistry::select(null);
        $stmt = $pdo->prepare('SELECT user_agent, remote_addr FROM sessions WHERE id = ?');
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : [];
    }
    return [];
}
function db_fetch_cell_prepared(string $sql, array $params = []): mixed { return 1; }
function db_fetch_assoc_prepared(string $sql, array $params = []): array { return []; }
function is_realm_allowed(int $realm, int $userId = 0): bool { return true; }
function read_config_option(string $name): string { return '0'; }
function is_view_allowed(string $view): bool { return false; }
function api_auth_clear_user_settings(): void { $_SESSION['sess_messages'][37] = ['message' => 'Settings reset', 'level' => 1]; }
function save_user_settings(int $id): void {}
function reset_user_perms(int $id): void {}
function api_plugin_hook_function(string $hook, mixed $parm): mixed {
    global $bootstrapHttpsObserved;
    if ($hook === 'auth_profile_tabs' && is_array($parm)) {
        $parm['notify'] = ['display' => 'Notify'];
        return $parm;
    }
    if ($hook === 'auth_profile_run_action' && $parm === 'notify') {
        echo '<form data-bootstrap-https="' . htmlspecialchars((string) $bootstrapHttpsObserved, ENT_QUOTES) . '" data-plugin-token="' . htmlspecialchars(kadupul_csrf_token(), ENT_QUOTES) . '">Notify</form>';
    }
    return $parm;
}
function __(string $text, mixed ...$args): string { return $args === [] ? $text : vsprintf($text, $args); }
PHP,
            var_export($this->root . '/include/vendor/autoload.php', true),
            var_export($sqlitePath, true),
        );
        self::assertNotFalse(file_put_contents($this->directory . '/include/global.php', $dbGlobal));

        $db = new class ($pdo) implements DatabaseConnection {
            public function __construct(private readonly \PDO $pdo) {}

            #[\Override]
            public function get(): \PDO
            {
                return $this->pdo;
            }
        };
        $cfg = $this->createStub(LegacyConfiguration::class);
        $cfg->method('values')->willReturn([
            'session_name' => 'Cacti',
            'database_sessions' => true,
            'url_path' => '/',
            'cookie_domain' => '',
            'root' => $this->directory,
        ]);

        $_COOKIE = ['Cacti' => $sid];
        $requests = new RequestStack();
        $requests->push(Request::create(
            'https://example.test/account/profile?tab=notify',
            'GET',
            [],
            ['Cacti' => $sid],
            [],
            [
                'HTTPS' => 'on',
                'REMOTE_ADDR' => '198.51.100.42',
                'HTTP_USER_AGENT' => 'KadupulBrowser/2.0',
            ],
        ));

        try {
            $shared = new SharedSession($requests, $cfg, new ReadOnlyDatabaseSessionHandler($db), $db);
            $workerProcess = new LegacyWorkerProcess($this->directory, PHP_BINARY);
            $audit = $this->createStub(AuditTrail::class);
            $identityWorker = new LegacyIdentityWorker($workerProcess, $audit, $shared, $requests);
            $profileGateway = new LegacyAccountProfileGateway($identityWorker, $shared);
            $userAdminGateway = new LegacyUserAdminGateway($identityWorker);

            $state = $profileGateway->find(1, 'notify', true);
            self::assertSame(PHP_SESSION_NONE, session_status());
            self::assertNotNull($state->pluginCsrfToken);
            self::assertNotSame('', $state->pluginCsrfToken);
            self::assertNotNull($state->pluginHtml);
            self::assertStringContainsString('data-bootstrap-https="on"', $state->pluginHtml);
            self::assertSame(1, preg_match('/data-plugin-token="([^"]+)"/', $state->pluginHtml, $inlineMatch));
            $pluginInlineToken = html_entity_decode($inlineMatch[1], ENT_QUOTES);

            self::assertTrue($profileGateway->verifyPageToken($state->pluginCsrfToken, true));
            self::assertFalse($profileGateway->verifyPageToken($state->pluginCsrfToken, false));
            self::assertTrue($profileGateway->verifyPageToken($pluginInlineToken, true));
            self::assertFalse($profileGateway->verifyPageToken($pluginInlineToken, false));
            self::assertSame(PHP_SESSION_NONE, session_status());

            $rowAfterFind = $pdo->query("SELECT remote_addr, user_agent FROM sessions WHERE id = '" . $sid . "'")->fetch(\PDO::FETCH_ASSOC);
            self::assertIsArray($rowAfterFind);
            self::assertSame('198.51.100.42', $rowAfterFind['remote_addr']);
            self::assertSame('KadupulBrowser/2.0', $rowAfterFind['user_agent']);
            $decodedAfterFind = $shared->read();
            self::assertSame('fr-FR', $decodedAfterFind['sess_user_language'] ?? null);

            $profileGateway->resetAll(1, 'general');
            $rowAfterReset = $pdo->query("SELECT remote_addr, user_agent FROM sessions WHERE id = '" . $sid . "'")->fetch(\PDO::FETCH_ASSOC);
            self::assertIsArray($rowAfterReset);
            self::assertSame('198.51.100.42', $rowAfterReset['remote_addr']);
            self::assertSame('KadupulBrowser/2.0', $rowAfterReset['user_agent']);
            $decodedAfterReset = $shared->read();
            self::assertArrayNotHasKey('sess_user_language', $decodedAfterReset);
            self::assertArrayNotHasKey('sess_user_config_array', $decodedAfterReset);
            self::assertArrayNotHasKey('selected_theme', $decodedAfterReset);
            self::assertSame([1 => ['message' => 'Saved earlier', 'level' => 1]], $decodedAfterReset['sess_messages'] ?? null, 'Only the message this reset raised is removed.');

            $reseeded = $encodeSession($decodedAfterReset + [
                'sess_user_language' => 'fr-FR',
                'sess_user_config_array' => ['x' => '1'],
                'selected_theme' => 'modern',
            ]);
            $pdo->prepare('UPDATE sessions SET data = ? WHERE id = ?')->execute([$reseeded, $sid]);

            $expectedRevision = hash('sha256', json_encode([
                'id' => 1,
                'username' => 'admin',
                'realm' => 0,
                'full_name' => 'Admin',
                'email_address' => '',
                'enabled' => 'on',
                'locked' => '',
                'must_change_password' => '',
                'password_change' => '',
                'graph_settings' => '',
                'show_tree' => '',
                'show_list' => '',
                'show_preview' => '',
                'login_opts' => 1,
                'policy_graphs' => 1,
                'policy_trees' => 1,
                'policy_hosts' => 1,
                'policy_graph_templates' => 1,
                'pw_hash_digest' => hash('sha256', 'hash'),
                'realms' => [],
                'groups' => [],
                'perms' => [],
            ], JSON_THROW_ON_ERROR));
            $userAdminGateway->saveSettings(1, 1, ['selected_theme' => 'dark'], $expectedRevision);

            $rowAfterAdminSave = $pdo->query("SELECT user_agent FROM sessions WHERE id = '" . $sid . "'")->fetch(\PDO::FETCH_ASSOC);
            self::assertIsArray($rowAfterAdminSave);
            self::assertSame('KadupulBrowser/2.0', $rowAfterAdminSave['user_agent']);
            $decodedAfterAdminSave = $shared->read();
            self::assertArrayNotHasKey('sess_user_language', $decodedAfterAdminSave);
            self::assertArrayNotHasKey('sess_user_config_array', $decodedAfterAdminSave);
            self::assertArrayNotHasKey('selected_theme', $decodedAfterAdminSave);

            // A second GET on the plugin tab with an already-stored CSRF secret must also confirm cleanly.
            $secondState = $profileGateway->find(1, 'notify', true);
            self::assertNotNull($secondState->pluginCsrfToken);
            self::assertTrue($profileGateway->verifyPageToken($secondState->pluginCsrfToken, true));

            $pdo->exec("INSERT INTO settings (name, value) VALUES ('test_unconfirmed_write', '1')");
            $this->expectException(\RuntimeException::class);
            $profileGateway->find(1, 'notify', true);
        } finally {
            $_COOKIE = [];
        }
    }
}
