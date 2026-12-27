<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\HelpErrorNotification;

use Kadupul\Platform\Infrastructure\Legacy\HelpErrorRuntime;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// The help.php?error= report as the help worker now runs it. The cases came
// from the Pest test that extracted help.php's error branch: the log line,
// mail text and page window match release/1.2.31, and the limit cases describe
// what was added. HelpErrorRuntime runs with the real
// debounce_claim_notification() from lib/functions.php over an in-memory
// settings table; only the clock, log, mail and database are replaced.

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $this->root = dirname(__DIR__, 3);
    require_once $this->root . '/tests/Helpers/PhpSource.php';

    $functions = (string) file_get_contents($this->root . '/lib/functions.php');
    $claim = test_php_function_source($functions, 'debounce_notification_key')
        . test_php_function_source($functions, 'debounce_claim_notification');
    expect($claim)->not->toBe('');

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
});

/** A report from a fresh session, as each tab or cookie-less client sends. */
function report(string $page, int $now, int $userId = 3): void
{
    $_SESSION = ['sess_user_id' => $userId];
    reportInSession($page, $now);
}

function reportInSession(string $page, int $now): void
{
    $GLOBALS['help_now'] = $now;
    (new HelpErrorRuntime())->report($page, 500, test()->root);
}

/** @return list<string> */
function pageKeys(): array
{
    return array_values(array_filter(
        array_keys($GLOBALS['help_settings']),
        static fn(string $key): bool => !str_starts_with($key, 'debounce_page_error_user_'),
    ));
}

dataset('ordinary pages', function (): array {
    return [
        'bare page' => ['graph_view.php', 'admin', 'graph_view.php'],
        'path and query' => ['/cacti/graph_view.php?action=tree&node=tree_anchor-1&hyper=true', 'admin', 'graph_view.php?action=tree&node=tree_anchor-1&hyper=true'],
        'quoted filter' => ['host.php?action=edit&id=12&filter=O\'Brien "core"', 'O\'Brien & Sons', 'host.php?action=edit&id=12&filter=O\'Brien "core"'],
        'plugin page' => ['/cacti/plugins/thold/thold_graph.php?tab=thold&status=-1', 'admin', 'thold_graph.php?tab=thold&status=-1'],
        'non-ascii filter' => ['graph_view.php?filter=Zürich&rows=-1', 'admin', 'graph_view.php?filter=Zürich&rows=-1'],
    ];
});

test('an ordinary page is logged and mailed byte for byte as in 1231', function (string $page, string $username, string $name): void {
    isolated(function () use ($page, $username, $name): void {
        $GLOBALS['help_username'] = $username;

        report($page, 1000000);

        expect($GLOBALS['help_log'])->toBe(["WARNING: Kadupul Page:$name for User:$username Generated a Fatal Error:500"])
            ->and($GLOBALS['help_mail'])->toBe(["WARNING: Kadupul Page:$name for User:$username Generated a Fatal Error 500!"]);
    });
})->with('ordinary pages');

test('a session user that no longer exists is logged and mailed as in 1231', function (): void {
    isolated(function (): void {
        // get_username() returns the false db_fetch_cell_prepared() gives for no row.
        $GLOBALS['help_username'] = false;

        report('graph_view.php', 1000000);

        expect($GLOBALS['help_log'])->toBe(['WARNING: Kadupul Page:graph_view.php for User: Generated a Fatal Error:500'])
            ->and($GLOBALS['help_mail'])->toBe(['WARNING: Kadupul Page:graph_view.php for User: Generated a Fatal Error 500!']);
    });
});

test('an ordinary page error mails once in the 1231 two hour window', function (): void {
    isolated(function (): void {
        report('graph_view.php?action=tree', 1000000, 3);
        report('graph_view.php?action=tree', 1000100, 4);
        report('graph_view.php?action=tree', 1007200, 5);
        report('graph_view.php?action=tree', 1007201, 6);

        expect($GLOBALS['help_log'])->toHaveCount(4)
            ->and($GLOBALS['help_mail'])->toHaveCount(2);
    });
});

test('the admin mail escapes angle brackets in the page and user names', function (): void {
    isolated(function (): void {
        $GLOBALS['help_username'] = '<b>guest</b>';

        report('index.php?<img src=x onerror=alert(1)>', 1000000);

        expect($GLOBALS['help_mail'])->toBe(['WARNING: Kadupul Page:index.php?&lt;img src=x onerror=alert(1)&gt; for User:&lt;b&gt;guest&lt;/b&gt; Generated a Fatal Error 500!']);
    });
});

test('one session logs one report every ten seconds', function (): void {
    isolated(function (): void {
        reportInSession('graph_view.php', 1000000);
        reportInSession('host.php', 1000009);
        reportInSession('host.php', 1000010);

        expect($GLOBALS['help_log'])->toHaveCount(2);
    });
});

test('one user mails the admin at most once in five minutes', function (): void {
    isolated(function (): void {
        report('graph_view.php', 1000000);
        report('host.php', 1000100);
        report('data_sources.php', 1000300);
        report('data_sources.php', 1000301);

        expect($GLOBALS['help_log'])->toHaveCount(4)
            ->and($GLOBALS['help_mail'])->toHaveCount(2);
    });
});

test('distinct junk page values share one settings row', function (): void {
    isolated(function (): void {
        for ($i = 0; $i < 200; $i++) {
            report('no_such_page_' . $i . '.php?x=' . $i, 1000000 + $i, 1000 + $i);
        }

        expect(pageKeys())->toBe(['debounce_page_error_unknown'])
            ->and($GLOBALS['help_mail'])->toHaveCount(1);
    });
});

test('query strings on a real script share that scripts settings row', function (): void {
    isolated(function (): void {
        for ($i = 0; $i < 200; $i++) {
            report('/cacti/graph_view.php?node=' . $i, 1000000 + $i, 1000 + $i);
        }

        expect(pageKeys())->toBe(['debounce_page_error_graph_view.php'])
            ->and($GLOBALS['help_mail'])->toHaveCount(1);
    });
});

test('a claim takes a key once and refuses it until the window has passed', function (): void {
    isolated(function (): void {
        expect(\debounce_claim_notification('page_error_user_3', 300))->toBeTrue()
            ->and(\debounce_claim_notification('page_error_user_3', 300))->toBeFalse();

        $GLOBALS['help_now'] = 1000300;
        expect(\debounce_claim_notification('page_error_user_3', 300))->toBeFalse();

        $GLOBALS['help_now'] = 1000301;
        expect(\debounce_claim_notification('page_error_user_3', 300))->toBeTrue()
            ->and($GLOBALS['help_settings'])->toBe(['debounce_page_error_user_3' => '1000301']);
    });
});

test('of two concurrent claims on a stale key only the first sends', function (): void {
    isolated(function (): void {
        $GLOBALS['help_settings'] = ['debounce_page_error_host.php' => '1'];
        $GLOBALS['help_race'] = 1000000;

        expect(\debounce_claim_notification('page_error_host.php'))->toBeFalse()
            ->and($GLOBALS['help_settings'])->toBe(['debounce_page_error_host.php' => '1000000']);
    });
});

test('a claim takes a key that does not hold a timestamp', function (): void {
    isolated(function (): void {
        $GLOBALS['help_settings'] = ['debounce_page_error_user_3' => 'junk'];

        expect(\debounce_claim_notification('page_error_user_3', 300))->toBeTrue()
            ->and($GLOBALS['help_settings']['debounce_page_error_user_3'])->toBe('1000000');
    });
});
