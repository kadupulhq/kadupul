<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform;

use Kadupul\IdentityAccess\Infrastructure\Legacy\NativeAuthenticationTransitionSession;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\RequestForgeryProtection;
use Kadupul\Platform\Infrastructure\Legacy\LegacyRequestForgeryGuard;
use Kadupul\Platform\Infrastructure\Symfony\Csrf\CsrfTokenIds;
use Kadupul\Platform\Infrastructure\Symfony\Csrf\CsrfTokenManagerConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;
use Symfony\Component\Yaml\Yaml;

/**
 * The legacy bootstrap's CSRF decision and the container's token manager.
 * docs/migrations/csrf-symfony.md describes the scheme.
 */
final class RequestForgeryProtectionTest extends TestCase
{
    protected function setUp(): void
    {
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
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    private static function guard(Request $request = new Request()): RequestForgeryProtection
    {
        return LegacyRequestForgeryGuard::create($request);
    }

    /** @param array<string, mixed> $server @param array<string, mixed> $post */
    private static function admits(array $server, array $post, bool $signedIn = true, ?RequestForgeryProtection $protection = null): bool
    {
        return LegacyRequestForgeryGuard::admits(['REQUEST_METHOD' => 'POST'] + $server, $post, $signedIn, $protection ?? self::guard());
    }

    public function testAValidPageTokenIsAdmittedFromTheFieldTheHeaderOrTheDeprecatedField(): void
    {
        $token = self::guard()->pageToken();

        self::assertTrue(self::admits([], [CsrfTokenIds::FIELD => $token]));
        self::assertTrue(self::admits(['HTTP_X_CSRF_TOKEN' => $token], []));
        self::assertTrue(self::admits([], [CsrfTokenIds::LEGACY_FIELD => $token]));
        // Each render is randomized, but every rendering of the token is valid.
        self::assertNotSame($token, self::guard()->pageToken());
        self::assertTrue(self::admits([], [CsrfTokenIds::FIELD => self::guard()->pageToken()]));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function refused(): iterable
    {
        yield 'missing' => [[], ['action' => 'save']];
        yield 'empty' => [[], [CsrfTokenIds::FIELD => '']];
        yield 'wrong' => [[], [CsrfTokenIds::FIELD => 'not-a-token']];
        yield 'malformed three-part' => [[], [CsrfTokenIds::FIELD => 'a.b.c']];
        yield 'array' => [[], [CsrfTokenIds::FIELD => ['x']]];
        yield 'nested legacy array' => [[], [CsrfTokenIds::LEGACY_FIELD => ['a' => ['b' => 'c']]]];
        yield 'csrf-magic format' => [[], [CsrfTokenIds::LEGACY_FIELD => 'sid:0123456789abcdef,1700000000']];
        yield 'stateless marker on a page' => [[], [CsrfTokenIds::FIELD => 'csrf-token', 'action' => 'save']];
        yield 'empty header hides a body token' => [['HTTP_X_CSRF_TOKEN' => ''], [CsrfTokenIds::FIELD => 'VALID']];
    }

    /** @param array<string, mixed> $server @param array<string, mixed> $post */
    #[DataProvider('refused')]
    public function testAnUnsafeRequestWithoutAValidTokenIsRefused(array $server, array $post): void
    {
        $valid = self::guard()->pageToken();
        array_walk_recursive($post, static function (mixed &$value) use ($valid): void {
            $value = $value === 'VALID' ? $valid : $value;
        });

        self::assertFalse(self::admits($server, $post));
    }

    public function testATokenFromAnotherSessionOrBeforeAResetIsExpired(): void
    {
        $guard = self::guard();
        $old = $guard->pageToken();
        $guard->resetPageToken();
        self::assertFalse(self::admits([], [CsrfTokenIds::FIELD => $old]));
        self::assertTrue(self::admits([], [CsrfTokenIds::FIELD => $guard->pageToken()]));

        $other = $guard->pageToken();
        $_SESSION = [];
        self::assertFalse(self::admits([], [CsrfTokenIds::FIELD => $other]));
    }

    public function testQueryParametersAreNeverRead(): void
    {
        $token = self::guard()->pageToken();
        $_GET[CsrfTokenIds::FIELD] = $token;
        try {
            self::assertFalse(self::admits(['QUERY_STRING' => '_csrf_token=' . $token], []));
        } finally {
            unset($_GET[CsrfTokenIds::FIELD]);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function methods(): iterable
    {
        foreach (['GET', 'HEAD', 'OPTIONS', 'TRACE', 'get'] as $method) {
            yield $method => [$method, true];
        }
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'PROPFIND', 'post', ''] as $method) {
            yield $method === '' ? 'empty' : $method => [$method, false];
        }
    }

    #[DataProvider('methods')]
    public function testOnlySafeMethodsPassWithoutAToken(string $method, bool $admitted): void
    {
        self::assertSame($admitted, LegacyRequestForgeryGuard::admits(['REQUEST_METHOD' => $method], [], true, self::guard()));
        $token = self::guard()->pageToken();
        self::assertTrue(LegacyRequestForgeryGuard::admits(['REQUEST_METHOD' => $method], [CsrfTokenIds::FIELD => $token], true, self::guard()));
    }

    /** @return iterable<string, array{array<string, string>, bool, string, bool}> */
    public static function logins(): iterable
    {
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
    }

    /** @param array<string, string> $server */
    #[DataProvider('logins')]
    public function testTheLoginTokenNeedsSameOriginEvidenceAndNoSignedInSession(array $server, bool $signedIn, string $action, bool $admitted): void
    {
        $request = new Request([], ['action' => $action], [], [], [], ['REQUEST_METHOD' => 'POST'] + $server);
        $guard = self::guard($request);
        $post = ['action' => $action, CsrfTokenIds::FIELD => $guard->loginToken()];

        self::assertSame($admitted, self::admits($server, $post, $signedIn, $guard));
        // A signed-in session's own page token still admits its login form.
        self::assertTrue(self::admits($server, ['action' => $action, CsrfTokenIds::FIELD => $guard->pageToken()], $signedIn, $guard));
    }

    public function testTheContainerAndTheLegacyGuardShareOneManagerConfiguration(): void
    {
        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            $container = $kernel->getContainer()->get('test.service_container');
            $port = $container->get(RequestForgeryProtection::class);
            $legacy = self::guard();

            self::assertTrue($port->isPageTokenValid($legacy->pageToken()));
            self::assertTrue($legacy->isPageTokenValid($port->pageToken()));
            self::assertSame($legacy->loginToken(), $port->loginToken());

            $manager = $container->get(CsrfTokenManagerInterface::class);
            self::assertTrue($manager->isTokenValid(new CsrfToken(CsrfTokenIds::PAGE, $legacy->pageToken())));
            self::assertTrue($container->has(CsrfTokenManagerConfiguration::SESSION_MANAGER));

            // Symfony Forms keep their stateless IDs.
            self::assertSame('csrf-token', $manager->getToken('asset_register')->getValue());
        } finally {
            $kernel->shutdown();
        }
    }

    public function testWithoutSymfonyCsrfProtectionTheContainerIsLeftAlone(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('security.csrf.token_storage', new Definition(SessionTokenStorage::class));

        CsrfTokenManagerConfiguration::register($container);

        self::assertFalse($container->hasDefinition(CsrfTokenManagerConfiguration::SESSION_MANAGER));
        self::assertSame(SessionTokenStorage::class, $container->getDefinition('security.csrf.token_storage')->getClass());
    }

    public function testFrameworkConfigurationListsEveryStatelessIdAndNoSessionBoundOne(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 3) . '/config/packages/framework.yaml');
        $stateless = $config['framework']['csrf_protection']['stateless_token_ids'];

        foreach (CsrfTokenIds::STATELESS as $id) {
            self::assertContains($id, $stateless);
        }
        foreach ([CsrfTokenIds::PAGE, CsrfTokenIds::PASSWORD_CHANGE, CsrfTokenIds::TWO_FACTOR] as $id) {
            self::assertNotContains($id, $stateless);
        }
        self::assertSame(array_values(array_unique($stateless)), $stateless);
    }

    /**
     * An ID the list omits falls through to the session-bound manager, which has
     * no session inside the kernel, so the form's own token is refused with 422.
     */
    public function testEverySymfonyFormTokenIdIsListedAsStateless(): void
    {
        $root = dirname(__DIR__, 3);
        $stateless = Yaml::parseFile($root . '/config/packages/framework.yaml')['framework']['csrf_protection']['stateless_token_ids'];
        $found = 0;
        foreach (['src', 'templates'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $source = file_get_contents($file->getPathname());
                self::assertIsString($source);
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
                        self::assertTrue($listed, $id[1] . ' in ' . $file->getPathname());
                    }
                }
            }
        }
        self::assertGreaterThan(80, $found);
    }

    /**
     * Remember-me, Basic and guest sign-ins change the session ID through the
     * transition session, not cacti_session_regenerate(); a token issued to
     * the anonymous session must not survive either path.
     */
    #[RunInSeparateProcess]
    public function testASignInSessionIdChangeExpiresTheEarlierPageToken(): void
    {
        require_once dirname(__DIR__, 3) . '/include/csrf.php';
        require_once dirname(__DIR__, 3) . '/lib/functions.php';

        $before = kadupul_csrf_token();
        self::assertTrue(self::admits([], [CsrfTokenIds::FIELD => $before]));
        self::assertTrue((new NativeAuthenticationTransitionSession())->regenerate());
        self::assertFalse(self::admits([], [CsrfTokenIds::FIELD => $before]));
        self::assertTrue(self::admits([], [CsrfTokenIds::FIELD => kadupul_csrf_token()]));

        $before = kadupul_csrf_token();
        cacti_session_regenerate();
        self::assertFalse(self::admits([], [CsrfTokenIds::FIELD => $before]));
    }

    #[RunInSeparateProcess]
    public function testTheStoredTokenLivesInTheNativeSessionNamespace(): void
    {
        $_SESSION = [];
        self::guard()->pageToken();
        self::assertArrayHasKey('_csrf', $_SESSION);
        self::assertArrayHasKey(CsrfTokenIds::PAGE, $_SESSION['_csrf']);
    }
}
