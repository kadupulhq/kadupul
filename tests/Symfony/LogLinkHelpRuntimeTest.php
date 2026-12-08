<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Navigation\Infrastructure\Legacy\ExternalLinkContentRuntime;
use Kadupul\Platform\Infrastructure\Legacy\HelpErrorRuntime;
use Kadupul\Platform\Infrastructure\Legacy\LogPurgeRuntime;
use Kadupul\Platform\Infrastructure\Legacy\LogViewRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The worker side of the log, link and help pages against the production
 * lib/ helpers. Only the database, realm and mail boundaries are replaced, so
 * each test runs alone: lib/ declares global functions.
 */
final class LogLinkHelpRuntimeTest extends TestCase
{
    private string $root;
    private string $directory;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->directory = sys_get_temp_dir() . '/kadupul-runtime-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/log', 0700, true);
    }

    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            if (is_link($path) || is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                foreach (scandir($path) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        $remove($path . '/' . $entry);
                    }
                }
                rmdir($path);
            }
        };
        $remove($this->directory);
    }

    /** @param list<int> $realms @param array<string, string> $options */
    private function boot(array $realms, array $options = [], ?array $link = null): void
    {
        require_once $this->root . '/include/global_constants.php';
        $GLOBALS['runtime_fixture'] = ['realms' => $realms, 'link' => $link, 'mail' => [], 'claims' => [], 'set' => []];
        eval(<<<'PHP'
            function is_realm_allowed($realm, $reset = false)
            {
                return in_array($realm, $GLOBALS['runtime_fixture']['realms'], true);
            }

            function db_fetch_row_prepared($sql, $params = [], $log = true)
            {
                return $GLOBALS['runtime_fixture']['link'] ?? [];
            }

            function db_fetch_cell_prepared($sql, $params = [], $column = '', $log = true)
            {
                return str_contains($sql, 'username') ? 'operator' : '';
            }

            function db_fetch_assoc_prepared($sql, $params = [], $log = true)
            {
                return [];
            }

            function db_fetch_assoc($sql, $log = true)
            {
                return [];
            }

            function db_fetch_cell($sql, $column = '', $log = true)
            {
                return '';
            }

            function db_execute_prepared($sql, $params = [], $log = true)
            {
                return true;
            }

            function api_plugin_is_enabled($plugin)
            {
                return false;
            }

            function api_plugin_hook_function($name, $data = '')
            {
                return $data;
            }

            function debounce_claim_notification($key, $window = 7200)
            {
                $GLOBALS['runtime_fixture']['claims'][] = $key;
                return !in_array($key, array_slice($GLOBALS['runtime_fixture']['claims'], 0, -1), true);
            }

            function admin_email($subject, $message)
            {
                $GLOBALS['runtime_fixture']['mail'][] = [$subject, $message];
            }

            function read_config_option($name, $force = false)
            {
                return $GLOBALS['config']['config_options_array'][$name] ?? '';
            }

            function set_config_option($name, $value, $remote = false)
            {
                $GLOBALS['runtime_fixture']['set'][$name] = $value;
                $GLOBALS['config']['config_options_array'][$name] = $value;
                return true;
            }

            function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '')
            {
                file_put_contents($GLOBALS['config']['config_options_array']['path_cactilog'], date('Y-m-d H:i:s') . ' - ' . $environ . ' ' . $string . "\n", FILE_APPEND);
                return true;
            }

            function get_username($user_id)
            {
                return 'operator';
            }

            function raise_message($message_id, $message = '', $message_level = 0)
            {
                // A test can stand for a purge that raised no outcome.
                if (!($GLOBALS['runtime_fixture']['silent'] ?? false)) {
                    $_SESSION['sess_messages'][$message_id] = $message_id;
                }
            }

            function force_session_data()
            {
            }

            function __(...$arguments)
            {
                return sprintf(...$arguments);
            }

            function __esc(...$arguments)
            {
                return htmlspecialchars(sprintf(...$arguments));
            }
            PHP);
        $GLOBALS['config'] = [
            'base_path' => $this->directory, 'url_path' => '/kadupul/', 'is_web' => false, 'poller_id' => 1,
            'config_options_array' => $options + [
                'path_cactilog' => $this->directory . '/log/cacti.log', 'path_stderrlog' => '', 'log_verbosity' => '2',
                'num_rows_log' => '500', 'max_display_rows' => '1000', 'log_refresh_interval' => '60', 'clog_exclude' => '',
                'selective_debug' => '', 'selective_plugin_debug' => '', 'log_destination' => '1',
            ],
        ];
        $_SESSION = ['sess_user_id' => 42];
        // The production helpers the runtimes call; their database and session
        // neighbours above are replaced.
        require_once $this->root . '/tests/Helpers/PhpSource.php';
        foreach (['lib/functions.php' => ['tail_file', 'determine_display_log_entry', 'cacti_path_is_within', 'cacti_normalize_windows_path', 'cacti_sizeof', 'get_current_page', 'check_changed', 'kill_session_var', 'is_base64_encoded'],
            'lib/html.php' => ['html_escape', 'html_escape_charset']] as $file => $functions) {
            $source = file_get_contents($this->root . '/' . $file);
            self::assertIsString($source);
            foreach ($functions as $function) {
                eval(test_php_function_source($source, $function));
            }
        }
        require_once $this->root . '/lib/html_utility.php';
    }

    /** @return iterable<string, array{string, bool}> */
    public static function contentFiles(): iterable
    {
        yield 'file in the directory' => ['page.php', true];
        yield 'nested file' => ['nested/page.php', true];
        yield 'sibling directory' => ['../content2/page.php', false];
        yield 'traversal' => ['../../secret.php', false];
        yield 'absolute path' => ['/etc/hosts', false];
        yield 'symlink outside' => ['outside.php', false];
        yield 'missing' => ['absent.php', false];
    }

    #[DataProvider('contentFiles')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExternalLinkContentStaysBelowTheContentDirectory(string $file, bool $found): void
    {
        foreach (['include/content/nested', 'include/content2'] as $path) {
            mkdir($this->directory . '/' . $path, 0700, true);
        }
        $page = '<?php print "in:" . $config["url_path"];';
        file_put_contents($this->directory . '/include/content/page.php', $page);
        file_put_contents($this->directory . '/include/content/nested/page.php', $page);
        file_put_contents($this->directory . '/include/content2/page.php', '<?php print "sibling";');
        file_put_contents($this->directory . '/secret.php', '<?php print "secret";');
        symlink($this->directory . '/secret.php', $this->directory . '/include/content/outside.php');
        $this->boot([10007], [], ['contentfile' => $file]);

        $result = (new ExternalLinkContentRuntime())->render(7, $this->directory, $GLOBALS['config']);
        self::assertSame($found ? ['found' => true, 'html' => 'in:/kadupul/'] : ['found' => false, 'html' => ''], $result);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExternalLinkContentRechecksTheLinkRealm(): void
    {
        mkdir($this->directory . '/include/content', 0700, true);
        file_put_contents($this->directory . '/include/content/page.php', '<?php print "content";');
        $this->boot([10008], [], ['contentfile' => 'page.php']);
        $this->expectExceptionMessage('External link access was revoked.');
        (new ExternalLinkContentRuntime())->render(7, $this->directory);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testARemovedExternalLinkIsReportedNotRendered(): void
    {
        mkdir($this->directory . '/include/content', 0700, true);
        file_put_contents($this->directory . '/include/content/page.php', '<?php print "content";');
        // The realm is still granted, but the link row is gone.
        $this->boot([10007]);
        $level = ob_get_level();
        $this->expectExceptionMessage('External link was removed.');
        try {
            (new ExternalLinkContentRuntime())->render(7, $this->directory);
        } finally {
            self::assertSame($level, ob_get_level());
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBuffersTheContentLeftOpenAreFoldedIntoItsHtml(): void
    {
        mkdir($this->directory . '/include/content', 0700, true);
        file_put_contents($this->directory . '/include/content/page.php', '<?php print "outer "; ob_start(); print "inner "; ob_start(); print "innermost";');
        $this->boot([10007], [], ['contentfile' => 'page.php']);
        $level = ob_get_level();
        self::assertSame(['found' => true, 'html' => 'outer inner innermost'], (new ExternalLinkContentRuntime())->render(7, $this->directory));
        self::assertSame($level, ob_get_level());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExternalLinkContentCannotEscapeItsOutputBoundary(): void
    {
        mkdir($this->directory . '/include/content', 0700, true);
        file_put_contents($this->directory . '/include/content/page.php', '<?php ob_end_clean();');
        $this->boot([10007], [], ['contentfile' => 'page.php']);
        $level = ob_get_level();
        try {
            (new ExternalLinkContentRuntime())->render(7, $this->directory);
            self::fail('A content file that closes the boundary must not be returned.');
        } catch (\RuntimeException $error) {
            self::assertSame('External link content closed its output boundary.', $error->getMessage());
        }
        // The content closed the runtime's own buffer; nothing below it was touched.
        self::assertSame($level, ob_get_level());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLogPurgeNeedsLogAdministrationAndReportsEachOutcome(): void
    {
        $this->boot([19]);
        try {
            (new LogPurgeRuntime())->purge('cacti.log');
            self::fail('Log Viewing alone must not purge.');
        } catch (\RuntimeException $error) {
            self::assertSame('Log administration was revoked.', $error->getMessage());
        }
        $GLOBALS['runtime_fixture']['realms'] = [18];
        file_put_contents($this->directory . '/log/cacti.log', "old line\n");
        file_put_contents($this->directory . '/log/cacti.log-20261201', "archived\n");
        $_SESSION['sess_messages'] = ['other_page' => 'kept', 'clog_purged' => 'stale'];

        self::assertSame(['outcome' => 'clog_invalid'], (new LogPurgeRuntime())->purge('passwd'));
        self::assertSame(['outcome' => 'clog_missing'], (new LogPurgeRuntime())->purge('cacti.log-20250101'));
        self::assertSame(['outcome' => 'clog_remove'], (new LogPurgeRuntime())->purge('cacti.log-20261201'));
        self::assertFileDoesNotExist($this->directory . '/log/cacti.log-20261201');
        self::assertSame(['outcome' => 'clog_purged'], (new LogPurgeRuntime())->purge('cacti.log'));
        $log = (string) file_get_contents($this->directory . '/log/cacti.log');
        self::assertStringNotContainsString('old line', $log);
        self::assertStringContainsString('Log Cleared from Web Management Interface', $log);
        // Messages another page raised survive; the stale purge message is restored, not reported.
        self::assertEqualsCanonicalizing(['other_page' => 'kept', 'clog_purged' => 'stale'], $_SESSION['sess_messages']);

        // A purge that raised no outcome is not reported as any outcome, and
        // the stale message is still not taken for it.
        $GLOBALS['runtime_fixture']['silent'] = true;
        file_put_contents($this->directory . '/log/cacti.log-20261202', "archived\n");
        try {
            (new LogPurgeRuntime())->purge('cacti.log-20261202');
            self::fail('A purge without an outcome must not be confirmed.');
        } catch (\RuntimeException $error) {
            self::assertSame('The log purge outcome could not be confirmed.', $error->getMessage());
        }
        self::assertEqualsCanonicalizing(['other_page' => 'kept', 'clog_purged' => 'stale'], $_SESSION['sess_messages']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLogViewChecksTheRealmAndAppliesTheExclusionToViewersOnly(): void
    {
        file_put_contents($this->directory . '/log/cacti.log', "2026-12-01 STATS: secret-host polled\n2026-12-01 ERROR: Device[7] failed\n");
        $this->boot([], ['clog_exclude' => '/secret/']);
        foreach ([true, false] as $administrator) {
            try {
                (new LogViewRuntime())->view($administrator, [], false);
                self::fail('A viewer without a log realm must be refused.');
            } catch (\RuntimeException $error) {
                self::assertSame('Log access was revoked.', $error->getMessage());
            }
        }
        $GLOBALS['runtime_fixture']['realms'] = [19];
        try {
            (new LogViewRuntime())->view(true, [], false);
            self::fail('Log Viewing must not open the administrator view.');
        } catch (\RuntimeException) {
        }
        $viewer = (new LogViewRuntime())->view(false, ['reverse' => '2'], false);
        self::assertSame('filtered', $viewer['scope']);
        // The excluded line is gone; the device reference became an edit link.
        self::assertCount(1, $viewer['rows']);
        self::assertSame('clogError', $viewer['rows'][0][0]);
        self::assertStringContainsString("host.php?action=edit&amp;id=7", $viewer['rows'][0][1]);
        self::assertStringNotContainsString('secret-host', implode('', array_column($viewer['rows'], 1)));
        self::assertFalse($viewer['limited']);

        $GLOBALS['runtime_fixture']['realms'] = [18];
        $administrator = (new LogViewRuntime())->view(true, ['reverse' => '2'], true);
        self::assertSame('admin', $administrator['scope']);
        self::assertCount(2, $administrator['rows']);

        // A valid search pattern reaches tail_file() and is returned as typed.
        $searched = (new LogViewRuntime())->view(true, ['reverse' => '2', 'rfilter' => 'Device\\[7\\]'], false);
        self::assertNull($searched['regex_error']);
        self::assertSame('Device\\[7\\]', $searched['filters']['rfilter']);
        self::assertCount(1, $searched['rows']);
        self::assertStringContainsString('failed', $searched['rows'][0][1]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testABrokenExclusionWithholdsLinesAndIsReportedOncePerHour(): void
    {
        file_put_contents($this->directory . '/log/cacti.log', "2026-12-01 STATS: polled\n");
        $this->boot([19], ['clog_exclude' => '/(unclosed/']);
        $first = (new LogViewRuntime())->view(false, [], false);
        self::assertSame([], $first['rows']);
        self::assertTrue($first['limited']);
        $reported = $GLOBALS['runtime_fixture']['set']['clog_exclude_invalid_reported'] ?? '';
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}:\d+\z/', $reported);
        $before = substr_count((string) file_get_contents($this->directory . '/log/cacti.log'), 'is Invalid');
        self::assertSame(1, $before);
        (new LogViewRuntime())->view(false, [], false);
        self::assertSame(1, substr_count((string) file_get_contents($this->directory . '/log/cacti.log'), 'is Invalid'));

        // A long pattern that compiles is not reported.
        $GLOBALS['config']['config_options_array']['clog_exclude'] = '/' . str_repeat('a', 60) . ';/';
        unset($GLOBALS['config']['config_options_array']['clog_exclude_invalid_reported']);
        $GLOBALS['runtime_fixture']['set'] = [];
        (new LogViewRuntime())->view(false, [], false);
        self::assertSame([], $GLOBALS['runtime_fixture']['set']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHelpErrorsAreDebouncedAndMailedEscaped(): void
    {
        touch($this->directory . '/host.php');
        $this->boot([]);
        self::assertSame(['reported' => true], (new HelpErrorRuntime())->report('host.php?x=<b>', 500, $this->directory));
        self::assertSame(['reported' => false], (new HelpErrorRuntime())->report('host.php', 500, $this->directory));
        self::assertCount(1, $GLOBALS['runtime_fixture']['mail']);
        self::assertStringContainsString('host.php?x=&lt;b&gt;', $GLOBALS['runtime_fixture']['mail'][0][1]);
        self::assertSame(['page_error_user_42', 'page_error_host.php'], $GLOBALS['runtime_fixture']['claims']);

        // A request value that names no installed script shares one debounce key.
        $_SESSION = ['sess_user_id' => 43];
        (new HelpErrorRuntime())->report('<script>.php', 404, $this->directory);
        self::assertSame(['page_error_user_43', 'page_error_unknown'], array_slice($GLOBALS['runtime_fixture']['claims'], 2));
    }
}
