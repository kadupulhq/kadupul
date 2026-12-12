<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\CodeCoverage;
use Symfony\Component\Process\Process;

/**
 * Runs the unchanged bin/legacy-report-{admin,user}.php workers through the
 * real legacy-console-handoff.php, include/auth.php, lib/reports.php,
 * lib/html_reports.php and ReportWorkerRuntime, against cacti.sql in MySQL or
 * MariaDB and a real native session. Mail goes to a sendmail stand-in that
 * keeps or refuses the message; nothing is delivered.
 */
final class ReportWorkerNativeTest extends TestCase
{
    private const int OWNER = 42;
    private const int OTHER = 43;

    private static ?bool $childPcovLoaded = null;
    private static bool $coverageRejectionsVerified = false;
    private ?\PDO $database = null;
    private string $schema = '';
    private string $directory = '';
    private string $dsn = '';
    private string $credential = '';

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for the native report workers.');
        }
        $root = dirname(__DIR__, 2);
        $this->database = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'report_worker_' . bin2hex(random_bytes(8));
        $this->database->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
        $this->database->exec('USE `' . $this->schema . '`');
        $this->database->exec("SET SESSION sql_mode = ''");
        $source = (string) file_get_contents($root . '/cacti.sql');
        preg_match_all('/^CREATE TABLE `?([a-z_]+)`? \(/m', $source, $tables);
        self::assertGreaterThan(50, count($tables[1]));
        foreach ($tables[1] as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \([^;]*?\)\s+ENGINE\s*=[^;]*;/s', $source, $match), $table);
            $this->database->exec($match[0]);
        }
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/report-native-worker-' . bin2hex(random_bytes(10));
        foreach (['', '/bin', '/include', '/sessions', '/log', '/mail'] as $folder) {
            self::assertTrue(mkdir($this->directory . $folder, 0700));
        }
        foreach (['legacy-report-admin.php', 'legacy-report-user.php', 'legacy-console-handoff.php', 'worker-io.php'] as $worker) {
            self::assertTrue(copy($root . '/bin/' . $worker, $this->directory . '/bin/' . $worker));
        }
        // The real include/ tree; only include/config.php is the fixture. global.php
        // and auth.php are copies because they locate the installation by __DIR__.
        foreach ((array) scandir($root . '/include') as $entry) {
            if (!is_string($entry) || in_array($entry, ['.', '..', 'config.php', 'config.php.dist'], true)) {
                continue;
            }
            $from = $root . '/include/' . $entry;
            $to = $this->directory . '/include/' . $entry;
            self::assertTrue(in_array($entry, ['global.php', 'auth.php'], true) ? copy($from, $to) : symlink($from, $to), $entry);
        }
        self::assertTrue(copy($root . '/tests/Fixtures/report-runtime-config.php', $this->directory . '/include/config.php'));
        foreach (['lib', 'locales', 'src', 'formats', 'images', 'resource', 'plugins'] as $link) {
            if (file_exists($root . '/' . $link)) {
                self::assertTrue(symlink($root . '/' . $link, $this->directory . '/' . $link));
            }
        }
        self::assertNotFalse(file_put_contents($this->directory . '/log/cacti.log', ''));
        $this->credential = hash('sha256', 'local-report-fixture-password-hash');
        $users = $this->database->prepare("INSERT INTO user_auth (id, username, password, enabled, realm, must_change_password, password_change) VALUES (?, ?, 'local-report-fixture-password-hash', 'on', 0, '', 'on')");
        $users->execute([self::OWNER, 'owner']);
        $users->execute([self::OTHER, 'other']);
        $this->database->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (42, 8), (42, 22), (43, 8), (43, 22)');
        $settings = $this->database->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
        foreach (['auth_method' => '1', 'guest_user' => '0', 'path_cactilog' => $this->directory . '/log/cacti.log', 'path_stderrlog' => '',
            'log_destination' => '1', 'log_verbosity' => '1', 'i18n_language_support' => '0', 'poller_interval' => '300',
            'settings_how' => '1', 'settings_sendmail_path' => $root . '/tests/Fixtures/report-sendmail.php', 'storage_location' => '0',
            'path_rrdtool' => '', 'graph_auth_method' => '2', 'auth_cache_enabled' => ''] as $name => $value) {
            self::assertTrue($settings->execute([$name, $value]));
        }
        $this->database->exec("INSERT INTO version (cacti) VALUES ('" . trim((string) file_get_contents($root . '/include/cacti_version')) . "')");
        $report = $this->database->prepare("INSERT INTO reports (id, user_id, name, cformat, format_file, font_size, alignment, graph_linked, intrvl, `count`, `offset`, mailtime, subject, from_name, from_email, email, bcc, attachment_type, graph_height, graph_width, graph_columns, thumbnails, lastsent, enabled)
            VALUES (?, ?, ?, '', '', 16, 1, '', 1, 1, 0, 1767254400, '', 'Ops', 'ops@example.test', ?, '', 1, 150, 300, 1, '', 0, 'on')");
        $report->execute([1, self::OWNER, 'Mine <b>', 'team@example.test']);
        $report->execute([2, self::OTHER, 'Theirs', 'other@example.test']);
        $report->execute([3, self::OWNER, 'No recipients', '']);
        $this->database->exec("INSERT INTO reports_items (report_id, item_type, tree_id, branch_id, tree_cascade, graph_name_regexp, site_id, host_template_id, host_id, graph_template_id, local_graph_id, timespan, align, item_text, font_size, sequence)
            VALUES (1, 2, 0, 0, '', '', -1, -1, -1, -1, 0, 7, 1, 'Weekly <note>', 10, 1)");
        $this->database->exec("INSERT INTO graph_tree (id, enabled, name, sequence) VALUES (5, 'on', 'Open tree', 1), (6, 'on', 'Closed tree', 2)");
        $this->database->exec("INSERT INTO graph_tree_items (id, graph_tree_id, parent, title, host_id, local_graph_id, position) VALUES (7, 5, 0, 'Open branch', 0, 0, 1), (8, 6, 0, 'Closed branch', 0, 0, 1)");
        $this->database->exec("INSERT INTO host (id, description, hostname, deleted, disabled) VALUES (10, 'visible host', '192.0.2.10', '', ''), (11, 'secret host', '192.0.2.11', '', '')");
        // Strict graph permissions: OWNER may see device 10 only, and every tree but 6.
        $this->database->exec('UPDATE user_auth SET policy_hosts = 2, policy_trees = 1, policy_graphs = 2, policy_graph_templates = 1 WHERE id = 42');
        $this->database->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (42, 6, 2), (42, 10, 3)');
        $this->dsn = preg_replace('/;dbname=[^;]*/', '', $dsn) . ';dbname=' . $this->schema;
    }

    protected function tearDown(): void
    {
        if ($this->database !== null && $this->schema !== '') {
            $this->database->exec('DROP DATABASE `' . $this->schema . '`');
        }
        if ($this->directory !== '') {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                if ($file->isDir() && !$file->isLink()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($this->directory);
        }
    }

    public function testSendNowMailsOnlyTheActorsOwnReportAndReportsEachOutcome(): void
    {
        $answer = $this->worker('user', self::OWNER, ['operation' => 'send', 'reports' => [1, 2, 3]]);
        self::assertSame([
            ['report' => 1, 'sent' => true, 'message' => "Report 'Mine <b>' Sent Successfully"],
            ['report' => 2, 'sent' => false, 'message' => 'denied'],
            ['report' => 3, 'sent' => false, 'message' => "Unable to send Report 'No recipients'.  Please set destination Email addresses"],
        ], $answer['results']);
        $mail = glob($this->directory . '/mail/*.eml');
        self::assertIsArray($mail);
        self::assertCount(1, $mail);
        $message = (string) file_get_contents($mail[0]);
        self::assertStringContainsString('team@example.test', $message);
        self::assertStringNotContainsString('other@example.test', $message);
        self::assertSame(1, preg_match('~Content-Type: text/html; charset=UTF-8\nContent-Transfer-Encoding: base64\n\n([A-Za-z0-9+/=\n]+)~', $message, $html));
        self::assertStringContainsString('Weekly &lt;note&gt;', base64_decode($html[1]));
        self::assertNotSame('0', $this->database->query('SELECT lastsent FROM reports WHERE id = 1')->fetchColumn());

        // An administrator may send only reports it owns, as reports_send() did.
        $this->database->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (42, 21)');
        $admin = $this->worker('admin', self::OWNER, ['operation' => 'send', 'reports' => [2]]);
        self::assertSame([['report' => 2, 'sent' => false, 'message' => 'not-owner']], $admin['results']);
        self::assertCount(1, (array) glob($this->directory . '/mail/*.eml'));
    }

    public function testARefusedMessageIsReportedAsNotSent(): void
    {
        self::assertTrue(touch($this->directory . '/mail/refuse'));
        $answer = $this->worker('user', self::OWNER, ['operation' => 'send', 'reports' => [1]]);
        self::assertFalse($answer['results'][0]['sent']);
        self::assertStringStartsWith("Problems sending Report 'Mine <b>'", $answer['results'][0]['message']);
        self::assertSame([], glob($this->directory . '/mail/*.eml'));
        self::assertSame('0', (string) $this->database->query('SELECT lastsent FROM reports WHERE id = 1')->fetchColumn());
    }

    public function testPreviewAndEventsAreLimitedToManageableReports(): void
    {
        $preview = $this->worker('user', self::OWNER, ['operation' => 'preview', 'reports' => [1]]);
        self::assertStringContainsString('Weekly &lt;note&gt;', $preview['html']);
        self::assertSame(['status' => 'ok', 'actor' => self::OWNER, 'outcome' => 'denied'], $this->worker('user', self::OWNER, ['operation' => 'preview', 'reports' => [2]]));
        $events = $this->worker('user', self::OWNER, ['operation' => 'events', 'reports' => [1]])['events'];
        self::assertCount(14, $events);
        self::assertSame(['status' => 'ok', 'actor' => self::OWNER, 'outcome' => 'denied'], $this->worker('user', self::OWNER, ['operation' => 'events', 'reports' => [2]]));
    }

    public function testChoicesAndChecksFollowTheActorsPermissions(): void
    {
        $choices = $this->worker('user', self::OWNER, ['operation' => 'choices', 'filters' => ['tree_id' => 6, 'host_id' => 11, 'graph_template_id' => -1, 'local_graph_id' => 0]]);
        self::assertArrayHasKey(5, $choices['trees']);
        self::assertArrayNotHasKey(6, $choices['trees']);
        // A tree the actor may not see lists no branches, and a denied device shows only its id.
        self::assertSame([], $choices['branches']);
        self::assertSame(['host_id' => '#11', 'graph_template_id' => 'Any', 'local_graph_id' => 'None'], $choices['labels']);
        self::assertSame('visible host', $this->worker('user', self::OWNER, ['operation' => 'choices', 'filters' => ['tree_id' => 5, 'host_id' => 10]])['labels']['host_id']);

        $check = fn(array $ids): array => $this->worker('user', self::OWNER, ['operation' => 'check', 'filters' => $ids])['rejected'];
        self::assertSame([], $check(['tree_id' => 5, 'branch_id' => 7, 'host_id' => 10, 'site_id' => -1, 'graph_template_id' => -1, 'local_graph_id' => 0]));
        self::assertSame(['tree_id', 'host_id'], $check(['tree_id' => 6, 'host_id' => 11]));
        self::assertSame(['branch_id'], $check(['tree_id' => 5, 'branch_id' => 8]));
        self::assertSame(['host_id', 'local_graph_id'], $check(['host_id' => 999, 'local_graph_id' => 999]));

        // The Items tab hides the same stored ids: a closed tree and its branch, a denied
        // device, a denied graph template and a graph outside the default-deny graph policy.
        $this->database->exec("INSERT INTO graph_templates (id, hash, name) VALUES (20, 'a0000000000000000000000000000020', 'Closed template'), (21, 'a0000000000000000000000000000021', 'Open template')");
        // Graph method 2 allows a graph that is allowed itself, or whose device and template both are:
        // graph 30 uses the denied template. Legacy also shows a template or device that has a visible
        // graph, so graph 31 uses the open template.
        $this->database->exec('INSERT INTO graph_local (id, graph_template_id, host_id) VALUES (30, 20, 10), (31, 21, 10)');
        $this->database->exec("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (30, 20, 'Closed graph', 'Closed graph'), (31, 21, 'Open graph', 'Open graph')");
        // Templates are default-allow with 20 as the exception; graphs are default-deny with 31 as the exception.
        $this->database->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (42, 20, 4), (42, 31, 1)');
        $item = $this->database->prepare("INSERT INTO reports_items (report_id, item_type, tree_id, branch_id, tree_cascade, graph_name_regexp, site_id, host_template_id, host_id, graph_template_id, local_graph_id, timespan, align, item_text, font_size, sequence)
            VALUES (1, ?, ?, ?, '', '', -1, -1, ?, ?, ?, 7, 1, '', 10, 2)");
        $ids = [];
        foreach ([[3, 6, 8, -1, -1, 0], [3, 5, 7, -1, -1, 0], [5, 0, 0, 11, -1, 0], [5, 0, 0, 10, -1, 0],
            [5, 0, 0, 10, 20, 0], [5, 0, 0, 10, 21, 0], [1, 0, 0, -1, -1, 30], [1, 0, 0, -1, -1, 31]] as $row) {
            self::assertTrue($item->execute($row));
            $ids[] = (int) $this->database->lastInsertId();
        }
        $hidden = $this->worker('user', self::OWNER, ['operation' => 'hidden', 'reports' => [1]])['items'];
        self::assertSame(['tree_id', 'branch_id'], $hidden[$ids[0]]);
        self::assertSame([], $hidden[$ids[1]]);
        self::assertSame(['host_id'], $hidden[$ids[2]]);
        self::assertSame([], $hidden[$ids[3]]);
        self::assertSame(['graph_template_id'], $hidden[$ids[4]]);
        self::assertSame([], $hidden[$ids[5]]);
        self::assertSame(['local_graph_id'], $hidden[$ids[6]]);
        self::assertSame([], $hidden[$ids[7]]);
        self::assertCount(9, $hidden);
        self::assertSame(['status' => 'ok', 'actor' => self::OWNER, 'outcome' => 'denied'], $this->worker('user', self::OWNER, ['operation' => 'hidden', 'reports' => [2]]));

        // Sites and the templates of enabled devices are the item form's lists; graph templates follow the actor's permissions.
        $this->database->exec("INSERT INTO sites (id, name) VALUES (3, 'Main site')");
        $this->database->exec("INSERT INTO host_template (id, hash, name) VALUES (4, 'b0000000000000000000000000000004', 'Linux'), (5, 'b0000000000000000000000000000005', 'Retired')");
        $this->database->exec('UPDATE host SET host_template_id = 4 WHERE id = 10');
        $this->database->exec("INSERT INTO host (id, description, hostname, host_template_id, deleted, disabled) VALUES (12, 'disabled host', '192.0.2.12', 5, '', 'on')");
        $listed = $this->worker('user', self::OWNER, ['operation' => 'choices', 'filters' => ['tree_id' => 5]]);
        self::assertSame([[3 => 'Main site'], [4 => 'Linux']], [$listed['sites'], $listed['device_templates']]);
        self::assertSame([], $check(['site_id' => 3, 'host_template_id' => 4, 'graph_template_id' => 21]));
        self::assertSame(['site_id', 'host_template_id', 'graph_template_id'], $check(['site_id' => 9, 'host_template_id' => 5, 'graph_template_id' => 20]));
    }

    public function testOptionsListOnlyWhatTheActorMaySee(): void
    {
        $this->database->exec("INSERT INTO graph_templates (id, hash, name) VALUES (20, 'a0000000000000000000000000000020', 'Closed template'), (21, 'a0000000000000000000000000000021', 'Open template')");
        $this->database->exec('INSERT INTO graph_local (id, graph_template_id, host_id) VALUES (30, 20, 10), (31, 21, 10), (32, 21, 11)');
        $this->database->exec("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (30, 20, 'Closed graph', 'Closed graph'), (31, 21, 'Open <graph>', 'Open <graph>'), (32, 21, 'Secret graph', 'Secret graph')");
        // Template 20 is denied; graphs are default-deny with 31 as the exception.
        $this->database->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (42, 20, 4), (42, 31, 1)');
        $this->database->exec("UPDATE host SET site_id = 3 WHERE id = 10");
        $options = fn(string $kind, string $term = '', array $filters = []): array => $this->worker('user', self::OWNER, ['operation' => 'options', 'kind' => $kind, 'term' => $term, 'filters' => $filters])['options'];
        $any = [['id' => -1, 'label' => 'Any'], ['id' => 0, 'label' => 'None']];
        self::assertSame([...$any, ['id' => 10, 'label' => 'visible host']], $options('hosts'));
        self::assertSame([['id' => 10, 'label' => 'visible host']], $options('hosts', 'visible'));
        // Only positive filters narrow the list.
        self::assertSame($any, $options('hosts', '', ['site_id' => 4, 'host_template_id' => -1]));
        self::assertSame([...$any, ['id' => 10, 'label' => 'visible host']], $options('hosts', '', ['site_id' => 3]));
        // The helpers HTML-escape labels for jQuery UI; the page gets the plain text.
        self::assertSame([['id' => 31, 'label' => 'Open <graph>']], $options('graphs'));
        self::assertSame([['id' => 31, 'label' => 'Open <graph>']], $options('graphs', '', ['host_id' => 10, 'graph_template_id' => 21]));
        self::assertSame([], $options('graphs', '', ['host_id' => 10, 'graph_template_id' => 20]));
        self::assertSame([...$any, ['id' => 21, 'label' => 'Open template']], $options('graph-templates'));
        self::assertSame($any, $options('graph-templates', '', ['host_id' => 11]));
        self::assertSame([['id' => 7, 'label' => 'Branch: Open branch']], $options('branches', '', ['tree_id' => 5]));
        self::assertSame([], $options('branches', '', ['tree_id' => 6]));
        // Without a tree, every allowed tree's branches, as legacy listed them. Under
        // per-device permissions get_allowed_branches('') builds invalid SQL.
        self::assertSame([['id' => 7, 'label' => 'Branch: Open branch']], $options('branches'));
    }

    public function testACommandOutsideTheRuntimeContractIsRefusedAfterAuthorization(): void
    {
        // The same actor and session pass the handoff on both pages, so a refusal below is the runtime's.
        $this->database->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (42, 21)');
        foreach (['user', 'admin'] as $scope) {
            self::assertCount(14, $this->worker($scope, self::OWNER, ['operation' => 'events', 'reports' => [1]])['events'], $scope);
        }
        foreach ([['operation' => 'send', 'reports' => [0]], ['operation' => 'preview', 'reports' => [1, 3]], ['operation' => 'options', 'kind' => 'trees'],
            ['operation' => 'options', 'kind' => 'hosts', 'filters' => ['branch_id' => 7]], ['operation' => 'choices', 'filters' => ['site_id' => 1]]] as $command) {
            foreach (['user', 'admin'] as $scope) {
                [$status, $output] = $this->run_($scope, self::OWNER, $command);
                self::assertSame([1, '{"status":"failed"}'], [$status, $output], $scope . ' ' . json_encode($command));
            }
        }
        self::assertSame([], glob($this->directory . '/mail/*.eml'));
        self::assertSame('0', (string) $this->database->query('SELECT lastsent FROM reports WHERE id = 1')->fetchColumn());
    }

    /**
     * A native page stores the permission key it saw. Once an administrator
     * changes the account, auth.php prints a reload marker and exits unless the
     * caller refreshes the cached grants in place; a worker cannot reload.
     */
    public function testWorkersRefreshPermissionsAnAdministratorChanged(): void
    {
        $this->database->exec('UPDATE user_auth SET reset_perms = 2 WHERE id = 42');
        $stale = ['sess_user_perms_key' => 1, 'sess_user_realms' => [22 => 22, 21 => 21]];
        $events = $this->worker('user', self::OWNER, ['operation' => 'events', 'reports' => [1]], $stale);
        self::assertCount(14, $events['events']);
        // The refreshed grants decide: the stale cached realm 21 does not admit the admin page.
        [$status, $output] = $this->run_('admin', self::OWNER, ['operation' => 'events', 'reports' => [1]], $stale);
        self::assertSame([1, '{"status":"failed"}'], [$status, $output]);
        $this->database->exec('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 22');
        [$status, $output] = $this->run_('user', self::OWNER, ['operation' => 'events', 'reports' => [1]], $stale);
        self::assertSame([1, '{"status":"failed"}'], [$status, $output]);
    }

    public function testTheHandoffRefusesAnActorWithoutTheRealmOrSession(): void
    {
        $this->database->exec('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 22');
        [$status, $output] = $this->run_('user', self::OWNER, ['operation' => 'send', 'reports' => [1]]);
        self::assertSame([1, '{"status":"failed"}'], [$status, $output]);
        [$status, $output] = $this->run_('admin', self::OWNER, ['operation' => 'send', 'reports' => [1]]);
        self::assertSame([1, '{"status":"failed"}'], [$status, $output]);
        self::assertSame([], glob($this->directory . '/mail/*.eml'));
    }

    /**
     * @param array<string, mixed> $command
     * @param array<string, mixed> $session values a native page left in the session
     * @return array<string, mixed>
     */
    private function worker(string $scope, int $actor, array $command, array $session = []): array
    {
        [$status, $output, $error] = $this->run_($scope, $actor, $command, $session);
        self::assertSame(0, $status, $error . $output);
        self::assertSame('', $error);
        $answer = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['ok', $actor], [$answer['status'], $answer['actor']]);
        self::assertStringNotContainsString($this->credential, $output);

        return $answer;
    }

    /**
     * @param array<string, mixed> $command
     * @param array<string, mixed> $values values a native page left in the session
     * @return array{int, string, string}
     */
    private function run_(string $scope, int $actor, array $command, array $values = []): array
    {
        $environment = ['KADUPUL_BROWSER_DENIAL_WORKER_DSN' => $this->dsn, 'KADUPUL_REPORT_TEST_SCHEMA' => $this->schema, 'KADUPUL_REPORT_MAIL_SPOOL' => $this->directory . '/mail'];
        $seed = new Process(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/browser-realm-denial-session.php'],
            null,
            $environment,
            json_encode(['root' => $this->directory, 'actor' => $actor, 'credential' => $this->credential, 'database' => false], JSON_THROW_ON_ERROR)
        );
        $seed->mustRun();
        $session = json_decode($seed->getOutput(), true, 8, JSON_THROW_ON_ERROR)['session_id'];
        if ($values !== []) {
            $write = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', '-r', 'session_save_path($argv[1]); session_name("BrowserRealmDenialFixture"); session_id($argv[2]); session_start();'
                . ' $_SESSION = json_decode($argv[3], true) + $_SESSION; session_write_close();', $this->directory . '/sessions', $session, json_encode($values, JSON_THROW_ON_ERROR)]);
            $write->mustRun();
        }
        $page = $scope === 'admin' ? 'reports_admin.php' : 'reports_user.php';
        $packet = ['actor' => $actor, 'credential' => $this->credential, 'session_id' => $session, 'session_path' => $this->directory . '/sessions',
            'page_path' => '/fixture/' . $page, 'server' => ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'],
            'cookies' => ['BrowserRealmDenialFixture' => $session], 'query' => []]
            + $command + ['reports' => [], 'kind' => '', 'term' => '', 'filters' => []];
        $worker = 'bin/legacy-report-' . $scope . '.php';
        $options = ['-d', 'auto_prepend_file='];
        $scenario = hash('sha256', json_encode([$worker, $packet], JSON_THROW_ON_ERROR));
        $measured = CodeCoverage::instance()->isActive();
        if ($measured) {
            if (!is_dir($this->directory . '/coverage')) {
                self::assertTrue(mkdir($this->directory . '/coverage', 0700));
            }
            $options = ['-d', 'extension=pcov.so', '-d', 'pcov.enabled=1', '-d', 'pcov.directory=/',
                '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'auto_prepend_file=' . dirname(__DIR__) . '/Fixtures/report-worker-coverage.php'];
            if (self::$childPcovLoaded === null) {
                $probe = new Process([PHP_BINARY, '-r', 'exit(extension_loaded("pcov") ? 0 : 1);'], timeout: 5);
                $probe->run();
                self::assertContains($probe->getExitCode(), [0, 1]);
                self::$childPcovLoaded = $probe->isSuccessful();
            }
            if (self::$childPcovLoaded) {
                array_splice($options, 0, 2);
            }
            $environment += ['KADUPUL_REPORT_COVERAGE_FIXTURE' => $this->directory, 'KADUPUL_REPORT_COVERAGE_SCENARIO' => $scenario];
        }
        $child = new Process([PHP_BINARY, ...$options, $this->directory . '/' . $worker], null, $environment, json_encode($packet, JSON_THROW_ON_ERROR), 60);
        $child->run();
        if ($measured) {
            $this->importCoverage($worker, $scenario);
        }

        return [(int) $child->getExitCode(), $child->getOutput(), $child->getErrorOutput()];
    }

    private function importCoverage(string $worker, string $scenario): void
    {
        require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';
        require_once __DIR__ . '/ReportWorkerCoverageRegistration.php';
        $root = dirname(__DIR__, 2);
        $reports = glob($this->directory . '/coverage/*.coverage');
        self::assertIsArray($reports);
        self::assertCount(1, $reports);
        $r = ReportWorkerCoverageRegistration::class;
        $coverage = \NativeChildCoverageEvidence::load($reports[0], $root, $r::PRODUCER, $scenario, $r::SOURCES, $r::MARKERS, [$worker]);
        if (!self::$coverageRejectionsVerified) {
            self::assertSame(count($r::SOURCES) + count($r::MARKERS) + 10, \NativeChildCoverageEvidence::verifyRejections(
                $reports[0],
                $root,
                $r::PRODUCER,
                $scenario,
                $r::SOURCES,
                $r::MARKERS,
                [$worker],
                'include/auth.php'
            ));
            self::$coverageRejectionsVerified = true;
        }
        CodeCoverage::instance()->codeCoverage()->merge($coverage);
        self::assertTrue(unlink($reports[0] . '.json'));
        self::assertTrue(unlink($reports[0]));
    }
}
