<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\Platform\Contract\Api\InvalidPageRequest;
use Kadupul\Platform\Contract\Api\PageWindow;

function api_page_error(string $resource, array $filters, ?string $size, ?string $token): string
{
    try {
        PageWindow::fromRequest($resource, $filters, $size, $token);
    } catch (InvalidPageRequest $error) {
        return $error->field;
    }

    return 'accepted';
}

function api_page_token(array $claims): string
{
    return rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
}

function api_page_claims(string $token): array
{
    return json_decode(base64_decode(strtr($token, '-_', '+/'), true), true, 8, JSON_THROW_ON_ERROR);
}

test('a page size is defaulted and capped', function (?string $size, int $limit) {
    $window = PageWindow::fromRequest('devices', [], $size, null);

    expect($window->limit)->toBe($limit)->and($window->offset)->toBe(0);
})->with([
    'absent' => [null, 25],
    'empty' => ['', 25],
    'zero' => ['0', 25],
    'one' => ['1', 1],
    'the maximum' => ['100', 100],
    'above the maximum' => ['101', 100],
    'far above the maximum' => ['5000', 100],
]);

test('a page size that is not a whole number is refused', function (string $size) {
    expect(api_page_error('devices', [], $size, null))->toBe('pageSize');
})->with(['-1', '1.5', 'abc', '1e2', ' 5', "5\n", '99999999999999999999']);

test('the last page has no next token', function () {
    expect(PageWindow::fromRequest('devices', [], null, null)->next(false))->toBeNull();
});

test('a next token continues the list, and the page size may change', function () {
    $filters = ['query' => 'core', 'site' => 'sites/3'];
    $token = PageWindow::fromRequest('devices', $filters, null, null)->next(true);
    $second = PageWindow::fromRequest('devices', array_reverse($filters), '10', $token);

    expect($token)->toMatch('/\A[A-Za-z0-9_-]+\z/')
        ->and($second->offset)->toBe(25)
        ->and($second->limit)->toBe(10)
        ->and(PageWindow::fromRequest('devices', $filters, null, $second->next(true))->offset)->toBe(35);
});

test('an empty token is the first page', function () {
    expect(PageWindow::fromRequest('devices', [], null, '')->offset)->toBe(0);
});

test('a token is refused for any other list', function (string $resource, array $filters) {
    $token = PageWindow::fromRequest('devices', ['query' => 'core'], null, null)->next(true);

    expect(api_page_error($resource, $filters, null, $token))->toBe('pageToken');
})->with([
    'another value' => ['devices', ['query' => 'edge']],
    'no filter' => ['devices', []],
    'an extra filter' => ['devices', ['query' => 'core', 'state' => 'UP']],
    'another resource' => ['sites', ['query' => 'core']],
]);

test('a token that was changed is refused', function (Closure $change) {
    $token = PageWindow::fromRequest('devices', [], null, null)->next(true);

    expect(api_page_error('devices', [], null, $change($token)))->toBe('pageToken');
})->with([
    'truncated' => [fn(string $token) => substr($token, 0, -5)],
    'not base64url' => [fn(string $token) => $token . '='],
    'with a newline' => [fn(string $token) => $token . "\n"],
    'not an object' => [fn(string $token) => rtrim(strtr(base64_encode('7'), '+/', '-_'), '=')],
    'a negative offset' => [fn(string $token) => api_page_token(['o' => -1] + api_page_claims($token))],
    'an offset of text' => [fn(string $token) => api_page_token(['o' => '25'] + api_page_claims($token))],
    'an offset past the limit' => [fn(string $token) => api_page_token(['o' => 10_000_001] + api_page_claims($token))],
    'an unknown version' => [fn(string $token) => api_page_token(['v' => 2] + api_page_claims($token))],
    'no version' => [fn(string $token) => api_page_token(array_diff_key(api_page_claims($token), ['v' => 1]))],
    'very long' => [fn(string $token) => str_repeat('A', 5000)],
]);

test('a list ends where offsets end', function () {
    $claims = api_page_claims(PageWindow::fromRequest('devices', [], null, null)->next(true));
    $window = PageWindow::fromRequest('devices', [], null, api_page_token(['o' => 10_000_000] + $claims));

    expect($window->offset)->toBe(10_000_000)->and($window->next(true))->toBeNull();
});
