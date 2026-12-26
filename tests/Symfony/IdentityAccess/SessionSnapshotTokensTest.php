<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\SessionSnapshotTokens;

use Kadupul\IdentityAccess\Infrastructure\Legacy\SessionSnapshotTokens;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;

const TOKENS = ['page' => 'stored', 'blank' => '', 'list' => ['stored']];

test('only a stored token is found', function (): void {
    $tokens = new SessionSnapshotTokens(TOKENS);
    expect($tokens->hasToken('page'))->toBeTrue()
        ->and($tokens->getToken('page'))->toBe('stored');
    foreach (['blank', 'list', 'missing'] as $id) {
        expect($tokens->hasToken($id))->toBeFalse($id);
        expect(fn() => $tokens->getToken($id))->toThrow(TokenNotFoundException::class, message: 'A token was found: ' . $id);
    }
});

dataset('changes', function (): iterable {
    yield 'set' => [static fn(SessionSnapshotTokens $tokens) => $tokens->setToken('page', 'other')];
    yield 'remove' => [static fn(SessionSnapshotTokens $tokens) => $tokens->removeToken('page')];
});

// The session is closed: a change that seemed to work would be lost.
test('a token is never changed', function (\Closure $change): void {
    $tokens = new SessionSnapshotTokens(TOKENS);
    expect(fn() => $change($tokens))->toThrow(function (\LogicException $error): void {
        expect($error->getMessage())->toBe('A session snapshot is read-only.');
    }, message: 'The snapshot was changed.');
    expect($tokens->getToken('page'))->toBe('stored');
})->with('changes');
