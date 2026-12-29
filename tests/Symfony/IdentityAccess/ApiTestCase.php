<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Kadupul\IdentityAccess\Application\Command\IssueApiToken;
use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** A kernel on the api firewall against MariaDB, and the tokens to call it with. */
abstract class ApiTestCase extends NativeFirewallTestCase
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
        $pool = $this->container->get('cache.api_rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
        $pool->clear();
    }

    protected function issue(int $userId = 1, int $days = 30): string
    {
        // Built from the container's own ports: no route issues tokens here.
        $issue = new IssueApiToken($this->container->get(PasswordCredentialStore::class), $this->container->get(ApiTokenStore::class), $this->container->get(Clock::class), $this->createStub(AuditTrail::class));

        return $issue($userId, 'test ' . ++$this->issued, $days, $userId)->secret->reveal();
    }

    /**
     * One request as an account, or without a token when the account is null.
     *
     * @return array<array-key, mixed> the decoded body
     */
    protected function get(string $uri, ?int $userId = 1, string $method = 'GET', string $accept = 'application/json', ?\Closure $controller = null): array
    {
        $request = Request::create('http://localhost' . $uri, $method, server: ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_ACCEPT' => $accept]
            + ($userId === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issue($userId)]));
        if ($controller !== null) {
            // A named controller skips only the router.
            $request->attributes->set('_controller', $controller);
        }
        $this->response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $this->response);
        $body = json_decode((string) $this->response->getContent(), true);

        return is_array($body) ? $body : [];
    }

    /** @param array<string, string> $violations message by field */
    protected function assertError(int $code, string $status, array $violations = []): void
    {
        $response = $this->response();
        $error = json_decode((string) $response->getContent(), true)['error'] ?? null;
        expect($response->getStatusCode())->toBe($code, (string) $response->getContent())
            ->and($error)->toBeArray()
            ->and(array_keys($error))->toBe(['code', 'message', 'status', ...($violations === [] ? [] : ['details'])])
            ->and($error['code'])->toBe($code)
            ->and($error['status'])->toBe($status)
            ->and($response->headers->get('Content-Type'))->toBe('application/json')
            ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($response->headers->get('WWW-Authenticate') !== null)->toBe($code === 401);
        if ($violations !== []) {
            expect($error['details'])->toBe([[
                '@type' => 'type.googleapis.com/google.rpc.BadRequest',
                'fieldViolations' => array_map(static fn(string $field, string $message): array => ['field' => $field, 'description' => $message], array_keys($violations), $violations),
            ]]);
        }
    }
}
