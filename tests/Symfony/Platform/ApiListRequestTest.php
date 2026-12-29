<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\Platform\Contract\Api\InvalidPageRequest;
use Kadupul\Platform\Contract\Api\ListRequest;

function api_list_error(Closure $read): string
{
    try {
        $read();
    } catch (InvalidPageRequest $error) {
        return $error->field;
    }

    return 'accepted';
}

test('a list request holds its filters and window', function () {
    $list = ListRequest::fromQuery('devices', ['query' => ' core ', 'pageSize' => '10'], ['query', 'state']);

    expect($list->filter('query'))->toBe('core')
        ->and($list->filter('state'))->toBe('')
        ->and($list->window->limit)->toBe(10);
});

test('an empty filter is the same list as an absent one', function () {
    $token = ListRequest::fromQuery('devices', ['query' => ''], ['query'])->window->next(true);

    expect(ListRequest::fromQuery('devices', ['pageToken' => $token], ['query'])->window->offset)->toBe(25);
});

test('a value that cannot be a filter is refused by name', function (array $query, string $field) {
    expect(api_list_error(fn() => ListRequest::fromQuery('devices', $query, ['query'])))->toBe($field);
})->with([
    'a list' => [['query' => ['a']], 'query'],
    'a page size list' => [['pageSize' => ['5']], 'pageSize'],
    'a page token list' => [['pageToken' => ['x']], 'pageToken'],
    'a filter of another list' => [['stat' => 'UP'], 'stat'],
    'too long' => [['query' => str_repeat('a', 201)], 'query'],
    'not UTF-8' => [['query' => "\xff"], 'query'],
    'a NUL byte' => [['query' => "a\0b"], 'query'],
    'a page size that is not a number' => [['pageSize' => 'x'], 'pageSize'],
    'a numeric name' => [[7 => 'x'], '7'],
]);

test('a parameter name that is not plain is not repeated', function (string $name) {
    expect(api_list_error(fn() => ListRequest::fromQuery('devices', [$name => 'x'], [])))->toBe('query string');
})->with([
    // Without names these bytes would become part of the test names, and the JUnit report would not be XML.
    'markup' => ['<script>'],
    'not UTF-8' => ["a\xff"],
    'too long' => [str_repeat('a', 65)],
    'a line break' => ["a\n"],
]);

test('a filter may name one of a fixed set', function () {
    $list = ListRequest::fromQuery('devices', ['state' => 'UP'], ['state', 'disabled']);

    expect($list->choice('state', ['UP' => 3, 'DOWN' => 1]))->toBe(3)
        ->and($list->choice('disabled', ['true' => 1]))->toBeNull()
        ->and(api_list_error(fn() => $list->choice('state', ['DOWN' => 1])))->toBe('state');
});

test('a filter may name a resource', function (string $value, int|string|null $expected) {
    $list = ListRequest::fromQuery('devices', ['site' => $value], ['site']);
    $read = null;
    $error = api_list_error(function () use ($list, &$read) {
        $read = $list->resourceId('site', 'sites');
    });

    expect($error === 'accepted' ? $read : $error)->toBe($expected);
})->with([
    ['', null], ['sites/3', 3], ['sites/4294967295', 4294967295], ['sites/4294967296', 'site'], ['sites/0', 'site'], ['sites/03', 'site'],
    ['3', 'site'], ['devices/3', 'site'], ['sites/3/x', 'site'], ['sites/-1', 'site'], ['sites/99999999999999999999', 'site'],
]);
