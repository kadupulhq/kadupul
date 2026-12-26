<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyRequestContext {

    use Kadupul\Platform\Infrastructure\Legacy\LegacyRequestContext;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\Process\Process;

    require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

    abstract class LegacyRequestContextFixture extends TestCase
    {
        public static function setUpBeforeClass(): void
        {
            if (!function_exists('sanitize_uri')) {
                eval('function sanitize_uri(string $uri): string { return "sanitized:" . $uri; }');
            }
            if (!function_exists('cacti_log')) {
                eval('function cacti_log(string $message): void { $GLOBALS["legacy_request_context_logs"][] = $message; }');
            }

            $source = file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php');
            if (!is_string($source)) {
                self::fail('Unable to read lib/functions.php.');
            }

            eval(test_php_function_source($source, 'get_current_page'));
            eval(test_php_function_source($source, 'get_browser_query_string'));
        }
    }

    pest()->extend(LegacyRequestContextFixture::class);

    test('current page uses script name then filename and preserves full path option', function (): void {
        $context = new LegacyRequestContext();
        $request = new Request(server: ['SCRIPT_NAME' => '/admin/index.php', 'SCRIPT_FILENAME' => '/srv/fallback.php']);

        expect($context->currentPage($request))->toBe('index.php');
        expect($context->currentPage($request, false))->toBe('/admin/index.php');

        $fallback = new Request(server: ['SCRIPT_NAME' => '', 'SCRIPT_FILENAME' => '/srv/fallback.php']);
        expect($context->currentPage($fallback))->toBe('fallback.php');
        expect($context->currentPage($fallback, false))->toBe('/srv/fallback.php');
    });

    test('current page returns false when no script value exists', function (): void {
        expect((new LegacyRequestContext())->currentPage(new Request()))->toBeFalse();
    });

    test('browser query string returns only the raw request uri', function (): void {
        $context = new LegacyRequestContext();
        $request = new Request(server: [
            'REQUEST_URI' => '/graphs.php?x=1&y=2',
            'SCRIPT_NAME' => '/index.php',
            'QUERY_STRING' => 'ignored=1',
        ]);

        expect($context->browserQueryString($request))->toBe('/graphs.php?x=1&y=2');

        $fallback = new Request(server: ['SCRIPT_NAME' => '/index.php', 'QUERY_STRING' => 'x=1&y=2']);
        expect($context->browserQueryString($fallback))->toBe('');
        expect($context->browserQueryString(new Request(server: ['SCRIPT_NAME' => '/index.php'])))->toBe('');
    });

    test('legacy wrappers retain sanitization and missing page log behavior', function (): void {
        $source = file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php');
        expect($source)->toBeString();

        $script = 'require ' . var_export(dirname(__DIR__, 2) . '/include/vendor/autoload.php', true) . ';'
            . 'function sanitize_uri($uri) { return "sanitized:" . $uri; }'
            . 'function cacti_log($message) { $GLOBALS["logs"][] = $message; }'
            . 'eval(' . var_export(test_php_function_source($source, 'get_current_page'), true) . ');'
            . 'eval(' . var_export(test_php_function_source($source, 'get_browser_query_string'), true) . ');'
            . '$_SERVER = ["REQUEST_URI" => "/raw.php?a=1&b=2"];'
            . '$uri = get_browser_query_string();'
            . '$_SERVER = [];'
            . '$page = get_current_page();'
            . '$missingUri = get_browser_query_string();'
            . 'echo json_encode([$uri, $page, $missingUri, $GLOBALS["logs"]], JSON_THROW_ON_ERROR);';
        $process = new Process([PHP_BINARY, '-r', $script]);
        $process->run();

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'sanitized:/raw.php?a=1&b=2',
            false,
            'sanitized:',
            ['ERROR: unable to determine current_page', 'ERROR: unable to determine current_page'],
        ]);
    });

    test('legacy wrappers execute request context branches in process', function (): void {
        $server = $_SERVER;
        $hadLogs = array_key_exists('legacy_request_context_logs', $GLOBALS);
        $logs = $GLOBALS['legacy_request_context_logs'] ?? null;

        try {
            $_SERVER = [
                'REQUEST_URI' => '/graphs.php?x=1&y=2',
                'SCRIPT_NAME' => '/admin/graphs.php',
                'QUERY_STRING' => 'ignored=1',
            ];

            expect(get_browser_query_string())->toBe('sanitized:/graphs.php?x=1&y=2');
            expect(get_current_page())->toBe('graphs.php');

            $_SERVER = ['SCRIPT_NAME' => '/index.php', 'QUERY_STRING' => 'x=1&y=2'];
            expect(get_browser_query_string())->toBe('sanitized:index.php?x=1&y=2');

            $_SERVER = [];
            expect(get_current_page())->toBeFalse();
            expect(get_browser_query_string())->toBe('sanitized:');
            expect($GLOBALS['legacy_request_context_logs'])->toBe(['ERROR: unable to determine current_page', 'ERROR: unable to determine current_page']);
        } finally {
            $_SERVER = $server;
            if ($hadLogs) {
                $GLOBALS['legacy_request_context_logs'] = $logs;
            } else {
                unset($GLOBALS['legacy_request_context_logs']);
            }
        }
    });

    test('wrappers fall back when symfony exists without kadupul autoloading', function (): void {
        $source = file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php');
        expect($source)->toBeString();

        $script = 'namespace Symfony\\Component\\HttpFoundation { class Request {} }'
            . 'namespace { function sanitize_uri($uri) { return "sanitized:" . $uri; }'
            . 'function cacti_log($message) { $GLOBALS["logs"][] = $message; }'
            . 'eval(' . var_export(test_php_function_source($source, 'get_current_page'), true) . ');'
            . 'eval(' . var_export(test_php_function_source($source, 'get_browser_query_string'), true) . ');'
            . '$_SERVER = ["REQUEST_URI" => "/early.php?a=1", "SCRIPT_NAME" => "/early.php"];'
            . 'echo json_encode([get_browser_query_string(), get_current_page()], JSON_THROW_ON_ERROR); }';
        $process = new Process([PHP_BINARY, '-r', $script]);
        $process->run();

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe(['sanitized:/early.php?a=1', 'early.php']);
    });

    test('legacy wrappers keep working before composer autoload is registered', function (): void {
        $source = file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php');
        expect($source)->toBeString();

        $script = 'function sanitize_uri($uri) { return "sanitized:" . $uri; }'
            . 'function cacti_log($message) { $GLOBALS["logs"][] = $message; }'
            . 'eval(' . var_export(test_php_function_source($source, 'get_current_page'), true) . ');'
            . 'eval(' . var_export(test_php_function_source($source, 'get_browser_query_string'), true) . ');'
            . '$_SERVER = ["REQUEST_URI" => "/early.php?a=1", "SCRIPT_NAME" => "/early.php"];'
            . '$uri = get_browser_query_string();'
            . '$page = get_current_page();'
            . '$_SERVER = ["SCRIPT_NAME" => "", "SCRIPT_FILENAME" => "/srv/fallback.php", "QUERY_STRING" => "x=1"];'
            . '$fallbackUri = get_browser_query_string();'
            . '$fullPath = get_current_page(false);'
            . '$_SERVER = [];'
            . '$missingPage = get_current_page();'
            . '$missingUri = get_browser_query_string();'
            . 'echo json_encode([$uri, $page, $fallbackUri, $fullPath, $missingPage, $missingUri, $GLOBALS["logs"] ?? []], JSON_THROW_ON_ERROR);';
        $process = new Process([PHP_BINARY, '-r', $script]);
        $process->run();

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe(['sanitized:/early.php?a=1', 'early.php', 'sanitized:fallback.php?x=1', '/srv/fallback.php', false, 'sanitized:', ['ERROR: unable to determine current_page', 'ERROR: unable to determine current_page']]);
    });
}
