<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Expectations that more than one module needs. tests/Pest.php loads them.
 */

use Pest\Expectation;
use PHPUnit\Framework\Assert;

// toContain() reads every argument as another value to find, so it has no
// room for a failure message.
/**
 * @param Closure(mixed, string): Expectation<mixed> $assertion
 * @param-closure-this Expectation<mixed> $assertion
 */
function registerInclusionExpectation(Closure $assertion): void
{
    expect()->extend('toInclude', $assertion);
}

registerInclusionExpectation(function (mixed $needle, string $message = ''): Expectation {
    if (is_string($this->value)) {
        if (!is_string($needle)) {
            throw new TypeError('Expected a substring');
        }
        Assert::assertStringContainsString($needle, $this->value, $message);
    } elseif (is_iterable($this->value)) {
        Assert::assertContains($needle, $this->value, $message);
    } else {
        throw new TypeError('Expected a string or iterable');
    }

    return $this;
});
