<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\Identifiers;

use Kadupul\ResourceGraph\Domain\GraphId;

// docs/graph/contracts.md, "Identifiers": a prefix per kind and 26 lowercase
// Crockford base32 characters, which leave out i, l, o and u.
const BODY = '06bq2v9d5xj0r8t1m4c7a9w3ke';

test('each kind accepts its own prefix', function (GraphId $kind, string $prefix): void {
    expect($kind->matches($prefix . '_' . BODY))->toBeTrue()
        ->and($kind->matches($prefix . '_' . str_repeat('0', 26)))->toBeTrue()
        ->and($kind->matches($prefix . '_' . str_repeat('z', 26)))->toBeTrue();
})->with([
    'resource' => [GraphId::Resource, 'kr'],
    'scope' => [GraphId::Scope, 'ks'],
    'source' => [GraphId::Source, 'kc'],
]);

test('each kind refuses the prefixes of the other kinds', function (GraphId $kind, string $own): void {
    foreach (array_diff(['kr', 'ks', 'kc'], [$own]) as $prefix) {
        expect($kind->matches($prefix . '_' . BODY))->toBeFalse($prefix);
    }
})->with([
    'resource' => [GraphId::Resource, 'kr'],
    'scope' => [GraphId::Scope, 'ks'],
    'source' => [GraphId::Source, 'kc'],
]);

// The contract also defines relationship (ke) and observation (ko) identifiers.
// The PHP API serves neither in phase 1, so there is no kind for them yet.
test('phase 1 limit: no PHP kind accepts relationship or observation identifiers yet', function (string $prefix): void {
    foreach (GraphId::cases() as $kind) {
        expect($kind->matches($prefix . '_' . BODY))->toBeFalse($kind->name);
    }
})->with(['relationship' => ['ke'], 'observation' => ['ko']]);

test('anything but exactly 26 characters of the alphabet is refused', function (string $id): void {
    expect(GraphId::Resource->matches($id))->toBeFalse();
})->with([
    'empty' => [''],
    'prefix only' => ['kr_'],
    'no prefix' => [BODY],
    'no separator' => ['kr' . BODY],
    'hyphen separator' => ['kr-' . BODY],
    '25 characters' => ['kr_' . substr(BODY, 1)],
    '27 characters' => ['kr_0' . BODY],
    'letter i' => ['kr_i' . substr(BODY, 1)],
    'letter l' => ['kr_l' . substr(BODY, 1)],
    'letter o' => ['kr_o' . substr(BODY, 1)],
    'letter u' => ['kr_u' . substr(BODY, 1)],
    'upper case body' => ['kr_' . strtoupper(BODY)],
    'upper case prefix' => ['KR_' . BODY],
    'leading space' => [' kr_' . BODY],
    'trailing space' => ['kr_' . BODY . ' '],
    'trailing newline' => ['kr_' . BODY . "\n"],
    'NUL byte' => ['kr_' . substr(BODY, 1) . "\0"],
    'resource name form' => ['graph/resources/kr_' . BODY],
]);
