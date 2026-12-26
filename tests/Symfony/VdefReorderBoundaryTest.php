<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\VdefReorderBoundary;

use Kadupul\GraphDefinition\Application\Port\VdefEditor;
use Kadupul\GraphDefinition\Application\Port\VdefRealmAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;

dataset('malformed orders', function (): iterable {
    yield 'numeric-key JSON object' => [['items' => '{"0":1,"1":2}']];
    yield 'fractional movement' => [['moveDown' => '1.5']];
    yield 'exponent movement' => [['moveDown' => '1e0']];
    yield 'leading-zero movement' => [['moveDown' => '01']];
    yield 'two movement buttons' => [['moveUp' => '2', 'moveDown' => '2']];
    yield 'missing revision' => [['revision' => null]];
    yield 'missing items' => [['items' => null]];
    yield 'unexpected field' => [['unexpected' => 'value']];
    yield 'oversized selection' => [['items' => json_encode(range(1, 501), JSON_THROW_ON_ERROR)]];
    yield 'nested item' => [['items' => '[[1]]']];
    yield 'string identity' => [['items' => '["1"]']];
    yield 'fractional identity' => [['items' => '[1.5]']];
    yield 'zero identity' => [['items' => '[0]']];
    yield 'overflow identity' => [['items' => '[2147483648]']];
    yield 'duplicate identities' => [['items' => '[1,1]']];
    yield 'array movement' => [['moveDown' => ['1']]];
});

test('malformed order never reaches editor', function (array $overrides): void {
    [$response, $calls] = submitOrder($overrides);
    expect([400, 422])->toContain($response->getStatusCode())
        ->and($calls)->toBe([]);
})->with('malformed orders');

dataset('admitted orders', function (): iterable {
    yield 'unchanged order' => [[], [1, 2, 3]];
    yield 'up button' => [['moveUp' => '2'], [2, 1, 3]];
    yield 'down button' => [['moveDown' => '2'], [1, 3, 2]];
    yield 'empty order' => [['items' => '[]'], []];
    yield 'maximum selection' => [['items' => json_encode(range(1, 500), JSON_THROW_ON_ERROR)], range(1, 500)];
});

test('rendered form orders reach editor exactly once', function (array $overrides, array $expected): void {
    [$response, $calls] = submitOrder($overrides);
    expect($response->getStatusCode())->toBe(303)
        ->and($calls)->toHaveCount(1)
        ->and($calls[0][0])->toBe(42)
        ->and($calls[0][1])->toBe(1)
        ->and($calls[0][2])->toBe($expected)
        ->and($calls[0][3])->toBe(str_repeat('a', 64));
})->with('admitted orders');

function submitOrder(array $overrides): array
{
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $access = test()->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $container->set(ConsoleAccess::class, $access);
        $realm = test()->createMock(VdefRealmAccess::class);
        $realm->method('canManageDefinitions')->willReturn(true);
        $container->set(VdefRealmAccess::class, $realm);
        $editor = test()->createMock(VdefEditor::class);
        $calls = [];
        $editor->method('reorder')->willReturnCallback(static function (...$arguments) use (&$calls): void {
            $calls[] = $arguments;
        });
        $container->set(VdefEditor::class, $editor);
        $order = array_replace(['items' => '[1,2,3]', 'revision' => str_repeat('a', 64), '_token' => 'csrf-token'], $overrides);
        foreach ($order as $key => $value) {
            if ($value === null) {
                unset($order[$key]);
            }
        }
        $request = Request::create('/graph-definitions/vdefs/1/items/reorder', 'POST', ['order' => $order], server: ['HTTP_ORIGIN' => 'http://localhost']);
        $response = $kernel->handle($request);
        return [$response, $calls];
    } finally {
        $kernel->shutdown();
    }
}
