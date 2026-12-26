<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\SignInComponents;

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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

dataset('floors', function (): iterable {
    yield 'unset' => [null, 1000];
    yield 'below the minimum' => [200, 1000];
    yield 'above the maximum' => [600000, 1000];
    yield 'not a number' => ['slow', 1000];
    yield 'raised by the packager' => ['2500', 2500];
});

test('the timing floor keeps the legacy range', function (mixed $configured, int $expected): void {
    $floor = new LoginTimingFloor(configuration($configured === null ? [] : ['auth_login_timing_floor_ms' => $configured]));

    expect($floor->floorMilliseconds())->toBe($expected);
})->with('floors');

test('the timing floor holds once and only after it started', function (): void {
    $floor = new LoginTimingFloor(configuration([]));
    $request = new Request();

    $started = hrtime(true);
    $floor->hold($request);
    expect((hrtime(true) - $started) / 1e6)->toBeLessThan(100, 'no clock, no wait');

    $floor->start($request);
    $floor->hold($request);
    expect((hrtime(true) - $started) / 1e6)->toBeGreaterThanOrEqual(1000);
    $again = hrtime(true);
    $floor->hold($request);
    expect((hrtime(true) - $again) / 1e6)->toBeLessThan(100, 'the clock is consumed')
        ->and(LoginTimingFloor::getSubscribedEvents()[\Symfony\Component\Security\Http\Event\LoginFailureEvent::class][1])->toBe(-2048);
});

dataset('addresses', function (): iterable {
    yield 'direct peer' => [[], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1'], '192.0.2.10'];
    yield 'invalid peer' => [[], ['REMOTE_ADDR' => 'nonsense'], null];
    yield 'trusted proxy and header' => [['proxy_trusted_addresses' => ['192.0.2.10'], 'proxy_headers' => ['HTTP_X_FORWARDED_FOR']], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => ' 198.51.100.1 '], '198.51.100.1'];
    yield 'trusted proxy, two headers' => [['proxy_trusted_addresses' => ['192.0.2.10'], 'proxy_headers' => ['HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP']], ['REMOTE_ADDR' => '192.0.2.10'], null];
    yield 'trusted proxy, unknown header' => [['proxy_trusted_addresses' => ['192.0.2.10'], 'proxy_headers' => ['HTTP_X_EVIL']], ['REMOTE_ADDR' => '192.0.2.10'], null];
    yield 'trusted proxy, address list' => [['proxy_trusted_addresses' => ['192.0.2.10'], 'proxy_headers' => ['HTTP_X_FORWARDED_FOR']], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1, 203.0.113.9'], null];
    yield 'untrusted proxy' => [['proxy_trusted_addresses' => ['bogus', '192.0.2.99'], 'proxy_headers' => ['HTTP_X_FORWARDED_FOR']], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1'], '192.0.2.10'];
});

test('the client address trusts only a configured proxy', function (array $configuration, array $server, ?string $expected): void {
    expect((new ClientAddress(configuration($configuration)))->of(new Request([], [], [], [], [], $server)))->toBe($expected);
})->with('addresses');

test('the throttle asks the limiter for the address and the submitted name', function (): void {
    $limiter = $this->createMock(LoginRateLimiter::class);
    $limiter->expects($this->exactly(2))->method('consume')->with('', 'admin', 0)
        ->willReturnOnConsecutiveCalls(LoginRateLimitDecision::allow(), LoginRateLimitDecision::deny(LoginRateLimitDecision::BUCKET_ACCOUNT, 42));
    $limiter->expects($this->once())->method('resetAccount')->with('admin', 0);
    $throttle = new LoginThrottlingLimiter($limiter, new ClientAddress(configuration([])));
    $request = new Request();
    $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, 'admin');

    expect($throttle->consume($request)->isAccepted())->toBeTrue()
        ->and($request->attributes->has(LoginThrottlingLimiter::RETRY_AFTER_ATTRIBUTE))->toBeFalse()
        ->and($throttle->consume($request)->isAccepted())->toBeFalse()
        ->and($request->attributes->get(LoginThrottlingLimiter::RETRY_AFTER_ATTRIBUTE))->toBe(42);
    $throttle->reset($request);
});

dataset('landings', function (): iterable {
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
});

test('the landing follows login options', function (int $option, bool $console, ?string $target, string $expected): void {
    $activity = $this->createStub(LoginActivity::class);
    $activity->method('loginOptions')->willReturn($option);
    $realms = $this->createStub(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturn($console);
    $request = Request::create('http://localhost/login', 'POST');
    $request->setSession(new Session(new MockArraySessionStorage()));
    if ($target !== null) {
        $request->getSession()->set('_security.main.target_path', $target);
    }

    $response = redirect($activity, $realms)->afterLogin($request, token(user(false)), 'main');

    expect($response->getStatusCode())->toBe(Response::HTTP_SEE_OTHER)
        ->and($response->headers->get('Location'))->toBe($expected)
        ->and($request->getSession()->has('_security.main.target_path'))->toBeFalse();
})->with('landings');

test('a guest and a forced change land where legacy sent them', function (): void {
    $request = Request::create('http://localhost/login', 'POST');
    $activity = $this->createStub(LoginActivity::class);
    $realms = $this->createStub(RealmAccessChecker::class);

    expect(redirect($activity, $realms)->afterLogin($request, token(user(true)), 'main')->headers->get('Location'))->toBe('/kadupul/graph_view.php');
    $forced = token(user(false));
    $forced->setAttribute(LocalLoginAuthenticator::PASSWORD_CHANGE_REQUIRED, true);
    expect(redirect($activity, $realms)->afterLogin($request, $forced, 'main')->headers->get('Location'))->toBe('/route/identity_password');
});

test('login form event collects plugin markup and a replacement', function (): void {
    $event = new LoginFormEvent(new Request(), 'Login', [], null);
    $event->addBefore('<p>before</p>');
    $event->addAfter('<p>after</p>');
    expect($event->before())->toBe(['<p>before</p>'])
        ->and($event->after())->toBe(['<p>after</p>'])
        ->and($event->getResponse())->toBeNull();

    $replacement = new Response('custom');
    $event->setResponse($replacement);
    expect($event->getResponse())->toBe($replacement)
        ->and($event->isPropagationStopped())->toBeTrue();
});

test('admission keeps the legacy order', function (): void {
    $generation = CredentialGeneration::generate();
    $account = new LocalPasswordAccount(new User(5, 'eve', 0, $generation), 'hash', false, $generation);
    $locked = new LocalPasswordAccount(new User(5, 'eve', 0, $generation, passwordChangeAllowed: false), 'hash', false, $generation);
    $store = $this->createMock(PasswordCredentialStore::class);
    $store->method('complexityPolicy')->willReturn(new PasswordComplexityPolicy(true, 12, false, false, false));
    $store->expects($this->once())->method('requirePasswordChange')->with(5);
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

    expect($admit($locked, 'eve', 'short', '192.0.2.1'))->toBe(LocalLoginAdmission::ComplexityDenied)
        ->and($calls)->toBe([], 'a refused complexity check writes no success row')
        ->and($admit($account, 'Eve', 'short', '192.0.2.1'))->toBe(LocalLoginAdmission::AdmittedPasswordChangeRequired)
        ->and($admit($account, 'eve', 'long-enough-password', '192.0.2.1'))->toBe(LocalLoginAdmission::NoAccess)
        ->and(LocalLoginAdmission::NoAccess->isAdmitted())->toBeFalse()
        ->and($admit($account, 'eve', 'long-enough-password', '192.0.2.1'))->toBe(LocalLoginAdmission::Admitted)
        ->and(LocalLoginAdmission::Admitted->isAdmitted())->toBeTrue()
        ->and($calls)->toBe(['lastlogin', 'Eve:5:1', 'lastlogin', 'eve:5:1', 'lastlogin', 'eve:5:1']);
});

test('usernames are sanitized as auth get username did', function (): void {
    expect(LocalLoginAuthenticator::normalizeUsername('admin'))->toBe('admin')
        ->and(LocalLoginAuthenticator::normalizeUsername("a\nb"))->toBe('a b')
        ->and(LocalLoginAuthenticator::normalizeUsername("ad'min"))->toBe('admin')
        ->and(LocalLoginAuthenticator::normalizeUsername('a<b'))->toBe('a b');
});

function redirect(LoginActivity $activity, RealmAccessChecker $realms): LoginRedirect
{
    $paths = test()->createStub(InstallationPaths::class);
    $paths->method('path')->willReturnCallback(static fn(string $path): string => '/kadupul/' . ltrim($path, '/'));
    $urls = test()->createStub(UrlGeneratorInterface::class);
    $urls->method('generate')->willReturnCallback(static fn(string $route): string => '/route/' . $route);

    return new LoginRedirect($activity, $realms, $paths, $urls);
}

function user(bool $guest): AccountUser
{
    return new AccountUser(7, 'admin', 0, 'hash', true, false, $guest, CredentialGeneration::generate());
}

function token(AccountUser $user): PostAuthenticationToken
{
    return new PostAuthenticationToken($user, 'main', $user->getRoles());
}

/** @param array<string, mixed> $values */
function configuration(array $values): LegacyConfiguration
{
    $configuration = test()->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn($values);

    return $configuration;
}
