<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\RequestForgeryProtection;

use Kadupul\IdentityAccess\Infrastructure\Legacy\NativeAuthenticationTransitionSession;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\RequestForgeryProtection;
use Kadupul\Platform\Infrastructure\Legacy\LegacyRequestForgeryGuard;
use Kadupul\Platform\Infrastructure\Symfony\Csrf\CsrfTokenIds;
use Kadupul\Platform\Infrastructure\Symfony\Csrf\CsrfTokenManagerConfiguration;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;
use Symfony\Component\Yaml\Yaml;

use function Kadupul\Tests\isolated;

// The legacy bootstrap's CSRF decision and the container's token manager.
// docs/migrations/csrf-symfony.md describes the scheme.

beforeEach(function (): void {
    // The token storage starts the native session itself when none is open;
    // open a cookieless one here so that no header is needed.
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        ini_set('session.save_path', sys_get_temp_dir());
        session_id('csrftest' . bin2hex(random_bytes(12)));
        session_start();
    }
    $_SESSION = [];
});

afterEach(function (): void {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
});

function guard(Request $request = new Request()): RequestForgeryProtection
{
    return LegacyRequestForgeryGuard::create($request);
}

/** @param array<string, mixed> $server @param array<string, mixed> $post */
function admits(array $server, array $post, bool $signedIn = true, ?RequestForgeryProtection $protection = null): bool
{
    return LegacyRequestForgeryGuard::admits(['REQUEST_METHOD' => 'POST'] + $server, $post, $signedIn, $protection ?? guard());
}

test('a valid page token is admitted from the field the header or the deprecated field', function (): void {
    $token = guard()->pageToken();

    expect(admits([], [CsrfTokenIds::FIELD => $token]))->toBeTrue()
        ->and(admits(['HTTP_X_CSRF_TOKEN' => $token], []))->toBeTrue()
        ->and(admits([], [CsrfTokenIds::LEGACY_FIELD => $token]))->toBeTrue();
    // Each render is randomized, but every rendering of the token is valid.
    expect(guard()->pageToken())->not->toBe($token)
        ->and(admits([], [CsrfTokenIds::FIELD => guard()->pageToken()]))->toBeTrue();
});

dataset('refused', function (): iterable {
    yield 'missing' => [[], ['action' => 'save']];
    yield 'empty' => [[], [CsrfTokenIds::FIELD => '']];
    yield 'wrong' => [[], [CsrfTokenIds::FIELD => 'not-a-token']];
    yield 'malformed three-part' => [[], [CsrfTokenIds::FIELD => 'a.b.c']];
    yield 'array' => [[], [CsrfTokenIds::FIELD => ['x']]];
    yield 'nested legacy array' => [[], [CsrfTokenIds::LEGACY_FIELD => ['a' => ['b' => 'c']]]];
    yield 'csrf-magic format' => [[], [CsrfTokenIds::LEGACY_FIELD => 'sid:0123456789abcdef,1700000000']];
    yield 'stateless marker on a page' => [[], [CsrfTokenIds::FIELD => 'csrf-token', 'action' => 'save']];
    yield 'empty header hides a body token' => [['HTTP_X_CSRF_TOKEN' => ''], [CsrfTokenIds::FIELD => 'VALID']];
});

test('an unsafe request without a valid token is refused', function (array $server, array $post): void {
    $valid = guard()->pageToken();
    array_walk_recursive($post, static function (mixed &$value) use ($valid): void {
        $value = $value === 'VALID' ? $valid : $value;
    });

    expect(admits($server, $post))->toBeFalse();
})->with('refused');

test('a token from another session or before a reset is expired', function (): void {
    $guard = guard();
    $old = $guard->pageToken();
    $guard->resetPageToken();
    expect(admits([], [CsrfTokenIds::FIELD => $old]))->toBeFalse()
        ->and(admits([], [CsrfTokenIds::FIELD => $guard->pageToken()]))->toBeTrue();

    $other = $guard->pageToken();
    $_SESSION = [];
    expect(admits([], [CsrfTokenIds::FIELD => $other]))->toBeFalse();
});

test('query parameters are never read', function (): void {
    $token = guard()->pageToken();
    $_GET[CsrfTokenIds::FIELD] = $token;
    try {
        expect(admits(['QUERY_STRING' => '_csrf_token=' . $token], []))->toBeFalse();
    } finally {
        unset($_GET[CsrfTokenIds::FIELD]);
    }
});

dataset('methods', function (): iterable {
    foreach (['GET', 'HEAD', 'OPTIONS', 'TRACE', 'get'] as $method) {
        yield $method => [$method, true];
    }
    foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'PROPFIND', 'post', ''] as $method) {
        yield $method === '' ? 'empty' : $method => [$method, false];
    }
});

test('only safe methods pass without a token', function (string $method, bool $admitted): void {
    expect(LegacyRequestForgeryGuard::admits(['REQUEST_METHOD' => $method], [], true, guard()))->toBe($admitted);
    $token = guard()->pageToken();
    expect(LegacyRequestForgeryGuard::admits(['REQUEST_METHOD' => $method], [CsrfTokenIds::FIELD => $token], true, guard()))->toBeTrue();
})->with('methods');

dataset('logins', function (): iterable {
    $site = ['HTTP_HOST' => 'kadupul.example', 'SERVER_NAME' => 'kadupul.example', 'HTTPS' => 'on', 'SERVER_PORT' => '443'];
    yield 'same-origin fetch metadata' => [$site + ['HTTP_SEC_FETCH_SITE' => 'same-origin'], false, 'login', true];
    yield 'matching origin' => [$site + ['HTTP_ORIGIN' => 'https://kadupul.example'], false, 'login', true];
    yield 'matching referer' => [$site + ['HTTP_REFERER' => 'https://kadupul.example/index.php'], false, 'login', true];
    yield 'cross-site fetch metadata' => [$site + ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://kadupul.example'], false, 'login', false];
    yield 'same-site is not same-origin' => [$site + ['HTTP_SEC_FETCH_SITE' => 'same-site'], false, 'login', false];
    yield 'foreign origin' => [$site + ['HTTP_ORIGIN' => 'https://evil.example'], false, 'login', false];
    yield 'look-alike origin' => [$site + ['HTTP_ORIGIN' => 'https://kadupul.example.evil.example'], false, 'login', false];
    yield 'no evidence' => [$site, false, 'login', false];
    yield 'opaque origin' => [$site + ['HTTP_ORIGIN' => 'null'], false, 'login', false];
    yield 'signed in' => [$site + ['HTTP_SEC_FETCH_SITE' => 'same-origin'], true, 'login', false];
    yield 'not a login' => [$site + ['HTTP_SEC_FETCH_SITE' => 'same-origin'], false, 'save', false];
});

test('the login token needs same origin evidence and no signed in session', function (array $server, bool $signedIn, string $action, bool $admitted): void {
    $request = new Request([], ['action' => $action], [], [], [], ['REQUEST_METHOD' => 'POST'] + $server);
    $guard = guard($request);
    $post = ['action' => $action, CsrfTokenIds::FIELD => $guard->loginToken()];

    expect(admits($server, $post, $signedIn, $guard))->toBe($admitted);
    // A signed-in session's own page token still admits its login form.
    expect(admits($server, ['action' => $action, CsrfTokenIds::FIELD => $guard->pageToken()], $signedIn, $guard))->toBeTrue();
})->with('logins');

test('the container and the legacy guard share one manager configuration', function (): void {
    $kernel = new Kernel('test', true);
    $kernel->boot();
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $port = $container->get(RequestForgeryProtection::class);
        $legacy = guard();

        expect($port->isPageTokenValid($legacy->pageToken()))->toBeTrue()
            ->and($legacy->isPageTokenValid($port->pageToken()))->toBeTrue()
            ->and($port->loginToken())->toBe($legacy->loginToken());

        $manager = $container->get(CsrfTokenManagerInterface::class);
        expect($manager->isTokenValid(new CsrfToken(CsrfTokenIds::PAGE, $legacy->pageToken())))->toBeTrue()
            ->and($container->has(CsrfTokenManagerConfiguration::SESSION_MANAGER))->toBeTrue();

        // Symfony Forms keep their stateless IDs.
        expect($manager->getToken('asset_register')->getValue())->toBe('csrf-token');
    } finally {
        $kernel->shutdown();
    }
});

test('without symfony csrf protection the container is left alone', function (): void {
    $container = new ContainerBuilder();
    $container->setDefinition('security.csrf.token_storage', new Definition(SessionTokenStorage::class));

    CsrfTokenManagerConfiguration::register($container);

    expect($container->hasDefinition(CsrfTokenManagerConfiguration::SESSION_MANAGER))->toBeFalse()
        ->and($container->getDefinition('security.csrf.token_storage')->getClass())->toBe(SessionTokenStorage::class);
});

test('framework configuration lists every stateless id and no session bound one', function (): void {
    $config = Yaml::parseFile(dirname(__DIR__, 3) . '/config/packages/framework.yaml');
    $stateless = $config['framework']['csrf_protection']['stateless_token_ids'];

    foreach (CsrfTokenIds::STATELESS as $id) {
        expect($stateless)->toContain($id);
    }
    foreach ([CsrfTokenIds::PAGE, CsrfTokenIds::PASSWORD_CHANGE, CsrfTokenIds::TWO_FACTOR] as $id) {
        expect($stateless)->not->toContain($id);
    }
    expect($stateless)->toBe(array_values(array_unique($stateless)));
});

// An ID the list omits falls through to the session-bound manager, which has
// no session inside the kernel, so the form's own token is refused with 422.
test('every symfony form token id is listed as stateless', function (): void {
    $root = dirname(__DIR__, 3);
    $stateless = Yaml::parseFile($root . '/config/packages/framework.yaml')['framework']['csrf_protection']['stateless_token_ids'];
    $found = 0;
    foreach (['src', 'templates'] as $directory) {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = file_get_contents($file->getPathname());
            expect($source)->toBeString();
            // 'csrf_token_id' => 'id', a create/edit ternary of two IDs, an ID prefix joined to a route value, and Twig's csrf_token('id').
            preg_match_all("/'csrf_token_id' => ([^,\\]\\n]+)|csrf_token\\('([a-z_]+)'\\)/", $source, $uses, PREG_SET_ORDER);
            foreach ($uses as $use) {
                preg_match_all("/'([a-z_-]+)'( \\.)?/", $use[1] !== '' ? $use[1] : "'" . $use[2] . "'", $ids, PREG_SET_ORDER);
                foreach ($ids as $id) {
                    // The page, password-change and second-factor tokens are session-bound on purpose.
                    if (in_array($id[1], [CsrfTokenIds::PAGE, CsrfTokenIds::PASSWORD_CHANGE, CsrfTokenIds::TWO_FACTOR], true)) {
                        continue;
                    }
                    $found++;
                    $listed = isset($id[2]) ? array_filter($stateless, static fn(string $known): bool => str_starts_with($known, $id[1])) !== [] : in_array($id[1], $stateless, true);
                    expect($listed)->toBeTrue($id[1] . ' in ' . $file->getPathname());
                }
            }
        }
    }
    expect($found)->toBeGreaterThan(80);
});

// Remember-me, Basic and guest sign-ins change the session ID through the
// transition session, not cacti_session_regenerate(); a token issued to
// the anonymous session must not survive either path.
test('a sign in session id change expires the earlier page token', function (): void {
    isolated(function (): void {
        require_once dirname(__DIR__, 3) . '/include/csrf.php';
        require_once dirname(__DIR__, 3) . '/lib/functions.php';

        $before = kadupul_csrf_token();
        expect(admits([], [CsrfTokenIds::FIELD => $before]))->toBeTrue()
            ->and((new NativeAuthenticationTransitionSession())->regenerate())->toBeTrue()
            ->and(admits([], [CsrfTokenIds::FIELD => $before]))->toBeFalse()
            ->and(admits([], [CsrfTokenIds::FIELD => kadupul_csrf_token()]))->toBeTrue();

        $before = kadupul_csrf_token();
        cacti_session_regenerate();
        expect(admits([], [CsrfTokenIds::FIELD => $before]))->toBeFalse();
    });
});

test('the stored token lives in the native session namespace', function (): void {
    isolated(function (): void {
        $_SESSION = [];
        guard()->pageToken();
        \PHPUnit\Framework\Assert::assertArrayHasKey('_csrf', $_SESSION);
        \PHPUnit\Framework\Assert::assertArrayHasKey(CsrfTokenIds::PAGE, $_SESSION['_csrf']);
    });
});
