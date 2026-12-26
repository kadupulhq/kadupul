<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions\SymfonyEventHookDispatcher;

use Kadupul\Extensions\Contract\HookEvent;
use Kadupul\Extensions\Infrastructure\Symfony\DispatchedHookEvent;
use Kadupul\Extensions\Infrastructure\Symfony\SymfonyEventHookDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;

test('dispatches typed hook event and allows listener payload updates', function (): void {
    $symfonyDispatcher = new EventDispatcher();
    $observed = [];

    $symfonyDispatcher->addListener(
        SymfonyEventHookDispatcher::EVENT_PREFIX . 'top_header_tabs',
        static function (DispatchedHookEvent $envelope) use (&$observed): void {
            $observed[] = $envelope->event()->hook;
            $payload = is_array($envelope->event()->payload) ? $envelope->event()->payload : [];
            $payload[] = 'monitor';
            $envelope->replacePayload($payload);
        },
    );

    $dispatcher = new SymfonyEventHookDispatcher($symfonyDispatcher);
    $initial = new HookEvent('top_header_tabs', ['console']);
    $result = $dispatcher->dispatch($initial);

    expect($observed)->toBe(['top_header_tabs'])
        ->and($initial->payload)->toBe(['console'])
        ->and($result->payload)->toBe(['console', 'monitor']);
});

test('unlistened hook returns original event unchanged', function (): void {
    $dispatcher = new SymfonyEventHookDispatcher(new EventDispatcher());
    $event = new HookEvent('poller_bottom', 'done');

    expect($dispatcher->dispatch($event))->toBe($event);
});
