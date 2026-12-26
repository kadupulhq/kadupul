<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Collection\CollectionDomain;

use Kadupul\Collection\Domain\CollectorDeletionPolicy;
use Kadupul\Collection\Domain\CollectorId;
use Kadupul\Collection\Domain\CollectorStatus;
use Kadupul\Collection\Domain\PollingInterval;
use Kadupul\Collection\Domain\SnmpVersion;

test('collector id enforces bounds and primary identity', function (): void {
    $primary = CollectorId::primary();
    expect($primary->toInt())->toBe(1)
        ->and($primary->isPrimary())->toBeTrue()
        ->and($primary->equals(CollectorId::fromInt(1)))->toBeTrue();

    $remote = CollectorId::fromInt(4);
    expect($remote->isPrimary())->toBeFalse()
        ->and($remote->toInt())->toBe(4);

    $this->expectException(\InvalidArgumentException::class);
    CollectorId::fromInt(0);
});

test('collector id rejects overflow', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    CollectorId::fromInt(65536);
});

test('collector status health and labels', function (): void {
    expect(CollectorStatus::Running->isHealthy())->toBeTrue()
        ->and(CollectorStatus::Idle->isHealthy())->toBeTrue()
        ->and(CollectorStatus::Heartbeat->isHealthy())->toBeTrue()
        ->and(CollectorStatus::Down->isHealthy())->toBeFalse()
        ->and(CollectorStatus::Disabled->isHealthy())->toBeFalse()
        ->and(CollectorStatus::New->isHealthy())->toBeFalse()
        ->and(CollectorStatus::Recovering->isHealthy())->toBeFalse()
        ->and(CollectorStatus::Idle->label())->toBe('idle');
    expect(CollectorStatus::Recovering->label())->toBe('recovering');
});

test('snmp version capabilities', function (): void {
    expect(SnmpVersion::None->isEnabled())->toBeFalse()
        ->and(SnmpVersion::V1->usesCommunityString())->toBeTrue()
        ->and(SnmpVersion::V2c->usesCommunityString())->toBeTrue()
        ->and(SnmpVersion::V3->usesCommunityString())->toBeFalse()
        ->and(SnmpVersion::V3->usesUsm())->toBeTrue()
        ->and(SnmpVersion::V2c->usesUsm())->toBeFalse();
});

test('polling interval bounds and standard values', function (): void {
    $default = PollingInterval::default();
    expect($default->seconds())->toBe(300)
        ->and($default->isStandard())->toBeTrue()
        ->and($default->equals(PollingInterval::fromSeconds(300)))->toBeTrue();

    $custom = PollingInterval::fromSeconds(45);
    expect($custom->isStandard())->toBeFalse();

    $this->expectException(\InvalidArgumentException::class);
    PollingInterval::fromSeconds(0);
});

test('collector deletion policy protects primary collector', function (): void {
    $policy = new CollectorDeletionPolicy();
    $primary = CollectorId::primary();
    $remote = CollectorId::fromInt(2);

    expect($policy->canDelete($primary))->toBeFalse()
        ->and($policy->canDisable($primary))->toBeFalse()
        ->and($policy->canDelete($remote))->toBeTrue()
        ->and($policy->canDisable($remote))->toBeTrue();

    $policy->assertDeletable($remote);
    $policy->assertDisableable($remote);

    $this->expectException(\DomainException::class);
    $policy->assertDeletable($primary);
});

test('collector deletion policy refuses disabling primary collector', function (): void {
    $this->expectException(\DomainException::class);
    (new CollectorDeletionPolicy())->assertDisableable(CollectorId::primary());
});
