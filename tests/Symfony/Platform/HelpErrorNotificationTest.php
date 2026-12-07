<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Symfony\Platform;

use Kadupul\Platform\Infrastructure\Legacy\HelpErrorRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The help.php?error= report as the help worker now runs it. The cases came
 * from the Pest test that extracted help.php's error branch: the log line,
 * mail text and page window match release/1.2.31, and the limit cases describe
 * what was added. HelpErrorRuntime runs with the real
 * debounce_claim_notification() from lib/functions.php over an in-memory
 * settings table; only the clock, log, mail and database are replaced.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HelpErrorNotificationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
        require_once $this->root . '/tests/Helpers/PhpSource.php';

        $functions = (string) file_get_contents($this->root . '/lib/functions.php');
        $claim = test_php_function_source($functions, 'debounce_claim_notification');
        self::assertNotSame('', $claim);

        // The claim runs in a namespace whose time() is the test clock; the
        // runtime calls it through the global name.
        // test-only eval of source read from this repository, not external input
        eval('namespace Kadupul\Tests\HelpClock; function time() { return $GLOBALS[\'help_now\']; } ' . $claim);
        eval(<<<'PHP'
            namespace Kadupul\Platform\Infrastructure\Legacy {
                function time()
                {
                    return $GLOBALS['help_now'];
                }
            }

            namespace Kadupul\Tests\HelpClock {

            function db_execute_prepared($sql, $params = [])
            {
                $GLOBALS['help_affected'] = 0;

                // Each statement matches the row the way InnoDB does under its
                // row lock; help_race is another request whose claim commits
                // just before this request's update.
                if (str_starts_with($sql, 'INSERT IGNORE INTO settings')) {
                    if (!isset($GLOBALS['help_settings'][$params[0]])) {
                        $GLOBALS['help_settings'][$params[0]] = (string) $params[1];
                        $GLOBALS['help_affected'] = 1;
                    }
                } elseif (str_starts_with($sql, 'UPDATE settings')) {
                    if (isset($GLOBALS['help_race'])) {
                        $GLOBALS['help_settings'][$params[1]] = (string) $GLOBALS['help_race'];
                    }
                    $value = $GLOBALS['help_settings'][$params[1]] ?? null;
                    if ($value !== null && (!ctype_digit($value) || (int) $value < $params[2])) {
                        $GLOBALS['help_settings'][$params[1]] = (string) $params[0];
                        $GLOBALS['help_affected'] = 1;
                    }
                }

                return true;
            }

            function db_affected_rows()
            {
                return $GLOBALS['help_affected'];
            }

            function cacti_debug_backtrace($message)
            {
                // The probe records notification output without a backtrace.
            }
            }

            namespace {
                function debounce_claim_notification($id, $frequency = 7200)
                {
                    return \Kadupul\Tests\HelpClock\debounce_claim_notification($id, $frequency);
                }

                function get_username($user_id)
                {
                    return $GLOBALS['help_username'];
                }

                function cacti_log($message, $stdout = false)
                {
                    $GLOBALS['help_log'][] = $message;
                }

                function admin_email($subject, $message)
                {
                    $GLOBALS['help_mail'][] = $message;
                }

                function __($text, ...$args)
                {
                    return vsprintf($text, $args);
                }

                function cacti_sizeof($array)
                {
                    return is_array($array) ? count($array) : 0;
                }
            }
            PHP);

        $GLOBALS['help_username'] = 'admin';
        $GLOBALS['help_log'] = [];
        $GLOBALS['help_mail'] = [];
        $GLOBALS['help_settings'] = [];
        $GLOBALS['help_affected'] = 0;
        $GLOBALS['help_race'] = null;
        $GLOBALS['help_now'] = 1000000;
        $_SESSION = ['sess_user_id' => 3];
    }

    /** A report from a fresh session, as each tab or cookie-less client sends. */
    private function report(string $page, int $now, int $userId = 3): void
    {
        $_SESSION = ['sess_user_id' => $userId];
        $this->reportInSession($page, $now);
    }

    private function reportInSession(string $page, int $now): void
    {
        $GLOBALS['help_now'] = $now;
        (new HelpErrorRuntime())->report($page, 500, $this->root);
    }

    /** @return list<string> */
    private function pageKeys(): array
    {
        return array_values(array_filter(
            array_keys($GLOBALS['help_settings']),
            static fn(string $key): bool => !str_starts_with($key, 'debounce_page_error_user_'),
        ));
    }

    /** @return array<string, array{string, string, string}> page= as include/layout.js encodes the failed URL */
    public static function ordinaryPages(): array
    {
        return [
            'bare page' => ['graph_view.php', 'admin', 'graph_view.php'],
            'path and query' => ['/cacti/graph_view.php?action=tree&node=tree_anchor-1&hyper=true', 'admin', 'graph_view.php?action=tree&node=tree_anchor-1&hyper=true'],
            'quoted filter' => ['host.php?action=edit&id=12&filter=O\'Brien "core"', 'O\'Brien & Sons', 'host.php?action=edit&id=12&filter=O\'Brien "core"'],
            'plugin page' => ['/cacti/plugins/thold/thold_graph.php?tab=thold&status=-1', 'admin', 'thold_graph.php?tab=thold&status=-1'],
            'non-ascii filter' => ['graph_view.php?filter=Zürich&rows=-1', 'admin', 'graph_view.php?filter=Zürich&rows=-1'],
        ];
    }

    #[DataProvider('ordinaryPages')]
    public function testAnOrdinaryPageIsLoggedAndMailedByteForByteAsIn1231(string $page, string $username, string $name): void
    {
        $GLOBALS['help_username'] = $username;

        $this->report($page, 1000000);

        self::assertSame(["WARNING: Kadupul Page:$name for User:$username Generated a Fatal Error:500"], $GLOBALS['help_log']);
        self::assertSame(["WARNING: Kadupul Page:$name for User:$username Generated a Fatal Error 500!"], $GLOBALS['help_mail']);
    }

    public function testASessionUserThatNoLongerExistsIsLoggedAndMailedAsIn1231(): void
    {
        // get_username() returns the false db_fetch_cell_prepared() gives for no row.
        $GLOBALS['help_username'] = false;

        $this->report('graph_view.php', 1000000);

        self::assertSame(['WARNING: Kadupul Page:graph_view.php for User: Generated a Fatal Error:500'], $GLOBALS['help_log']);
        self::assertSame(['WARNING: Kadupul Page:graph_view.php for User: Generated a Fatal Error 500!'], $GLOBALS['help_mail']);
    }

    public function testAnOrdinaryPageErrorMailsOnceInThe1231TwoHourWindow(): void
    {
        $this->report('graph_view.php?action=tree', 1000000, 3);
        $this->report('graph_view.php?action=tree', 1000100, 4);
        $this->report('graph_view.php?action=tree', 1007200, 5);
        $this->report('graph_view.php?action=tree', 1007201, 6);

        self::assertCount(4, $GLOBALS['help_log']);
        self::assertCount(2, $GLOBALS['help_mail']);
    }

    public function testTheAdminMailEscapesAngleBracketsInThePageAndUserNames(): void
    {
        $GLOBALS['help_username'] = '<b>guest</b>';

        $this->report('index.php?<img src=x onerror=alert(1)>', 1000000);

        self::assertSame(['WARNING: Kadupul Page:index.php?&lt;img src=x onerror=alert(1)&gt; for User:&lt;b&gt;guest&lt;/b&gt; Generated a Fatal Error 500!'], $GLOBALS['help_mail']);
    }

    public function testOneSessionLogsOneReportEveryTenSeconds(): void
    {
        $this->reportInSession('graph_view.php', 1000000);
        $this->reportInSession('host.php', 1000009);
        $this->reportInSession('host.php', 1000010);

        self::assertCount(2, $GLOBALS['help_log']);
    }

    public function testOneUserMailsTheAdminAtMostOnceInFiveMinutes(): void
    {
        $this->report('graph_view.php', 1000000);
        $this->report('host.php', 1000100);
        $this->report('data_sources.php', 1000300);
        $this->report('data_sources.php', 1000301);

        self::assertCount(4, $GLOBALS['help_log']);
        self::assertCount(2, $GLOBALS['help_mail']);
    }

    public function testDistinctJunkPageValuesShareOneSettingsRow(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->report('no_such_page_' . $i . '.php?x=' . $i, 1000000 + $i, 1000 + $i);
        }

        self::assertSame(['debounce_page_error_unknown'], $this->pageKeys());
        self::assertCount(1, $GLOBALS['help_mail']);
    }

    public function testQueryStringsOnARealScriptShareThatScriptsSettingsRow(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->report('/cacti/graph_view.php?node=' . $i, 1000000 + $i, 1000 + $i);
        }

        self::assertSame(['debounce_page_error_graph_view.php'], $this->pageKeys());
        self::assertCount(1, $GLOBALS['help_mail']);
    }

    public function testAClaimTakesAKeyOnceAndRefusesItUntilTheWindowHasPassed(): void
    {
        self::assertTrue(\debounce_claim_notification('page_error_user_3', 300));
        self::assertFalse(\debounce_claim_notification('page_error_user_3', 300));

        $GLOBALS['help_now'] = 1000300;
        self::assertFalse(\debounce_claim_notification('page_error_user_3', 300));

        $GLOBALS['help_now'] = 1000301;
        self::assertTrue(\debounce_claim_notification('page_error_user_3', 300));
        self::assertSame(['debounce_page_error_user_3' => '1000301'], $GLOBALS['help_settings']);
    }

    public function testOfTwoConcurrentClaimsOnAStaleKeyOnlyTheFirstSends(): void
    {
        $GLOBALS['help_settings'] = ['debounce_page_error_host.php' => '1'];
        $GLOBALS['help_race'] = 1000000;

        self::assertFalse(\debounce_claim_notification('page_error_host.php'));
        self::assertSame(['debounce_page_error_host.php' => '1000000'], $GLOBALS['help_settings']);
    }

    public function testAClaimTakesAKeyThatDoesNotHoldATimestamp(): void
    {
        $GLOBALS['help_settings'] = ['debounce_page_error_user_3' => 'junk'];

        self::assertTrue(\debounce_claim_notification('page_error_user_3', 300));
        self::assertSame('1000000', $GLOBALS['help_settings']['debounce_page_error_user_3']);
    }
}
