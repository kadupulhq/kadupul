<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Legacy\UtilityFragments;
use PHPUnit\Framework\TestCase;

final class UtilityFragmentsTest extends TestCase
{
    public function testCaptureCollectsNestedPluginBuffersAndRestoresTheCallersLevel(): void
    {
        $level = ob_get_level();
        $output = UtilityFragments::capture(static function (): void {
            print 'a';
            ob_start();
            print 'b';
        });
        self::assertSame('ab', $output);
        self::assertSame($level, ob_get_level());
    }

    public function testCaptureRefusesAPluginThatClosesTheBoundary(): void
    {
        $level = ob_get_level();
        ob_start();
        try {
            UtilityFragments::capture(static function (): void {
                ob_end_clean();
            });
            self::fail('A closed boundary must be refused.');
        } catch (\RuntimeException $error) {
            self::assertSame('A utilities plugin closed its output boundary.', $error->getMessage());
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    public function testCaptureRefusesOversizedOutputAndCleansUp(): void
    {
        $level = ob_get_level();
        try {
            UtilityFragments::capture(static function (): void {
                print str_repeat('x', UtilityFragments::LIMIT + 1);
            });
            self::fail('Oversized output must be refused.');
        } catch (\RuntimeException $error) {
            self::assertSame('Utilities plugin output exceeds its limit.', $error->getMessage());
        }
        self::assertSame($level, ob_get_level());
    }
}
