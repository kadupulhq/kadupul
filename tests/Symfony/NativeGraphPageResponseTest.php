<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\NativeGraphPageResponse;

use Kadupul\Graphing\Infrastructure\Legacy\NativeGraphPageResponse;

test('output left in a nested native buffer is kept and every buffer is closed', function (): void {
    $level = ob_get_level();
    $response = NativeGraphPageResponse::capture(static function (): void {
        print 'page ';
        ob_start();
        print 'form ';
        ob_start();
        print 'field';
    });

    expect(ob_get_level())->toBe($level)
        ->and($response->getContent())->toBe('page form field')
        ->and($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
});

test('a failed operation leaves no buffer behind', function (): void {
    $level = ob_get_level();
    expect(fn() => NativeGraphPageResponse::capture(static function (): void {
        print 'partial';
        ob_start();
        throw new \RuntimeException('native failure');
    }))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('native failure');
    }, message: 'The native failure was not propagated.');
    expect(ob_get_level())->toBe($level);
});
