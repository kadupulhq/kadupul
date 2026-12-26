<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyRequestId;

use Kadupul\Platform\Contract\LegacyRequestId;

test('an empty id is zero and digits are read', function (): void {
    expect(LegacyRequestId::parse('', 'bad'))->toBe(0)
        ->and(LegacyRequestId::parse('0', 'bad'))->toBe(0)
        ->and(LegacyRequestId::parse('99999999', 'bad'))->toBe(99999999)
        ->and(LegacyRequestId::parse('4294967295', 'bad', 10))->toBe(4294967295);
});

dataset('malformed', function (): iterable {
    yield 'padded' => ['01', 8];
    yield 'signed' => ['-1', 8];
    yield 'exponent' => ['1e3', 8];
    yield 'decimal' => ['1.0', 8];
    yield 'spaced' => ['1 ', 8];
    yield 'trailing newline' => ["1\n", 8];
    yield 'too long' => ['100000000', 8];
    yield 'too long for ten' => ['10000000000', 10];
    yield 'integer' => [1, 8];
    yield 'array' => [['1'], 8];
    yield 'null' => [null, 8];
});

test('a malformed id is refused with the callers message', function (mixed $raw, int $digits): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Invalid request.');
    LegacyRequestId::parse($raw, 'Invalid request.', $digits);
})->with('malformed');
