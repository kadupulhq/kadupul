<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions\ExtensionsUseCases;

use Kadupul\Extensions\Application\Port\HookBus;
use Kadupul\Extensions\Application\Port\PluginStore;
use Kadupul\Extensions\Application\UseCase\DispatchHook;
use Kadupul\Extensions\Application\UseCase\ListPlugins;
use Kadupul\Extensions\Contract\HookEvent;
use Kadupul\Extensions\Domain\PluginMetadata;
use Kadupul\Extensions\Domain\PluginSlug;
use Kadupul\Extensions\Domain\PluginStatus;
use Kadupul\Extensions\Domain\RegisteredPlugin;

test('dispatch hook publishes through bus', function (): void {
    $bus = new readonly class () implements HookBus {
        #[\Override]
        public function publish(HookEvent $event): HookEvent
        {
            return $event->withPayload(['handled' => true, 'original' => $event->payload]);
        }
    };

    $useCase = new DispatchHook($bus);
    $result = $useCase->dispatch(new HookEvent('device_saved', ['id' => 42], ['actor' => 1]));

    expect($result->hook)->toBe('device_saved')
        ->and($result->context)->toBe(['actor' => 1])
        ->and($result->payload)->toBe(['handled' => true, 'original' => ['id' => 42]]);
});

test('hook event rejects invalid hook names', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    new HookEvent('Invalid-Hook!');
});

test('list plugins filters and resolves by slug', function (): void {
    $enabled = new RegisteredPlugin(
        1,
        new PluginMetadata(PluginSlug::fromString('monitor'), 'Monitor', '2.7', 'Team', 'https://example.org'),
        PluginStatus::Enabled,
    );
    $disabled = new RegisteredPlugin(
        2,
        new PluginMetadata(PluginSlug::fromString('weathermap'), 'Weathermap', '1.0', 'Team', null),
        PluginStatus::Disabled,
    );

    $store = new readonly class ([$enabled, $disabled]) implements PluginStore {
        /** @param list<RegisteredPlugin> $plugins */
        public function __construct(private array $plugins) {}

        #[\Override]
        public function findAll(): array
        {
            return $this->plugins;
        }

        #[\Override]
        public function findBySlug(PluginSlug $slug): ?RegisteredPlugin
        {
            return array_find($this->plugins, static fn(RegisteredPlugin $p): bool => $p->metadata->slug->equals($slug));
        }
    };

    $useCase = new ListPlugins($store);
    expect($useCase->listAll())->toHaveCount(2)
        ->and($useCase->list(true))->toHaveCount(1)
        ->and($useCase->isEnabled('monitor'))->toBeTrue()
        ->and($useCase->isEnabled('weathermap'))->toBeFalse()
        ->and($useCase->isEnabled('missing'))->toBeFalse()
        ->and($useCase->findBySlug('../invalid'))->toBeNull();
});
