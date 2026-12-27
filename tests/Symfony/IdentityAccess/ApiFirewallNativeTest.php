<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\ApiFirewallNative;

use Kadupul\IdentityAccess\Application\Command\IssueApiToken;
use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\SecurityActor;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiTokenSecret;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Tests\IdentityAccess\NativeFirewallTestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

// ADR 0016: bearer tokens on the /v1 firewall. A probe controller stands in
// for the REST resources: a request that names its controller skips only the
// router, so the firewall, access rules and error responses are the real ones.

abstract class ApiFirewallFixture extends NativeFirewallTestCase
{
    protected const array TABLES = [...parent::TABLES, 'user_api_token'];
    protected const int NOW = 1_800_000_000;
    protected int $time = self::NOW;
    private int $issued = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturnCallback(fn(): \DateTimeImmutable => new \DateTimeImmutable('@' . $this->time));
        $this->container->set(Clock::class, $clock);
        // Every line for the application log, at debug level.
        $this->setting('log_verbosity', '5');
        $this->setting('path_cactilog', sys_get_temp_dir() . '/cacti.log');
        $files = $this->createStub(Filesystem::class);
        $files->method('appendToFile')->willReturnCallback(function (string $file, string $line): void {
            $this->log[] = $line;
        });
        $this->container->set(LegacyOperatorLog::class, new LegacyOperatorLog(sys_get_temp_dir(), $files, new NativeClock()));
        $pool = $this->container->get('cache.api_rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
        $pool->clear();
        $this->addUser(2, 'viewer', []);
    }

    protected function issue(int $userId = 1, int $days = 30): string
    {
        // Built from the container's own ports: no route issues tokens here.
        $issue = new IssueApiToken($this->container->get(PasswordCredentialStore::class), $this->container->get(ApiTokenStore::class), $this->container->get(Clock::class), $this->createStub(AuditTrail::class));

        return $issue($userId, 'test ' . ++$this->issued, $days, $userId)->secret->reveal();
    }

    /** @param array<string, string> $server */
    protected function api(?string $token, ?\Closure $controller = null, array $server = [], string $uri = '/v1/probe'): Response
    {
        $request = Request::create((isset($server['HTTPS']) ? 'https' : 'http') . '://localhost' . $uri, 'GET', [], $this->cookies, [], $server
            + ($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]) + ['REMOTE_ADDR' => '192.0.2.1']);
        $request->attributes->set('_controller', $controller ?? fn(): Response => new JsonResponse(['actor' => $this->container->get(SecurityActor::class)->current()?->id]));
        $this->response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $this->response);

        return $this->response;
    }

    protected function assertRefusal(int $code, string $status, ?Response $response = null): void
    {
        $response ??= $this->response();
        $body = json_decode((string) $response->getContent(), true);
        expect($response->getStatusCode())->toBe($code, (string) $response->getContent())
            ->and($body)->toHaveKey('error')
            ->and(array_keys($body['error']))->toBe(['code', 'message', 'status'])
            ->and($body['error']['code'])->toBe($code)
            ->and($body['error']['status'])->toBe($status)
            ->and($response->headers->get('Content-Type'))->toBe('application/json')
            ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($response->headers->get('WWW-Authenticate') !== null)->toBe($code === 401);
    }
}

uses(ApiFirewallFixture::class);

test('a token signs its account in for one request', function (): void {
    $token = $this->issue();

    $this->api($token);
    expect($this->response()->getStatusCode())->toBe(200)
        ->and((string) $this->response()->getContent())->toBe('{"actor":1}')
        ->and($this->response()->headers->getCookies())->toBe([]);

    $this->api(null);
    $this->assertRefusal(401, 'UNAUTHENTICATED');
});

test('a use is recorded', function (): void {
    $this->api($this->issue());

    expect((int) $this->database->fetchOne('SELECT last_used FROM user_api_token'))->toBe(ApiFirewallFixture::NOW);
});

dataset('credentials that do not work', function (): iterable {
    yield 'malformed' => [fn(): string => 'nonsense'];
    yield 'unknown' => [fn(): string => ApiTokenSecret::generate()->reveal()];
    yield 'uppercase' => [fn(): string => strtoupper($this->issue())];
    yield 'expired' => [function (): string {
        $token = $this->issue(days: 1);
        $this->time += 86400;

        return $token;
    }];
    yield 'revoked' => [function (): string {
        $token = $this->issue();
        expect($this->container->get(ApiTokenStore::class)->revoke(1, (int) $this->database->fetchOne('SELECT id FROM user_api_token'), $this->time))->toBeTrue();

        return $token;
    }];
    foreach ([
        'locked account' => "UPDATE user_auth SET locked = 'on' WHERE id = 1",
        'disabled account' => "UPDATE user_auth SET enabled = '' WHERE id = 1",
        'deleted account' => 'DELETE FROM user_auth WHERE id = 1',
        'guest account by name' => "INSERT INTO settings (name, value) VALUES ('guest_user', 'admin')",
        'guest account by id' => "INSERT INTO settings (name, value) VALUES ('guest_user', '1')",
        'account that must change its password' => "UPDATE user_auth SET must_change_password = 'on' WHERE id = 1",
        'changed password' => "UPDATE user_auth SET password = 'replaced' WHERE id = 1",
        'web authentication turned off' => "UPDATE settings SET value = '0' WHERE name = 'auth_method'",
        'signed out everywhere' => "INSERT INTO settings_user (user_id, name, value) SELECT id, 'auth_credential_generation', CONCAT(SHA2(password, 256), ':', REPEAT('a', 64)) FROM user_auth WHERE id = 1",
    ] as $name => $sql) {
        yield $name => [function () use ($sql): string {
            $token = $this->issue();
            expect($this->api($token)->getStatusCode())->toBe(200);
            $this->database->executeStatement($sql);

            return $token;
        }];
    }
});

test('every unusable token gets the same refusal', function (\Closure $token): void {
    $value = $token->call($this);

    $this->api($value);
    $this->assertRefusal(401, 'UNAUTHENTICATED');
    $body = (string) $this->response()->getContent();
    $this->api(ApiTokenSecret::generate()->reveal());

    expect((string) $this->response()->getContent())->toBe($body)
        ->and($body)->not->toContain($value)
        ->and(implode("\n", $this->log))->not->toContain($value);
})->with('credentials that do not work');

test('a token is read only from the authorization header', function (): void {
    $this->api(null, uri: '/v1/probe?access_token=' . $this->issue());

    $this->assertRefusal(401, 'UNAUTHENTICATED');
});

test('contracts on /v1 answer for the token and never for a session', function (): void {
    $console = fn(): Response => new JsonResponse(['actor' => $this->container->get(ConsoleAccess::class)->consoleActor()?->id]);
    $this->cookies = ['Cacti' => str_repeat('s', 32)];
    $_COOKIE['Cacti'] = $this->cookies['Cacti'];

    try {
        expect((string) $this->api($this->issue(1), $console)->getContent())->toBe('{"actor":1}')
            // Account 2 holds no console realm; a session must not lend it one.
            ->and((string) $this->api($this->issue(2), $console)->getContent())->toBe('{"actor":null}')
            ->and(session_id())->toBe('');
        $this->api(null, $console);
        $this->assertRefusal(401, 'UNAUTHENTICATED');
    } finally {
        unset($_COOKIE['Cacti']);
    }
});

test('voters decide from the realms of the token account', function (): void {
    $granted = fn(): Response => new JsonResponse($this->container->get('security.authorization_checker')->isGranted('KADUPUL_REALM_8'));

    expect((string) $this->api($this->issue(1), $granted)->getContent())->toBe('true')
        ->and((string) $this->api($this->issue(2), $granted)->getContent())->toBe('false');
});

test('a site that requires HTTPS takes no token over HTTP', function (): void {
    $token = $this->issue();
    $this->setting('force_https', 'on');

    $this->api($token);
    $this->assertRefusal(403, 'PERMISSION_DENIED');
    $body = (string) $this->response()->getContent();
    expect((string) $this->api('nonsense')->getContent())->toBe($body)
        ->and($this->database->fetchOne('SELECT last_used FROM user_api_token'))->toBeNull()
        ->and($this->api($token, server: ['HTTPS' => 'on'])->getStatusCode())->toBe(200);
});

test('a denied request is a 403 envelope', function (): void {
    $this->api($this->issue(), fn(): Response => throw new AccessDeniedException());

    $this->assertRefusal(403, 'PERMISSION_DENIED');
});

test('an unknown resource is a 404 envelope', function (): void {
    $this->request('GET', '/v1/nothing-here');

    $this->assertRefusal(404, 'NOT_FOUND');
});

test('an HTTP error keeps its headers', function (): void {
    // Symfony stores a delay in seconds as an integer.
    $this->api($this->issue(), fn(): Response => throw new ServiceUnavailableHttpException(30, 'secret detail'));

    $this->assertRefusal(503, 'UNAVAILABLE');
    expect($this->response()->headers->get('Retry-After'))->toBe('30')
        ->and((string) $this->response()->getContent())->not->toContain('secret detail');
});

test('other client errors keep their status', function (): void {
    $this->api($this->issue(), fn(): Response => throw new ConflictHttpException('secret detail'));

    $this->assertRefusal(409, 'INVALID_ARGUMENT');
});

test('an unexpected error shows no detail', function (): void {
    $this->api($this->issue(), fn(): Response => throw new \RuntimeException('secret detail'));

    $this->assertRefusal(500, 'INTERNAL');
    expect((string) $this->response()->getContent())->not->toContain('secret detail');
});

test('a token store that is down is a 503, not a refusal of the token', function (): void {
    $token = $this->issue();
    $this->database->executeStatement('DROP TABLE user_api_token');

    $this->api($token);
    $this->assertRefusal(503, 'UNAVAILABLE');
    expect($this->log)->not->toBe([])
        ->and(implode("\n", $this->log))->not->toContain($token);
});

test('failures from one address are limited, in either spelling of it', function (): void {
    for ($failure = 1; $failure <= 30; $failure++) {
        expect($this->api('nonsense', server: ['REMOTE_ADDR' => $failure % 2 === 0 ? '192.0.2.1' : '::ffff:192.0.2.1'])->getStatusCode())->toBe(401);
    }

    $this->api('nonsense');
    $this->assertRefusal(429, 'RESOURCE_EXHAUSTED');
    expect((int) $this->response()->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and($this->api('nonsense', server: ['REMOTE_ADDR' => '192.0.2.2'])->getStatusCode())->toBe(401)
        // A broken client must not lock out a working one behind the same address.
        ->and($this->api($this->issue())->getStatusCode())->toBe(200);
});

test('requests with one token are limited', function (): void {
    $token = $this->issue();
    for ($request = 1; $request <= 300; $request++) {
        if ($this->api($token)->getStatusCode() !== 200) {
            $this->fail('Request ' . $request . ' was refused.');
        }
    }

    $this->api($token);
    $this->assertRefusal(429, 'RESOURCE_EXHAUSTED');
    expect((int) $this->response()->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and($this->api($this->issue())->getStatusCode())->toBe(200);
});
