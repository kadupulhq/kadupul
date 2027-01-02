<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\GraphDomain;

use Kadupul\IdentityAccess\Domain\GraphPolicyVersion;
use Kadupul\IdentityAccess\Domain\GraphScopeId;

const SCOPE = 'ks_06bq2v9d5xj0r8t1m4c7a9w3ke';
const OTHER = 'ks_06bq2v9d5xj0r8t1m4c7a9w3kf';

/** @return list<array{scope: string, deny: bool, inherit: bool}> */
function grants(): array
{
    return [['scope' => SCOPE, 'deny' => false, 'inherit' => true]];
}

// docs/graph/contracts.md, "Identifiers".
test('a scope id is ks_ and 26 lowercase Crockford base32 characters', function (): void {
    expect(GraphScopeId::isValid(SCOPE))->toBeTrue();
    $short = substr(SCOPE, 0, -1);
    foreach ([
        '', 'ks_', 'kr_' . substr(SCOPE, 3), 'kc_' . substr(SCOPE, 3), strtoupper(SCOPE), $short, SCOPE . '0',
        $short . 'i', $short . 'l', $short . 'o', $short . 'u', SCOPE . "\n", ' ' . SCOPE,
    ] as $id) {
        expect(GraphScopeId::isValid($id))->toBeFalse(json_encode($id));
    }
});

// access.proto: a fingerprint of the effective grants that changes whenever
// they change; zero is unset on the wire. docs/graph/api.md adds the account
// and its permission generation.
test('the same account, generation and grants keep one positive version', function (): void {
    $version = GraphPolicyVersion::of(12, '3', grants());

    expect($version)->toBeGreaterThan(0)
        ->and(GraphPolicyVersion::of(12, '3', grants()))->toBe($version)
        ->and(GraphPolicyVersion::of(12, '3', []))->toBeGreaterThan(0);
});

test('any change to what the account is granted changes the version', function (int $user, string $generation, array $grants): void {
    expect(GraphPolicyVersion::of($user, $generation, $grants))->not->toBe(GraphPolicyVersion::of(12, '3', grants()));
})->with([
    'another account' => [13, '3', grants()],
    'another permission generation' => [12, '4', grants()],
    'grant removed' => [12, '3', []],
    'grant added' => [12, '3', [...grants(), ['scope' => OTHER, 'deny' => false, 'inherit' => true]]],
    'another scope' => [12, '3', [['scope' => OTHER, 'deny' => false, 'inherit' => true]]],
    'allow became deny' => [12, '3', [['scope' => SCOPE, 'deny' => true, 'inherit' => true]]],
    'inherit removed' => [12, '3', [['scope' => SCOPE, 'deny' => false, 'inherit' => false]]],
]);
