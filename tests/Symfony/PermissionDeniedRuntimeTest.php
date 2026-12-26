<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Legacy\PermissionDeniedRuntime;
use PHPUnit\Framework\TestCase;

/**
 * The worker's side of the page against the real validate_redirect_url(),
 * is_page_ajax() and plugin constants. Each test runs alone because the
 * production lib/ files declare global functions.
 */
abstract class PermissionDeniedRuntimeFixture extends TestCase
{
    protected function setUp(): void
    {
        if (!\Kadupul\Tests\inIsolatedProcess()) {
            return;
        }
        require_once dirname(__DIR__, 2) . '/include/global_constants.php';
    }

    /** @param mixed $hookResult what custom_denied returns @param ?string $printed what it prints */
    protected static function capture(array $server, mixed $hookResult = null, ?string $printed = null, bool $close = false): array
    {
        $root = dirname(__DIR__, 2);
        $GLOBALS['denied_fixture'] = ['result' => $hookResult ?? OPER_MODE_NATIVE, 'printed' => $printed, 'close' => $close, 'calls' => []];
        eval(<<<'PHP'
            class CactiSecureHeaders
            {
                public static function contentSecurityPolicies()
                {
                    return ['Content-Security-Policy' => "default-src 'self'; script-src 'nonce-fixture'"];
                }
            }

            function api_plugin_hook_function($name, $parameter = null)
            {
                $GLOBALS['denied_fixture']['calls'][] = [$name, $parameter];
                print $GLOBALS['denied_fixture']['printed'] ?? '';
                if ($GLOBALS['denied_fixture']['close']) {
                    ob_end_clean();
                }

                return $GLOBALS['denied_fixture']['result'];
            }

            function db_fetch_cell($sql)
            {
                return " 1.3.0\n";
            }
            PHP);
        // Execute the production helpers so the redirect rules are the real ones.
        require_once $root . '/lib/functions.php';
        require_once $root . '/lib/html_utility.php';
        $_SERVER = $server + ['SERVER_NAME' => 'example.test', 'SERVER_PORT' => '443'];
        $_REQUEST = $_GET = [];

        return (new PermissionDeniedRuntime())->capture();
    }

    public static function referers(): iterable
    {
        yield 'absent' => [null, null];
        yield 'local page' => ['https://example.test/kadupul/host.php?action=edit&id=3', '/kadupul/host.php?action=edit&id=3'];
        yield 'empty header' => ['', 'index.php'];
        yield 'foreign host' => ['https://foreign.invalid/kadupul/host.php', 'index.php'];
        yield 'protocol relative' => ['//foreign.invalid/', 'index.php'];
        yield 'script scheme' => ['javascript:alert(1)', 'index.php'];
        yield 'credentials' => ['https://user:pass@example.test/', 'index.php'];
        yield 'other port' => ['https://example.test:8443/kadupul/', 'index.php'];
        yield 'traversal' => ['https://example.test/kadupul/../etc/passwd', 'index.php'];
        yield 'markup' => ['https://example.test/kadupul/host.php?x="><b>', '/kadupul/host.php?x='];
    }
}

pest()->extend(PermissionDeniedRuntimeFixture::class);

dataset('referers', PermissionDeniedRuntimeFixture::referers(...));

test('referer passes through the native redirect validation', function (?string $referer, ?string $expected): void {
    \Kadupul\Tests\isolated(function () use ($referer, $expected): void {
        $result = self::capture($referer === null ? [] : ['HTTP_REFERER' => $referer]);
        expect($result['return_to'])->toBe($expected);
        expect($result['replacement'])->toBeNull();
        expect($result['ajax'])->toBeFalse();
        expect($result['version'])->toBe('1.3.0');
        expect($result['copyright'])->toBe(COPYRIGHT_YEARS_SHORT);
        expect($GLOBALS['denied_fixture']['calls'])->toBe([['custom_denied', OPER_MODE_NATIVE]]);
    });
})->with('referers');

test('reskin returns the printed page unchanged', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        // Forms get their CSRF token from include/csrf.js in the browser; the
        // printed page is no longer rewritten on the server.
        $result = self::capture(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], OPER_MODE_RESKIN, '<html><form></form></html>');
        expect($result['replacement'])->toBe('<html><form></form></html>');
        expect($result['ajax'])->toBeTrue();
        expect($result['policies'])->toBe(['Content-Security-Policy' => "default-src 'self'; script-src 'nonce-fixture'"]);
    });
});

test('reskin without rewriting keeps the printed page', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        expect(self::capture([], OPER_MODE_RESKIN, '<p>custom</p>')['replacement'])->toBe('<p>custom</p>');
    });
});

test('only a strict reskin replaces the core page', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        // permission_denied.php compared with ===, so a string "1" stays native.
        $result = self::capture(['HTTP_X_REQUESTED_WITH' => 'fetch'], '1', '<p>ignored</p>');
        expect($result['replacement'])->toBeNull();
        expect($result['ajax'])->toBeFalse();
    });
});

test('extension that closes the buffer fails', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        $level = ob_get_level();
        try {
            self::capture([], OPER_MODE_RESKIN, '<p>partial</p>', true);
            self::fail('A hook that ends the runtime buffer must not produce a page.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toContain('output boundary');
        }
        // The hook closed the runtime's buffer; the runtime must not close PHPUnit's.
        expect(ob_get_level())->toBe($level);
    });
});
