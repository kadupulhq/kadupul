<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\Platform\Infrastructure\Legacy\ErrorHandlerScope;

/** The handler PHP would call now, without changing the stack. */
function currentErrorHandler(): mixed
{
    $handler = set_error_handler(static fn(): bool => false);
    restore_error_handler();

    return $handler;
}

beforeEach(function (): void {
    $this->reporting = error_reporting(E_ALL);
    $this->outer = static fn(): bool => true;
    set_error_handler($this->outer);
});

afterEach(function (): void {
    restore_error_handler();
    error_reporting($this->reporting);
});

test('the scope hides deprecations and installs the handler until it is restored', function (): void {
    $seen = [];
    $handler = static function (int $level, string $message) use (&$seen): bool {
        $seen[] = [$level, $message];

        return true;
    };
    $scope = new ErrorHandlerScope($handler);
    expect(error_reporting())->toBe(E_ALL & ~E_DEPRECATED)->and(currentErrorHandler())->toBe($handler);
    trigger_error('inside', E_USER_WARNING);

    $scope->restore();
    expect($seen)->toBe([[E_USER_WARNING, 'inside']])
        ->and(error_reporting())->toBe(E_ALL)
        ->and(currentErrorHandler())->toBe($this->outer);
});

test('restoring twice leaves the handler of the caller installed', function (): void {
    $scope = new ErrorHandlerScope(static fn(): bool => true);
    $scope->restore();
    $scope->restore();
    unset($scope);
    expect(currentErrorHandler())->toBe($this->outer);
});

test('the caller keeps the mask it had, not every level', function (): void {
    error_reporting(E_ERROR);
    (new ErrorHandlerScope(static fn(): bool => true))->restore();
    expect(error_reporting())->toBe(E_ERROR);
});

test('leaving the function restores the state on every path', function (callable $body): void {
    try {
        $body();
    } catch (DomainException) {
    }
    expect(error_reporting())->toBe(E_ALL)->and(currentErrorHandler())->toBe($this->outer);
})->with([
    'early return' => [static function (): bool {
        $scope = new ErrorHandlerScope(static fn(): bool => true);

        return $scope instanceof ErrorHandlerScope;
    }],
    'exception' => [static function (): never {
        $scope = new ErrorHandlerScope(static fn(): bool => true);

        throw new DomainException($scope::class);
    }],
]);
