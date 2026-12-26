<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\PackLifecycle;

use Kadupul\Monitoring\Application\PackLifecycle;
use Kadupul\Monitoring\Domain\InvalidPack;
use Kadupul\Monitoring\Domain\PackLifecycleViolation;
use Kadupul\Monitoring\Domain\PackState;
use Kadupul\Monitoring\Domain\PackValidator;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryPackRepository;
use Kadupul\Tests\Monitoring\PackDocuments;

beforeEach(function (): void {
    $this->packs = new InMemoryPackRepository();
    $this->lifecycle = new PackLifecycle($this->packs, new PackValidator('1.2.35'));
});

test('a valid pack is installed but not active', function (): void {
    $installed = $this->lifecycle->install(PackDocuments::example(), 'example.pack.json');

    expect($installed->state)->toBe(PackState::Installed)
        ->and($this->packs->find('openconfig-interfaces')?->pack->version->toString())->toBe('1.0.0');
});

test('an invalid pack is not installed', function (): void {
    $document = PackDocuments::example();
    $document->metrics[3]->counter_bits = 32;

    try {
        $this->lifecycle->install($document, 'bad.pack.json');
        $this->fail('An invalid pack was installed.');
    } catch (InvalidPack) {
        expect($this->packs->all())->toBe([]);
    }
});

test('installing an installed pack again is refused', function (): void {
    $this->lifecycle->install(PackDocuments::example(), 'example.pack.json');

    $this->expectException(PackLifecycleViolation::class);
    $this->expectExceptionMessage('already installed at 1.0.0');

    $this->lifecycle->install(PackDocuments::exampleAt('1.1.0'), 'example.pack.json');
});

test('a minor upgrade that adds a metric keeps an active pack active', function (): void {
    installActive();

    $upgrade = $this->lifecycle->upgrade(PackDocuments::exampleAt('1.1.0', PackDocuments::addingOutDiscards()), 'v1.1.pack.json');

    expect($upgrade->previousVersion->toString())->toBe('1.0.0')
        ->and($upgrade->addedMetrics)->toBe(['interface.out_discards'])
        ->and($upgrade->removedMetrics)->toBe([])
        ->and($upgrade->pack->state)->toBe(PackState::Active)
        ->and($this->packs->find('openconfig-interfaces')?->pack->version->toString())->toBe('1.1.0');
});

test('a major upgrade that removes a metric stays active and reports the removal', function (): void {
    installActive();

    $upgrade = $this->lifecycle->upgrade(PackDocuments::exampleAt('2.0.0', PackDocuments::removingErrors()), 'v2.pack.json');

    expect($upgrade->removedMetrics)->toBe(['interface.in_errors'])
        ->and($upgrade->pack->state)->toBe(PackState::Active);
});

test('removing a metric in a minor upgrade is refused and nothing changes', function (): void {
    installActive();

    expect(fn() => $this->lifecycle->upgrade(PackDocuments::exampleAt('1.1.0', PackDocuments::removingErrors()), 'v1.1.pack.json'))->toThrow(function (PackLifecycleViolation $e): void {
        expect($e->getMessage())->toContain('interface.in_errors')
            ->and($e->getMessage())->toContain('major version');
    }, message: 'A breaking minor upgrade was accepted.');
    expect($this->packs->find('openconfig-interfaces')?->pack->version->toString())->toBe('1.0.0')
        ->and($this->packs->find('openconfig-interfaces')?->state)->toBe(PackState::Active);
});

test('changing a counter width in a minor upgrade is refused', function (): void {
    $this->lifecycle->install(PackDocuments::example(), 'example.pack.json');

    $this->expectException(PackLifecycleViolation::class);
    $this->expectExceptionMessage('interface.in_errors');

    $this->lifecycle->upgrade(PackDocuments::exampleAt('1.1.0', static function (\stdClass $d): void {
        $d->metrics[2]->counter_bits = 64;
    }), 'v1.1.pack.json');
});

test('versions only move forward', function (): void {
    $this->lifecycle->install(PackDocuments::exampleAt('1.2.0'), 'example.pack.json');

    foreach (['1.2.0', '1.1.9', '1.2.0-rc.1'] as $version) {
        expect(fn() => $this->lifecycle->upgrade(PackDocuments::exampleAt($version), 'older.pack.json'))->toThrow(function (PackLifecycleViolation $e): void {
            expect($e->getMessage())->toContain('newer than 1.2.0');
        }, message: $version . ' was accepted as an upgrade of 1.2.0.');
    }
    expect($this->packs->find('openconfig-interfaces')?->pack->version->toString())->toBe('1.2.0');
});

test('an invalid upgrade leaves the installed pack alone', function (): void {
    installActive();

    expect(fn() => $this->lifecycle->upgrade(PackDocuments::exampleAt('1.1.0', static function (\stdClass $d): void {
        $d->collection->interval_seconds->default = 1;
    }), 'v1.1.pack.json'))->toThrow(InvalidPack::class, message: 'An invalid upgrade was accepted.');
    expect($this->packs->find('openconfig-interfaces')?->pack->version->toString())->toBe('1.0.0')
        ->and($this->packs->find('openconfig-interfaces')?->state)->toBe(PackState::Active);
});

test('upgrading a pack that is not installed is refused', function (): void {
    $this->expectException(PackLifecycleViolation::class);
    $this->expectExceptionMessage('not installed');

    $this->lifecycle->upgrade(PackDocuments::example(), 'example.pack.json');
});

test('deprecation keeps the pack but marks it', function (): void {
    installActive();

    $deprecated = $this->lifecycle->deprecate('openconfig-interfaces');

    expect($deprecated->state)->toBe(PackState::Deprecated)
        ->and($this->packs->find('openconfig-interfaces')?->state)->toBe(PackState::Deprecated);
    $this->expectException(PackLifecycleViolation::class);
    $this->lifecycle->deprecate('unknown-pack');
});

function installActive(): void
{
    $installed = test()->lifecycle->install(PackDocuments::example(), 'example.pack.json');
    test()->packs->save($installed->withState(PackState::Active));
}
