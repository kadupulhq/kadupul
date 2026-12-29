<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\McpEndpoint;

use Kadupul\Tests\IdentityAccess\ApiTestCase;

// ADR 0016, decision 8: MCP at /mcp, off until its hosts are named.

abstract class McpEndpointFixture extends ApiTestCase
{
    protected function setUp(): void
    {
        $_SERVER['KADUPUL_MCP_HOSTS'] = 'localhost';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['KADUPUL_MCP_HOSTS']);
        parent::tearDown();
    }
}

uses(McpEndpointFixture::class);

const INITIALIZE = ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']];

test('mcp is not found until its hosts are named', function (?string $hosts, ?int $account): void {
    unset($_SERVER['KADUPUL_MCP_HOSTS']);
    if ($hosts !== null) {
        $_SERVER['KADUPUL_MCP_HOSTS'] = $hosts;
    }

    $this->rpc('initialize', INITIALIZE, $account);

    $this->assertError(404, 'NOT_FOUND');
})->with([
    'not set' => [null],
    'empty' => [''],
    'only separators' => [' , ,'],
    'every host' => ['*'],
    'a host with a port' => ['localhost:8443'],
    'a URL' => ['http://localhost'],
])->with(['without a token' => [null], 'with a token' => [1]]);

test('mcp needs a token', function (string $method): void {
    $this->rpc($method, INITIALIZE, null);

    $this->assertError(401, 'UNAUTHENTICATED');
})->with(['initialize', 'tools/list', 'server/discover']);

test('no method is answered without a token', function (string $method): void {
    $this->response = $this->kernel->handle(\Symfony\Component\HttpFoundation\Request::create('http://localhost/mcp', $method, server: ['REMOTE_ADDR' => '192.0.2.1']));

    $this->assertError(401, 'UNAUTHENTICATED');
})->with(['GET', 'DELETE', 'OPTIONS']);

test('a session cookie does not sign in to mcp', function (): void {
    $this->cookies = ['KadupulTestSession' => 'admin', 'Cacti' => 'admin'];

    $this->rpc('initialize', INITIALIZE, null);

    $this->assertError(401, 'UNAUTHENTICATED');
});

test('a token in the query string is ignored', function (): void {
    $this->rpc('initialize', INITIALIZE, null, uri: '/mcp?access_token=' . $this->issue());

    $this->assertError(401, 'UNAUTHENTICATED');
});

test('another host is refused', function (): void {
    $this->rpc('initialize', INITIALIZE, server: ['HTTP_HOST' => 'evil.example']);

    expect($this->response()->getStatusCode())->toBe(403)
        ->and($this->response()->headers->has('Mcp-Session-Id'))->toBeFalse();
});

test('a page on another origin is refused', function (): void {
    $this->rpc('initialize', INITIALIZE, server: ['HTTP_ORIGIN' => 'https://evil.example']);

    expect($this->response()->getStatusCode())->toBe(403);
});

test('each named host is served', function (string $host): void {
    $_SERVER['KADUPUL_MCP_HOSTS'] = 'monitor.example, 192.0.2.10 ,[2001:db8::1],LOCALHOST';

    $this->rpc('initialize', INITIALIZE, server: ['HTTP_HOST' => $host]);

    expect($this->response()->getStatusCode())->toBe(200, (string) $this->response()->getContent());

    $this->rpc('initialize', INITIALIZE, server: ['HTTP_HOST' => 'other.example']);
    expect($this->response()->getStatusCode())->toBe(403);
})->with(['monitor.example', 'monitor.example:8443', '192.0.2.10', '[2001:db8::1]:8080', 'localhost']);

test('initialize answers with the server name', function (): void {
    $answer = $this->rpc('initialize', INITIALIZE);

    expect($this->response()->getStatusCode())->toBe(200, (string) $this->response()->getContent())
        ->and($answer['result']['serverInfo']['name'])->toBe('Kadupul')
        ->and($answer['result']['protocolVersion'])->toBe('2025-06-18')
        ->and($this->response()->headers->has('Mcp-Session-Id'))->toBeTrue()
        ->and($this->response()->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($this->response()->headers->getCookies())->toBe([]);
});

test('only the endpoint path exists', function (string $path): void {
    $this->rpc('initialize', INITIALIZE, uri: $path);

    $this->assertError(404, 'NOT_FOUND');
})->with(['/mcp/', '/mcp/x', '/mcp/kadupul']);

test('the rest api does not depend on mcp being on', function (): void {
    unset($_SERVER['KADUPUL_MCP_HOSTS']);

    $this->get('/v1/openapi.json');

    expect($this->response()->getStatusCode())->toBe(200);
});
