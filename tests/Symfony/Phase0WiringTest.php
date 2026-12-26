<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Phase0Wiring;

use Kadupul\Collection\Contract\CollectorCatalog;
use Kadupul\Collection\Contract\PollerCacheInvalidator;
use Kadupul\Extensions\Contract\HookDispatcher;
use Kadupul\Extensions\Contract\PluginRegistry;
use Kadupul\IdentityAccess\Contract\RealmGrantManager;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\HttpClient;
use Kadupul\Platform\Contract\SettingsWriter;
use Kadupul\Platform\Contract\UserPreferenceStore;

// Verifies Phase 0 bounded-context and cross-context contracts resolve from the
// compiled Symfony container without opening a database connection.

beforeEach(function (): void {
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $this->services = $this->kernel->getContainer()->get('test.service_container');
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('all phase0 contracts resolve from container', function (): void {
    expect($this->services->get('test.phase0.hook_dispatcher'))->toBeInstanceOf(HookDispatcher::class)
        ->and($this->services->get('test.phase0.plugin_registry'))->toBeInstanceOf(PluginRegistry::class)
        ->and($this->services->get('test.phase0.collector_catalog'))->toBeInstanceOf(CollectorCatalog::class)
        ->and($this->services->get('test.phase0.poller_cache_invalidator'))->toBeInstanceOf(PollerCacheInvalidator::class)
        ->and($this->services->get('test.phase0.http_client'))->toBeInstanceOf(HttpClient::class)
        ->and($this->services->get('test.phase0.settings_writer'))->toBeInstanceOf(SettingsWriter::class)
        ->and($this->services->get('test.phase0.user_preference_store'))->toBeInstanceOf(UserPreferenceStore::class)
        ->and($this->services->get('test.phase0.realm_grant_manager'))->toBeInstanceOf(RealmGrantManager::class);
});
