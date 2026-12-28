<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\ApiTokenDomain;

use Kadupul\IdentityAccess\Domain\ApiToken\ApiToken;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiTokenSecret;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;

// ADR 0016, decision 2: the token value, its hash and when a token is usable.

test('a generated value has the documented form and parses back', function (): void {
    $secret = ApiTokenSecret::generate();

    expect($secret->reveal())->toMatch('/\Akadupul_[a-f0-9]{64}\z/D')
        ->and($secret->hash())->toBe(hash('sha256', $secret->reveal()))
        ->and(ApiTokenSecret::tryParse($secret->reveal())?->hash())->toBe($secret->hash())
        ->and(ApiTokenSecret::generate()->reveal())->not->toBe($secret->reveal());
});

dataset('malformed values', function (): iterable {
    yield 'empty' => [''];
    yield 'prefix only' => ['kadupul_'];
    yield 'no prefix' => [str_repeat('a', 64)];
    yield 'other prefix' => ['Kadupul_' . str_repeat('a', 64)];
    yield 'uppercase hex' => ['kadupul_' . str_repeat('A', 64)];
    yield 'one short' => ['kadupul_' . str_repeat('a', 63)];
    yield 'one long' => ['kadupul_' . str_repeat('a', 65)];
    yield 'trailing newline' => ['kadupul_' . str_repeat('a', 64) . "\n"];
    yield 'leading space' => [' kadupul_' . str_repeat('a', 64)];
});

test('a malformed value is not a token', function (string $value): void {
    expect(ApiTokenSecret::tryParse($value))->toBeNull();
})->with('malformed values');

test('diagnostics do not disclose the value', function (): void {
    $secret = ApiTokenSecret::generate();
    $random = substr($secret->reveal(), strlen('kadupul_'));
    ob_start();
    var_dump($secret);
    $dumped = (string) ob_get_clean();

    expect($dumped)->not->toContain($random)
        ->and(print_r($secret, true))->not->toContain($random)
        ->and((string) json_encode($secret))->not->toContain($random)
        ->and(fn() => serialize($secret))->toThrow(\LogicException::class);
});

test('a token is usable until it expires', function (): void {
    $token = apiToken(expires: 2000, revoked: null);

    expect($token->isUsableAt(1999))->toBeTrue()
        ->and($token->isUsableAt(2000))->toBeFalse()
        ->and($token->isUsableAt(2001))->toBeFalse();
});

test('a revoked token is not usable', function (): void {
    expect(apiToken(expires: 2000, revoked: 1500)->isUsableAt(1600))->toBeFalse();
});

function apiToken(int $expires, ?int $revoked): ApiToken
{
    return new ApiToken(3, 7, 'backup', CredentialGeneration::fromHex(str_repeat('a', 64)), 1000, $expires, null, $revoked);
}
