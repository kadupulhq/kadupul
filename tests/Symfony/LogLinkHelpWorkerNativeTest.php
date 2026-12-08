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
 * Runs the unchanged bin/legacy-{log-view,log-purge,help-error,external-link}.php
 * workers through the real legacy-console-handoff.php, include/auth.php,
 * lib/clog_webapi.php and their runtimes, against cacti.sql in MySQL or
 * MariaDB and a real native session. Log files and content files live in a
 * task-owned installation copy.
 */
final class LogLinkHelpWorkerNativeTest extends TestCase
{
    private const int ACTOR = 42;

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
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for the native log, link and help workers.');
        }
        $root = dirname(__DIR__, 2);
        $this->database = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'log_link_help_' . bin2hex(random_bytes(8));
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
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/log-link-help-worker-' . bin2hex(random_bytes(10));
        foreach (['', '/bin', '/include', '/include/content', '/sessions', '/log'] as $folder) {
            self::assertTrue(mkdir($this->directory . $folder, 0700));
        }
        foreach (['legacy-log-view.php', 'legacy-log-purge.php', 'legacy-help-error.php', 'legacy-external-link.php', 'legacy-console-handoff.php'] as $worker) {
            self::assertTrue(copy($root . '/bin/' . $worker, $this->directory . '/bin/' . $worker));
        }
        // The real include/ tree; include/config.php is the fixture and
        // include/content holds this test's content files. global.php and
        // auth.php are copies because they locate the installation by __DIR__.
        foreach ((array) scandir($root . '/include') as $entry) {
            if (!is_string($entry) || in_array($entry, ['.', '..', 'config.php', 'config.php.dist', 'content'], true)) {
                continue;
            }
            $from = $root . '/include/' . $entry;
            $to = $this->directory . '/include/' . $entry;
            self::assertTrue(in_array($entry, ['global.php', 'auth.php'], true) ? copy($from, $to) : symlink($from, $to), $entry);
        }
        self::assertTrue(copy($root . '/tests/Fixtures/log-link-help-runtime-config.php', $this->directory . '/include/config.php'));
        foreach (['lib', 'locales', 'src', 'formats', 'images', 'resource', 'plugins'] as $link) {
            if (file_exists($root . '/' . $link)) {
                self::assertTrue(symlink($root . '/' . $link, $this->directory . '/' . $link));
            }
        }
        self::assertNotFalse(file_put_contents($this->directory . '/log/cacti.log', "2026-12-01 10:00:00 - SYSTEM STATS: secret-host polled\n2026-12-01 10:00:01 - POLLER: Poller[1] ERROR: Device[7] <b>failed</b>\n"));
        $this->credential = hash('sha256', 'local-log-fixture-password-hash');
        $this->database->exec("INSERT INTO user_auth (id, username, password, enabled, realm, must_change_password, password_change) VALUES (42, 'operator', 'local-log-fixture-password-hash', 'on', 0, '', 'on')");
        $settings = $this->database->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
        foreach (['auth_method' => '1', 'guest_user' => '0', 'path_cactilog' => $this->directory . '/log/cacti.log', 'path_stderrlog' => '',
            'log_destination' => '1', 'log_verbosity' => '2', 'i18n_language_support' => '0', 'poller_interval' => '300',
            'num_rows_log' => '500', 'max_display_rows' => '1000', 'log_refresh_interval' => '60', 'clog_exclude' => '/secret/',
            'auth_cache_enabled' => ''] as $name => $value) {
            self::assertTrue($settings->execute([$name, $value]));
        }
        $this->database->exec("INSERT INTO version (cacti) VALUES ('" . trim((string) file_get_contents($root . '/include/cacti_version')) . "')");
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

    public function testTheLogViewerAppliesEachRealmAndTheExclusionToViewersOnly(): void
    {
        $this->grant(18);
        $view = fn(bool $administrator, array $filters = []): array => $this->worker('log-view', ['page_path' => '/fixture/about.php', 'administrator' => $administrator, 'filters' => $filters, 'clear' => false]);
        $administrator = $view(true, ['reverse' => '2']);
        self::assertSame('admin', $administrator['scope']);
        self::assertSame(['clogStats', 'clogError'], array_column($administrator['rows'], 0));
        // The line is escaped before clog_regex_parser() links the device.
        self::assertStringContainsString('&lt;b&gt;failed&lt;/b&gt;', $administrator['rows'][1][1]);
        self::assertStringContainsString('host.php?action=edit&amp;id=7', $administrator['rows'][1][1]);
        self::assertContains('cacti.log', $administrator['files']);
        self::assertSame(['filename' => 'cacti.log', 'reverse' => 2], array_intersect_key($administrator['filters'], ['filename' => 1, 'reverse' => 1]));

        // A name that is not a Kadupul log falls back to the configured log.
        self::assertSame('cacti.log', $view(true, ['filename' => 'passwd'])['filters']['filename']);
        // A valid search reaches tail_file() and returns as typed.
        $searched = $view(true, ['rfilter' => 'Device\[7\]']);
        self::assertSame([null, 'Device\[7\]'], [$searched['regex_error'], $searched['filters']['rfilter']]);
        self::assertSame(['clogError'], array_column($searched['rows'], 0));
        // An invalid one is reported and not applied.
        $invalid = $view(true, ['rfilter' => '(unclosed']);
        self::assertIsString($invalid['regex_error']);
        self::assertCount(2, $invalid['rows']);

        // Log Viewing alone: the exclusion applies, and the administrator view is refused.
        $this->grant(19);
        $viewer = $view(false);
        self::assertSame('filtered', $viewer['scope']);
        self::assertSame(['clogError'], array_column($viewer['rows'], 0));
        self::assertSame([1, '{"status":"failed"}'], array_slice($this->run_('log-view', ['page_path' => '/fixture/about.php', 'administrator' => true, 'filters' => [], 'clear' => false]), 0, 2));

        $this->grant();
        self::assertSame([1, '{"status":"failed"}'], array_slice($this->run_('log-view', ['page_path' => '/fixture/about.php', 'administrator' => false, 'filters' => [], 'clear' => false]), 0, 2));
    }

    public function testOnlyLogAdministrationPurgesAndOnlyTheNamedLog(): void
    {
        $archive = $this->directory . '/log/cacti.log-20261201';
        self::assertNotFalse(file_put_contents($archive, "archived\n"));
        $purge = fn(string $filename): array => $this->run_('log-purge', ['page_path' => '/fixture/about.php', 'filename' => $filename]);

        $this->grant(19);
        self::assertSame([1, '{"status":"failed"}'], array_slice($purge('cacti.log-20261201'), 0, 2));
        self::assertFileExists($archive);

        $this->grant(18);
        // The handoff refuses a path before the runtime runs.
        self::assertSame([1, '{"status":"failed"}'], array_slice($purge('../log/cacti.log-20261201'), 0, 2));
        self::assertSame('clog_invalid', $this->worker('log-purge', ['page_path' => '/fixture/about.php', 'filename' => 'passwd'])['outcome']);
        self::assertSame('clog_missing', $this->worker('log-purge', ['page_path' => '/fixture/about.php', 'filename' => 'cacti.log-20250101'])['outcome']);
        self::assertFileExists($archive);
        self::assertSame('clog_remove', $this->worker('log-purge', ['page_path' => '/fixture/about.php', 'filename' => 'cacti.log-20261201'])['outcome']);
        self::assertFileDoesNotExist($archive);
        self::assertSame('clog_purged', $this->worker('log-purge', ['page_path' => '/fixture/about.php', 'filename' => 'cacti.log'])['outcome']);
        $log = (string) file_get_contents($this->directory . '/log/cacti.log');
        self::assertStringNotContainsString('secret-host', $log);
        self::assertStringContainsString('Log Cleared from Web Management Interface', $log);
    }

    public function testExternalLinkContentRunsOnlyForItsRealmAndBelowIncludeContent(): void
    {
        self::assertNotFalse(file_put_contents($this->directory . '/include/content/page.php', '<?php print "in:" . $config["url_path"]; ob_start(); print " nested";'));
        $this->database->exec("INSERT INTO external_links (id, sortorder, title, contentfile, style, extendedstyle, enabled, refresh) VALUES (7, 1, 'Status', 'page.php', 'CONSOLE', '', 'on', 0), (8, 2, 'Gone', 'absent.php', 'CONSOLE', '', 'on', 0)");
        $link = fn(int $id): array => $this->run_('external-link', ['page_path' => '/fixture/about.php', 'link_id' => $id]);

        self::assertSame([1, '{"status":"failed"}'], array_slice($link(7), 0, 2));
        $this->grant(10007, 10008, 10009);
        // The content file reads the worker's $config, and a buffer it left open is kept.
        self::assertSame(['found' => true, 'html' => 'in:/fixture/ nested'], array_intersect_key($this->worker('external-link', ['page_path' => '/fixture/about.php', 'link_id' => 7]), ['found' => 1, 'html' => 1]));
        self::assertSame(['found' => false, 'html' => ''], array_intersect_key($this->worker('external-link', ['page_path' => '/fixture/about.php', 'link_id' => 8]), ['found' => 1, 'html' => 1]));
        // A link removed after its realm was granted fails in the runtime.
        self::assertSame([1, '{"status":"failed"}'], array_slice($link(9), 0, 2));
        // ID 0 fails the handoff's command check even with realm 10000 granted.
        $this->grant(10000, 10007);
        self::assertSame([1, '{"status":"failed"}'], array_slice($link(0), 0, 2));
        self::assertTrue($this->worker('external-link', ['page_path' => '/fixture/about.php', 'link_id' => 7])['found']);
    }

    public function testAHelpErrorIsLoggedOnceInTheSessionsWindow(): void
    {
        self::assertTrue(touch($this->directory . '/host.php'));
        // Both mail claims are already held, so no administrator mail is sent here.
        $this->database->exec("INSERT INTO settings (name, value) VALUES ('debounce_page_error_user_42', UNIX_TIMESTAMP()), ('debounce_page_error_host.php', UNIX_TIMESTAMP())");
        $session = $this->session();
        $report = ['page_path' => '/fixture/help.php', 'report_page' => 'host.php?x=<b>', 'report_status' => 500];
        self::assertTrue($this->worker('help-error', $report, $session)['reported']);
        self::assertFalse($this->worker('help-error', $report, $session)['reported']);
        $log = (string) file_get_contents($this->directory . '/log/cacti.log');
        self::assertSame(1, substr_count($log, 'WARNING: Kadupul Page:host.php?x=<b> for User:operator Generated a Fatal Error:500'));
        self::assertSame([1, '{"status":"failed"}'], array_slice($this->run_('help-error', ['report_status' => '500'] + $report), 0, 2));
    }

    private function grant(int ...$realms): void
    {
        $this->database->exec('DELETE FROM user_auth_realm WHERE user_id = 42');
        $insert = $this->database->prepare('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (42, ?)');
        foreach ($realms as $realm) {
            self::assertTrue($insert->execute([$realm]));
        }
    }

    private function session(): string
    {
        $seed = new Process(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/browser-realm-denial-session.php'],
            null,
            ['KADUPUL_BROWSER_DENIAL_WORKER_DSN' => $this->dsn],
            json_encode(['root' => $this->directory, 'actor' => self::ACTOR, 'credential' => $this->credential, 'database' => false], JSON_THROW_ON_ERROR)
        );
        $seed->mustRun();

        return json_decode($seed->getOutput(), true, 8, JSON_THROW_ON_ERROR)['session_id'];
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function worker(string $worker, array $command, ?string $session = null): array
    {
        [$status, $output, $error] = $this->run_($worker, $command, $session);
        self::assertSame(0, $status, $error . $output);
        self::assertSame('', $error);
        $answer = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['ok', self::ACTOR], [$answer['status'], $answer['actor']]);
        self::assertStringNotContainsString($this->credential, $output);

        return $answer;
    }

    /**
     * @param array<string, mixed> $command
     * @return array{int, string, string}
     */
    private function run_(string $worker, array $command, ?string $session = null): array
    {
        $session ??= $this->session();
        $environment = ['KADUPUL_LOG_LINK_HELP_TEST_SCHEMA' => $this->schema];
        $packet = ['actor' => self::ACTOR, 'credential' => $this->credential, 'session_id' => $session, 'session_path' => $this->directory . '/sessions',
            'server' => ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'], 'cookies' => ['BrowserRealmDenialFixture' => $session], 'query' => []] + $command;
        $script = 'bin/legacy-' . $worker . '.php';
        $options = ['-d', 'auto_prepend_file='];
        $scenario = hash('sha256', json_encode([$script, $packet], JSON_THROW_ON_ERROR));
        $measured = CodeCoverage::instance()->isActive();
        if ($measured) {
            if (!is_dir($this->directory . '/coverage')) {
                self::assertTrue(mkdir($this->directory . '/coverage', 0700));
            }
            $options = ['-d', 'extension=pcov.so', '-d', 'pcov.enabled=1', '-d', 'pcov.directory=/',
                '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'auto_prepend_file=' . dirname(__DIR__) . '/Fixtures/log-link-help-worker-coverage.php'];
            if (self::$childPcovLoaded === null) {
                $probe = new Process([PHP_BINARY, '-r', 'exit(extension_loaded("pcov") ? 0 : 1);'], timeout: 5);
                $probe->run();
                self::assertContains($probe->getExitCode(), [0, 1]);
                self::$childPcovLoaded = $probe->isSuccessful();
            }
            if (self::$childPcovLoaded) {
                array_splice($options, 0, 2);
            }
            $environment += ['KADUPUL_LOG_LINK_HELP_COVERAGE_FIXTURE' => $this->directory, 'KADUPUL_LOG_LINK_HELP_COVERAGE_SCENARIO' => $scenario];
        }
        $child = new Process([PHP_BINARY, ...$options, $this->directory . '/' . $script], null, $environment, json_encode($packet, JSON_THROW_ON_ERROR), 60);
        $child->run();
        if ($measured) {
            $this->importCoverage($script, $scenario);
        }

        return [(int) $child->getExitCode(), $child->getOutput(), $child->getErrorOutput()];
    }

    private function importCoverage(string $worker, string $scenario): void
    {
        require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';
        require_once __DIR__ . '/LogLinkHelpWorkerCoverageRegistration.php';
        $root = dirname(__DIR__, 2);
        $reports = glob($this->directory . '/coverage/*.coverage');
        self::assertIsArray($reports);
        self::assertCount(1, $reports);
        $r = LogLinkHelpWorkerCoverageRegistration::class;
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
