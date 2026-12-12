<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Symfony\IdentityAccess;

use Kadupul\IdentityAccess\Application\Command\AdmitLocalLogin;
use Kadupul\IdentityAccess\Application\Command\LocalLoginAdmission;
use Kadupul\IdentityAccess\Application\Port\LocalPasswordAccount;
use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Application\Port\LoginRateLimitDecision;
use Kadupul\IdentityAccess\Application\Port\LoginRateLimiter;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Domain\AuthenticationLogResult;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Domain\PasswordComplexity;
use Kadupul\IdentityAccess\Domain\Policy\PasswordComplexityPolicy;
use Kadupul\IdentityAccess\Domain\User;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\AccountUser;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\ClientAddress;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Event\LoginFormEvent;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LocalLoginAuthenticator;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LoginRedirect;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LoginThrottlingLimiter;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LoginTimingFloor;
use Kadupul\Platform\Contract\InstallationPaths;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

final class SignInComponentsTest extends TestCase
{
    /** @return iterable<string, array{mixed, int}> */
    public static function floors(): iterable
    {
        yield 'unset' => [null, 1000];
        yield 'below the minimum' => [200, 1000];
        yield 'above the maximum' => [600000, 1000];
        yield 'not a number' => ['slow', 1000];
        yield 'raised by the packager' => ['2500', 2500];
    }

    #[DataProvider('floors')]
    public function testTheTimingFloorKeepsTheLegacyRange(mixed $configured, int $expected): void
    {
        $floor = new LoginTimingFloor($this->configuration($configured === null ? [] : ['auth_login_timing_floor_ms' => $configured]));

        self::assertSame($expected, $floor->floorMilliseconds());
    }

    public function testTheTimingFloorHoldsOnceAndOnlyAfterItStarted(): void
    {
        $floor = new LoginTimingFloor($this->configuration([]));
        $request = new Request();

        $started = hrtime(true);
        $floor->hold($request);
        self::assertLessThan(100, (hrtime(true) - $started) / 1e6, 'no clock, no wait');

        $floor->start($request);
        $floor->hold($request);
        self::assertGreaterThanOrEqual(1000, (hrtime(true) - $started) / 1e6);
        $again = hrtime(true);
        $floor->hold($request);
        self::assertLessThan(100, (hrtime(true) - $again) / 1e6, 'the clock is consumed');
        self::assertSame(-2048, LoginTimingFloor::getSubscribedEvents()[\Symfony\Component\Security\Http\Event\LoginFailureEvent::class][1]);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>, ?string}> */
    public static function addresses(): iterable
    {
        yield 'direct peer' => [[], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1'], '192.0.2.10'];
        yield 'invalid peer' => [[], ['REMOTE_ADDR' => 'nonsense'], null];
        yield 'trusted proxy and header' => [['proxy_trusted_addresses' => ['192.0.2.10'], 'proxy_headers' => ['HTTP_X_FORWARDED_FOR']], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => ' 198.51.100.1 '], '198.51.100.1'];
        yield 'trusted proxy, two headers' => [['proxy_trusted_addresses' => ['192.0.2.10'], 'proxy_headers' => ['HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP']], ['REMOTE_ADDR' => '192.0.2.10'], null];
        yield 'trusted proxy, unknown header' => [['proxy_trusted_addresses' => ['192.0.2.10'], 'proxy_headers' => ['HTTP_X_EVIL']], ['REMOTE_ADDR' => '192.0.2.10'], null];
        yield 'trusted proxy, address list' => [['proxy_trusted_addresses' => ['192.0.2.10'], 'proxy_headers' => ['HTTP_X_FORWARDED_FOR']], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1, 203.0.113.9'], null];
        yield 'untrusted proxy' => [['proxy_trusted_addresses' => ['bogus', '192.0.2.99'], 'proxy_headers' => ['HTTP_X_FORWARDED_FOR']], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1'], '192.0.2.10'];
    }

    /**
     * @param array<string, mixed> $configuration
     * @param array<string, string> $server
     */
    #[DataProvider('addresses')]
    public function testTheClientAddressTrustsOnlyAConfiguredProxy(array $configuration, array $server, ?string $expected): void
    {
        self::assertSame($expected, (new ClientAddress($this->configuration($configuration)))->of(new Request([], [], [], [], [], $server)));
    }

    public function testTheThrottleAsksTheLimiterForTheAddressAndTheSubmittedName(): void
    {
        $limiter = $this->createMock(LoginRateLimiter::class);
        $limiter->expects(self::exactly(2))->method('consume')->with('', 'admin', 0)
            ->willReturnOnConsecutiveCalls(LoginRateLimitDecision::allow(), LoginRateLimitDecision::deny(LoginRateLimitDecision::BUCKET_ACCOUNT, 42));
        $limiter->expects(self::once())->method('resetAccount')->with('admin', 0);
        $throttle = new LoginThrottlingLimiter($limiter, new ClientAddress($this->configuration([])));
        $request = new Request();
        $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, 'admin');

        self::assertTrue($throttle->consume($request)->isAccepted());
        self::assertFalse($request->attributes->has(LoginThrottlingLimiter::RETRY_AFTER_ATTRIBUTE));
        self::assertFalse($throttle->consume($request)->isAccepted());
        self::assertSame(42, $request->attributes->get(LoginThrottlingLimiter::RETRY_AFTER_ATTRIBUTE));
        $throttle->reset($request);
    }

    /** @return iterable<string, array{int, bool, ?string, string}> */
    public static function landings(): iterable
    {
        yield 'referrer with a local target' => [1, true, '/kadupul/host.php?id=3', '/kadupul/host.php?id=3'];
        yield 'referrer with an absolute same-origin target' => [1, true, 'http://localhost/kadupul/tree.php', '/kadupul/tree.php'];
        yield 'referrer without a target' => [1, true, null, '/kadupul/index.php'];
        yield 'referrer to another host' => [1, true, '//evil.example/kadupul/', '/kadupul/index.php'];
        yield 'referrer outside the installation' => [1, false, '/other/index.php', '/kadupul/graph_view.php'];
        yield 'referrer to the logout' => [1, true, '/kadupul/logout.php', '/kadupul/index.php'];
        yield 'referrer with a backslash' => [1, true, '/kadupul\\index.php', '/kadupul/index.php'];
        yield 'console' => [2, true, '/kadupul/host.php', '/kadupul/index.php'];
        yield 'console without the realm' => [2, false, null, '/kadupul/graph_view.php'];
        yield 'graphs' => [3, true, null, '/kadupul/graph_view.php'];
        yield 'no landing page' => [4, true, null, '/kadupul/index.php'];
    }

    #[DataProvider('landings')]
    public function testTheLandingFollowsLoginOptions(int $option, bool $console, ?string $target, string $expected): void
    {
        $activity = $this->createStub(LoginActivity::class);
        $activity->method('loginOptions')->willReturn($option);
        $realms = $this->createStub(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturn($console);
        $request = Request::create('http://localhost/login', 'POST');
        $request->setSession(new Session(new MockArraySessionStorage()));
        if ($target !== null) {
            $request->getSession()->set('_security.main.target_path', $target);
        }

        $response = $this->redirect($activity, $realms)->afterLogin($request, $this->token($this->user(false)), 'main');

        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode());
        self::assertSame($expected, $response->headers->get('Location'));
        self::assertFalse($request->getSession()->has('_security.main.target_path'));
    }

    public function testAGuestAndAForcedChangeLandWhereLegacySentThem(): void
    {
        $request = Request::create('http://localhost/login', 'POST');
        $activity = $this->createStub(LoginActivity::class);
        $realms = $this->createStub(RealmAccessChecker::class);

        self::assertSame('/kadupul/graph_view.php', $this->redirect($activity, $realms)->afterLogin($request, $this->token($this->user(true)), 'main')->headers->get('Location'));
        $forced = $this->token($this->user(false));
        $forced->setAttribute(LocalLoginAuthenticator::PASSWORD_CHANGE_REQUIRED, true);
        self::assertSame('/route/identity_password', $this->redirect($activity, $realms)->afterLogin($request, $forced, 'main')->headers->get('Location'));
    }

    public function testLoginFormEventCollectsPluginMarkupAndAReplacement(): void
    {
        $event = new LoginFormEvent(new Request(), 'Login', [], null);
        $event->addBefore('<p>before</p>');
        $event->addAfter('<p>after</p>');
        self::assertSame(['<p>before</p>'], $event->before());
        self::assertSame(['<p>after</p>'], $event->after());
        self::assertNull($event->getResponse());

        $replacement = new Response('custom');
        $event->setResponse($replacement);
        self::assertSame($replacement, $event->getResponse());
        self::assertTrue($event->isPropagationStopped());
    }

    public function testAdmissionKeepsTheLegacyOrder(): void
    {
        $generation = CredentialGeneration::generate();
        $account = new LocalPasswordAccount(new User(5, 'eve', 0, $generation), 'hash', false, $generation);
        $locked = new LocalPasswordAccount(new User(5, 'eve', 0, $generation, passwordChangeAllowed: false), 'hash', false, $generation);
        $store = $this->createMock(PasswordCredentialStore::class);
        $store->method('complexityPolicy')->willReturn(new PasswordComplexityPolicy(true, 12, false, false, false));
        $store->expects(self::once())->method('requirePasswordChange')->with(5);
        $calls = [];
        $activity = $this->createStub(LoginActivity::class);
        $activity->method('forcesComplexityOnLogin')->willReturn(true);
        $activity->method('hasAnyAccess')->willReturnOnConsecutiveCalls(true, false, true);
        $activity->method('recordLastLogin')->willReturnCallback(static function (int $id) use (&$calls): void {
            $calls[] = 'lastlogin';
        });
        $activity->method('recordAttempt')->willReturnCallback(static function (string $name, int $id, AuthenticationLogResult $result) use (&$calls): void {
            $calls[] = $name . ':' . $id . ':' . $result->value;
        });
        $admit = new AdmitLocalLogin($store, new PasswordComplexity(), $activity);

        self::assertSame(LocalLoginAdmission::ComplexityDenied, $admit($locked, 'eve', 'short', '192.0.2.1'));
        self::assertSame([], $calls, 'a refused complexity check writes no success row');
        self::assertSame(LocalLoginAdmission::AdmittedPasswordChangeRequired, $admit($account, 'Eve', 'short', '192.0.2.1'));
        self::assertSame(LocalLoginAdmission::NoAccess, $admit($account, 'eve', 'long-enough-password', '192.0.2.1'));
        self::assertFalse(LocalLoginAdmission::NoAccess->isAdmitted());
        self::assertSame(LocalLoginAdmission::Admitted, $admit($account, 'eve', 'long-enough-password', '192.0.2.1'));
        self::assertTrue(LocalLoginAdmission::Admitted->isAdmitted());
        self::assertSame(['lastlogin', 'Eve:5:1', 'lastlogin', 'eve:5:1', 'lastlogin', 'eve:5:1'], $calls);
    }

    public function testUsernamesAreSanitizedAsAuthGetUsernameDid(): void
    {
        self::assertSame('admin', LocalLoginAuthenticator::normalizeUsername('admin'));
        self::assertSame('a b', LocalLoginAuthenticator::normalizeUsername("a\nb"));
        self::assertSame('admin', LocalLoginAuthenticator::normalizeUsername("ad'min"));
        self::assertSame('a b', LocalLoginAuthenticator::normalizeUsername('a<b'));
    }

    private function redirect(LoginActivity $activity, RealmAccessChecker $realms): LoginRedirect
    {
        $paths = $this->createStub(InstallationPaths::class);
        $paths->method('path')->willReturnCallback(static fn(string $path): string => '/kadupul/' . ltrim($path, '/'));
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn(string $route): string => '/route/' . $route);

        return new LoginRedirect($activity, $realms, $paths, $urls);
    }

    private function user(bool $guest): AccountUser
    {
        return new AccountUser(7, 'admin', 0, 'hash', true, false, $guest, CredentialGeneration::generate());
    }

    private function token(AccountUser $user): PostAuthenticationToken
    {
        return new PostAuthenticationToken($user, 'main', $user->getRoles());
    }

    /** @param array<string, mixed> $values */
    private function configuration(array $values): LegacyConfiguration
    {
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn($values);

        return $configuration;
    }
}
