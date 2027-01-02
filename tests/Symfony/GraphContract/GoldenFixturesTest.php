<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphContract\GoldenFixtures;

use Google\Protobuf\Internal\Message;
use Kadupul\Graph\Rpc\V1\AccessContext;
use Kadupul\Graph\Rpc\V1\ListResourcesResponse;
use Kadupul\Graph\Rpc\V1\Resource;
use Kadupul\Graph\Rpc\V1\Value;
use Kadupul\Graph\Rpc\V1\ValueList;
use Kadupul\Tests\GraphContract\CanonicalJson;

// The generated PHP classes decode the bytes that the Rust crate
// kadupul-graph-conformance decodes, to the same hand-written values.

const DIRECTORY = __DIR__ . '/../../../graphd/fixtures/golden';

/** @return array<string, array{string, class-string<Message>, string}> */
function fixtures(): array
{
    return [
        'values' => ['values', ValueList::class, 'valueList'],
        'resource' => ['resource', Resource::class, 'resource'],
        'access_context' => ['access_context', AccessContext::class, 'accessContext'],
        'list_resources_response' => ['list_resources_response', ListResourcesResponse::class, 'listResourcesResponse'],
    ];
}

function bytes(string $name): string
{
    $bytes = file_get_contents(DIRECTORY . "/$name.binpb");
    expect($bytes)->toBeString();

    return (string) $bytes;
}

/** @return array<array-key, mixed> */
function expected(string $name): array
{
    $expected = json_decode((string) file_get_contents(DIRECTORY . "/$name.json"), true, flags: JSON_THROW_ON_ERROR);
    expect($expected)->toBeArray();

    return $expected;
}

/** Object member order is not significant; list order is. */
function sorted(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    $value = array_map(sorted(...), $value);
    if (!array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

test('a fixture decodes to the hand-written values', function (string $name, string $class, string $render): void {
    $bytes = bytes($name);
    $message = new $class();
    $message->mergeFromString($bytes);

    expect(sorted((new \ReflectionMethod(CanonicalJson::class, $render))->invoke(null, $message)))->toBe(sorted(expected($name)))
        ->and(bin2hex($message->serializeToString()))->toBe(bin2hex($bytes), 'PHP re-encodes the same bytes');
})->with(fixtures());

test('every fixture in the manifest is covered', function (): void {
    $manifest = json_decode((string) file_get_contents(DIRECTORY . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    $covered = array_keys(fixtures());
    sort($covered);
    expect($manifest)->toBeArray();
    $listed = array_keys($manifest);
    sort($listed);

    expect($covered)->toBe($listed);
});

test('every uint64 comes back as an unsigned decimal string', function (): void {
    $list = new ValueList();
    $list->mergeFromString(bytes('values'));
    $strings = [];
    foreach ($list->getValues() as $value) {
        if ($value->getKind() === 'uint_value') {
            $strings[] = CanonicalJson::unsigned($value->getUintValue());
        }
    }

    expect($strings)->toBe(['0', '9007199254740993', '9223372036854775808', '18446744073709551615', '9223372036854775807']);
});

// Why the conversion is needed: the raw getter is signed above 2^63-1.
test('the raw getter is negative above the signed range', function (): void {
    $list = new ValueList();
    $list->mergeFromString(bytes('values'));
    $raw = $list->getValues()[3]->getUintValue();

    expect((int) $raw)->toBe(-1)
        ->and((string) $raw)->not->toBe('18446744073709551615');
});

// Writing has the opposite hazard: the runtime silently caps a decimal string
// above 2^63-1 instead of refusing it. A client that sends a uint64 must pass
// the signed integer with the same 64 bits.
test('setting a large decimal string loses the value', function (): void {
    $value = new Value();
    $value->setUintValue('18446744073709551615');

    expect((string) $value->getUintValue())->toBe((string) PHP_INT_MAX);
});

test('a different value fails the comparison', function (): void {
    $list = new ValueList();
    $list->mergeFromString(bytes('values'));
    $list->getValues()[3]->setUintValue(-2);

    expect(sorted(CanonicalJson::valueList($list)))->not->toBe(sorted(expected('values')));
});
