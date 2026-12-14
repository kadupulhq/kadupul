<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Graphing\Infrastructure\Legacy\NativeGraphPageResponse;
use PHPUnit\Framework\TestCase;

final class NativeGraphPageResponseTest extends TestCase
{
    public function testOutputLeftInANestedNativeBufferIsKeptAndEveryBufferIsClosed(): void
    {
        $level = ob_get_level();
        $response = NativeGraphPageResponse::capture(static function (): void {
            print 'page ';
            ob_start();
            print 'form ';
            ob_start();
            print 'field';
        });

        self::assertSame($level, ob_get_level());
        self::assertSame('page form field', $response->getContent());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function testAFailedOperationLeavesNoBufferBehind(): void
    {
        $level = ob_get_level();
        try {
            NativeGraphPageResponse::capture(static function (): void {
                print 'partial';
                ob_start();
                throw new \RuntimeException('native failure');
            });
            self::fail('The native failure was not propagated.');
        } catch (\RuntimeException $error) {
            self::assertSame('native failure', $error->getMessage());
        }
        self::assertSame($level, ob_get_level());
    }
}
