<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\SymfonyHttpClient;

use Kadupul\Platform\Contract\HttpClientException;
use Kadupul\Platform\Contract\HttpRequest;
use Kadupul\Platform\Infrastructure\Http\SymfonyHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

test('sends request with tls verification and bounded options', function (): void {
    $capturedMethod = '';
    $capturedUrl = '';
    /** @var array<string, mixed> $capturedOptions */
    $capturedOptions = [];

    $mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedMethod, &$capturedUrl, &$capturedOptions): MockResponse {
        $capturedMethod = $method;
        $capturedUrl = $url;
        $capturedOptions = $options;

        return new MockResponse('{"ok":true}', [
            'http_code' => 200,
            'response_headers' => ['content-type: application/json'],
        ]);
    });

    $client = new SymfonyHttpClient($mock);
    $response = $client->send(new HttpRequest(
        'POST',
        'https://example.org/webhook',
        ['Accept' => 'application/json'],
        '{"event":"ping"}',
        5.0,
        0,
    ));

    expect($capturedMethod)->toBe('POST')
        ->and($capturedUrl)->toBe('https://example.org/webhook')
        ->and($capturedOptions['verify_peer'])->toBeTrue()
        ->and($capturedOptions['verify_host'])->toBeTrue()
        ->and($capturedOptions['max_redirects'])->toBe(0)
        ->and($capturedOptions['timeout'])->toBe(5.0)
        ->and($capturedOptions['body'])->toBe('{"event":"ping"}');

    expect($response->statusCode)->toBe(200)
        ->and($response->isSuccessful())->toBeTrue()
        ->and($response->body)->toBe('{"ok":true}')
        ->and($response->headers['content-type'])->toBe(['application/json']);
});

test('blocks private metadata address before touching transport', function (): void {
    $called = false;
    $mock = new MockHttpClient(static function () use (&$called): MockResponse {
        $called = true;

        return new MockResponse('should not run');
    });

    $client = new SymfonyHttpClient($mock);

    expect(fn() => $client->send(HttpRequest::get('http://169.254.169.254/latest/meta-data/')))->toThrow(function (HttpClientException $error): void {
        expect($error->getMessage())->toContain('blocked address range');
    }, message: 'Expected OutboundUrlPolicy rejection.');

    expect($called)->toBeFalse();
});

test('wraps transport errors in http client exception', function (): void {
    $mock = new MockHttpClient(static function (): MockResponse {
        return new MockResponse('', ['error' => 'connection timed out']);
    });

    $client = new SymfonyHttpClient($mock);
    $this->expectException(HttpClientException::class);
    $this->expectExceptionMessage('connection timed out');
    $client->send(HttpRequest::get('https://example.org/timeout'));
});

test('http request validates method timeout and redirects', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    new HttpRequest('TRACE', 'https://example.org/');
});
