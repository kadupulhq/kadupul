<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\McpSession;

use Kadupul\IdentityAccess\Contract\SecurityActor;
use Kadupul\Platform\Infrastructure\Symfony\Mcp\AccountSessionStore;
use Kadupul\Tests\IdentityAccess\ApiTestCase;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Uuid;

// ADR 0016, decisions 8 and 9: MCP sessions belong to one account, and MCP
// requests share the limits of the REST API.

abstract class McpSessionFixture extends ApiTestCase
{
    protected MockClock $sessionClock;

    protected function setUp(): void
    {
        $_SERVER['KADUPUL_MCP_HOSTS'] = 'localhost';
        parent::setUp();
        $this->addUser(2, 'viewer', []);
        $this->sessionClock = new MockClock();
        // Kept between requests, unlike an ArrayAdapter, which the kernel empties.
        $this->container->set('cache.mcp_sessions', new class (clock: $this->sessionClock) extends ArrayAdapter implements PruneableInterface {
            public function reset(): void {}

            public function prune(): bool
            {
                return true;
            }
        });
    }

    protected function tearDown(): void
    {
        unset($_SERVER['KADUPUL_MCP_HOSTS']);
        parent::tearDown();
    }

    /** @param array<string, string> $server */
    protected function send(string $method, array $server = [], ?string $body = null): int
    {
        $request = Request::create('http://localhost/mcp', $method, server: $server + [
            'REMOTE_ADDR' => '192.0.2.1', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->issue(),
        ], content: $body);
        $this->response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $this->response);

        return $this->response->getStatusCode();
    }
}

uses(McpSessionFixture::class);

test('a session belongs to one account', function (): void {
    $session = $this->startMcp(1);

    $this->rpc('ping', userId: 1, server: $session);
    expect($this->response()->getStatusCode())->toBe(200, (string) $this->response()->getContent());

    // The answer for another account is the one for a session that never existed.
    $this->rpc('ping', userId: 2, server: $session);
    $other = [$this->response()->getStatusCode(), $this->response()->getContent()];
    $this->rpc('ping', userId: 2, server: ['HTTP_MCP_SESSION_ID' => '0f0e0d0c-0b0a-4908-8706-050403020100']);
    expect($other[0])->toBe(404)->and([$this->response()->getStatusCode(), $this->response()->getContent()])->toBe($other);

    // Another account cannot end it either.
    $this->rpc('ping', userId: 1, server: $session);
    expect($this->response()->getStatusCode())->toBe(200);
});

test('another account cannot end a session', function (): void {
    $session = $this->startMcp(1);

    $this->send('DELETE', $session + ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issue(2)]);

    $this->rpc('ping', userId: 1, server: $session);
    expect($this->response()->getStatusCode())->toBe(200);
});

test('a session works with each token of its account', function (): void {
    // startMcp() and rpc() issue a new token each time.
    $session = $this->startMcp(1);
    $this->rpc('ping', userId: 1, server: $session);

    expect($this->response()->getStatusCode())->toBe(200);
});

test('a session ends with DELETE', function (): void {
    $session = $this->startMcp();

    expect($this->send('DELETE', $session))->toBe(200);
    $this->rpc('ping', server: $session);

    expect($this->response()->getStatusCode())->toBe(404);
});

test('a session expires after an hour without a request', function (): void {
    $session = $this->startMcp();
    $this->sessionClock->sleep(3000);
    $this->rpc('ping', server: $session);
    expect($this->response()->getStatusCode())->toBe(200);
    $this->sessionClock->sleep(3000);
    $this->rpc('ping', server: $session);
    expect($this->response()->getStatusCode())->toBe(200);

    $this->sessionClock->sleep(3601);
    $this->rpc('ping', server: $session);

    expect($this->response()->getStatusCode())->toBe(404);
});

test('the store removes expired sessions', function (): void {
    $pool = $this->createMockForIntersectionOfInterfaces([AdapterInterface::class, PruneableInterface::class]);
    $pool->expects($this->once())->method('prune');

    expect((new AccountSessionStore($pool, $this->createStub(SecurityActor::class)))->gc())->toBe([]);
});

test('a session needs an account', function (): void {
    $store = new AccountSessionStore(new FilesystemAdapter('mcp-none'), $this->createStub(SecurityActor::class));

    expect(fn(): bool => $store->exists(Uuid::v4()))->toThrow(\LogicException::class);
});

test('a GET does not wait for messages', function (): void {
    $started = hrtime(true);

    expect($this->send('GET', $this->startMcp()))->toBe(405)
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(5.0);
});

test('the rate limit counts mcp and rest together', function (): void {
    $token = ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issue()];
    $limiter = $this->container->get('limiter.identity_api_token');
    expect($limiter)->toBeInstanceOf(RateLimiterFactoryInterface::class);
    $limiter->create('token:' . $this->database->fetchOne('SELECT id FROM user_api_token'))->consume(298);

    $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']], null, $token);
    expect($this->response()->getStatusCode())->toBe(200);
    $this->response = $this->kernel->handle(Request::create('http://localhost/v1/openapi.json', server: $token + ['REMOTE_ADDR' => '192.0.2.1']));
    expect($this->response()->getStatusCode())->toBe(200);

    $this->rpc('ping', [], null, $token);
    $this->assertError(429, 'RESOURCE_EXHAUSTED');
    expect((int) $this->response()->headers->get('Retry-After'))->toBeGreaterThan(0);
});

test('no method holds the connection open', function (): void {
    $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientInfo' => ['name' => 'test', 'version' => '1'], 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()];
    $answer = $this->rpc('subscriptions/listen', ['notifications' => ['toolsListChanged' => true], '_meta' => $meta], 1, ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'subscriptions/listen']);

    // The stream would only repeat keep-alives, while it holds a PHP worker for 30 seconds.
    $this->assertError(400, 'INVALID_ARGUMENT');
    expect($this->response())->not->toBeInstanceOf(StreamedResponse::class)
        ->and($answer)->toHaveKey('error');
});

test('a batch is refused, because it would count as one request', function (string $body): void {
    expect($this->send('POST', $this->startMcp(), $body))->toBe(400);

    $this->assertError(400, 'INVALID_ARGUMENT');
})->with([
    'one message' => ['[{"jsonrpc":"2.0","id":1,"method":"ping"}]'],
    // PHP reads this object as a list, and so does the SDK.
    'an object with numbers as names' => ['{"0":{"jsonrpc":"2.0","id":1,"method":"ping"},"1":{"jsonrpc":"2.0","id":2,"method":"ping"}}'],
    'after white space' => [" \r\n\t" . '[{"jsonrpc":"2.0","id":1,"method":"ping"},{"jsonrpc":"2.0","id":2,"method":"ping"}]'],
]);

test('a large body is refused', function (): void {
    $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => ['pad' => str_repeat('a', 8192)]]);

    // With and without the length that a chunked request does not send.
    expect($this->send('POST', $this->startMcp() + ['HTTP_CONTENT_LENGTH' => (string) strlen($body)], $body))->toBe(413);
    $this->assertError(413, 'INVALID_ARGUMENT');
    expect($this->send('POST', $this->startMcp(), $body))->toBe(413);
});

test('a body that is not json is refused', function (): void {
    $this->send('POST', $this->startMcp(), '{"jsonrpc":');

    expect(json_decode((string) $this->response()->getContent(), true)['error']['code'])->toBe(-32700);
});
