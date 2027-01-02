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
        if ($controller === null && $this->response->getStatusCode() === 200) {
            $this->assertDocumented((string) parse_url($uri, PHP_URL_PATH), $body);
        }

        return is_array($body) ? $body : [];
    }

    /**
     * One MCP request as an account, or without a token when the account is null.
     *
     * @param array<string, mixed> $params
     * @param array<string, string> $server request headers, or HTTP_HOST for another host
     * @return array<array-key, mixed> the decoded body
     */
    protected function rpc(string $method, array $params = [], ?int $userId = 1, array $server = [], string $uri = '/mcp'): array
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params === [] ? new \stdClass() : $params], JSON_THROW_ON_ERROR);
        $request = Request::create('http://' . ($server['HTTP_HOST'] ?? 'localhost') . $uri, 'POST', [], $this->cookies, [], $server + [
            'REMOTE_ADDR' => '192.0.2.1',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ] + ($userId === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issue($userId)]), $body);
        $this->response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $this->response);
        $body = json_decode((string) $this->response->getContent(), true);

        return is_array($body) ? $body : [];
    }

    /** Starts an MCP session and returns the header that continues it. @return array<string, string> */
    protected function startMcp(?int $userId = 1): array
    {
        $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']], $userId);
        self::assertSame(200, $this->response()->getStatusCode(), (string) $this->response()->getContent());

        return ['HTTP_MCP_SESSION_ID' => (string) $this->response()->headers->get('Mcp-Session-Id')];
    }

    /** The body has exactly the fields and types that docs/api/openapi.json gives for the path. */
    private function assertDocumented(string $path, mixed $body): void
    {
        $document = json_decode((string) file_get_contents(__DIR__ . '/../../../docs/api/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $template = preg_replace_callback('~^(/v1/(?:graph/)?([a-z]+)s)/(?:[0-9]+|k[rs]_[0-9a-z]{26})$~', static fn(array $match): string => "$match[1]/{{$match[2]}}", $path);
        self::assertArrayHasKey((string) $template, $document['paths'], "docs/api/openapi.json has no $path.");
        $this->assertSchema($document['paths'][$template]['get']['responses'][200]['content']['application/json']['schema'], $body, $document['components']['schemas'], $path);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, array<string, mixed>> $schemas
     */
    private function assertSchema(array $schema, mixed $value, array $schemas, string $at): void
    {
        if (isset($schema['$ref'])) {
            $schema = $schemas[basename($schema['$ref'])];
        }
        if (isset($schema['anyOf'])) {
            // The only union is an object or null.
            self::assertSame(['type' => 'null'], $schema['anyOf'][1], $at);
            if ($value !== null) {
                $this->assertSchema($schema['anyOf'][0], $value, $schemas, $at);
            }

            return;
        }
        $type = match (true) {
            // A nullable list has both 'array' and 'null' as its types.
            is_array($value) => in_array('array', (array) $schema['type'], true) && array_is_list($value) ? 'array' : 'object',
            is_bool($value) => 'boolean',
            // JSON has one kind of number: 90.0 may be written as 90.
            is_int($value) => in_array('number', (array) $schema['type'], true) ? 'number' : 'integer',
            is_float($value) => 'number',
            $value === null => 'null',
            default => 'string',
        };
        self::assertContains($type, (array) $schema['type'], "$at has another type.");
        if (isset($schema['enum'])) {
            self::assertContains($value, $schema['enum'], $at);
        }
        if ($type === 'array') {
            foreach ($value as $index => $item) {
                $this->assertSchema($schema['items'], $item, $schemas, "$at.$index");
            }
        } elseif ($type === 'object' && isset($schema['properties'])) {
            self::assertSame(array_keys($schema['properties']), array_keys($value), $at);
            foreach ($schema['properties'] as $name => $property) {
                $this->assertSchema($property, $value[$name], $schemas, "$at.$name");
            }
        }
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
