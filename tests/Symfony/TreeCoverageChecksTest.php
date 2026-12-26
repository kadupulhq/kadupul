<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\Tests\TreeCoverageChecksFixture;

pest()->extend(TreeCoverageChecksFixture::class);

dataset('omitted checks', TreeCoverageChecksFixture::omittedChecks(...));

test('complete required behavior checks are admitted', function (): void {
    require_symfony_integration_checks(['checks' => self::CHECKS], self::CHECKS);
    self::addToAssertionCount(1);
});

test('every missing tree behavior check refuses evidence', function (int $index): void {
    $checks = self::CHECKS;
    unset($checks[$index]);
    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('Incomplete Symfony integration checks');
    require_symfony_integration_checks(['checks' => array_values($checks)], self::CHECKS);
})->with('omitted checks');
