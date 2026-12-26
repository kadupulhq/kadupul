<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\ModelRegistry\DeviceModelAssociation;

use Kadupul\ModelRegistry\Domain\AssociationState;
use Kadupul\ModelRegistry\Domain\DeviceModelAssociation;
use Kadupul\ModelRegistry\Domain\InvalidAssociationTransition;
use Kadupul\ModelRegistry\Domain\VerificationRecord;
use Kadupul\Tests\ModelRegistry\ModelFixtures;

function association(): DeviceModelAssociation
{
    return DeviceModelAssociation::discovered(7, ModelFixtures::identity('ietf-interfaces'), ModelFixtures::revision('2018-02-20'));
}

function record(array $supported, array $unsupported = []): VerificationRecord
{
    return new VerificationRecord(new \DateTimeImmutable('2026-06-01T00:00:00+00:00'), $supported, $unsupported);
}

test('advertised starts as advertised with no supported paths', function (): void {
    $association = association();
    expect($association->state())->toBe(AssociationState::Advertised)
        ->and($association->supportedPaths())->toBe([])
        ->and($association->verification())->toBeNull();
});

test('unknown is a distinct initial state from unsupported', function (): void {
    $unknown = DeviceModelAssociation::unknown(7, ModelFixtures::identity('x'), ModelFixtures::revision('2018-02-20'));
    expect($unknown->state())->toBe(AssociationState::Unknown)
        ->and($unknown->markUnsupported()->state())->toBe(AssociationState::Unsupported);
});

test('advertised cannot become verified without a verification record', function (): void {
    $this->expectException(InvalidAssociationTransition::class);
    association()->transitionTo(AssociationState::Verified, null);
});

test('advertised cannot become partial without a verification record', function (): void {
    $this->expectException(InvalidAssociationTransition::class);
    association()->transitionTo(AssociationState::Partial, null);
});

test('nothing transitions back to unknown', function (): void {
    $this->expectException(InvalidAssociationTransition::class);
    association()->transitionTo(AssociationState::Unknown, null);
});

test('full verification records supported paths and becomes verified', function (): void {
    $verified = association()->verify(record(['/interfaces', '/interfaces/interface']));
    expect($verified->state())->toBe(AssociationState::Verified)
        ->and($verified->supportedPaths())->toBe(['/interfaces', '/interfaces/interface']);
});

test('verification with unsupported paths is partial and keeps both sets', function (): void {
    $partial = association()->verify(record(['/interfaces'], ['/interfaces/interface/statistics']));
    expect($partial->state())->toBe(AssociationState::Partial)
        ->and($partial->supportedPaths())->toBe(['/interfaces'])
        ->and($partial->verification()?->unsupportedPaths())->toBe(['/interfaces/interface/statistics']);
});

test('verification requires at least one supported path', function (): void {
    $this->expectException(InvalidAssociationTransition::class);
    record([], ['/interfaces']);
});

test('rediscovery does not downgrade verified or partial', function (): void {
    $verified = association()->verify(record(['/interfaces']));
    expect($verified->rediscover()->state())->toBe(AssociationState::Verified)
        ->and($verified->rediscover()->supportedPaths())->toBe(['/interfaces']);

    $partial = association()->verify(record(['/a'], ['/b']));
    expect($partial->rediscover()->state())->toBe(AssociationState::Partial);
});

test('rediscovery does not override an explicit unsupported finding', function (): void {
    expect(association()->markUnsupported()->rediscover()->state())->toBe(AssociationState::Unsupported);
});

test('rediscovery promotes unknown to advertised', function (): void {
    $unknown = DeviceModelAssociation::unknown(7, ModelFixtures::identity('x'), ModelFixtures::revision('2018-02-20'));
    expect($unknown->rediscover()->state())->toBe(AssociationState::Advertised);
});

test('an explicit new observation may downgrade verified', function (): void {
    $verified = association()->verify(record(['/interfaces']));
    expect($verified->markUnsupported()->state())->toBe(AssociationState::Unsupported)
        ->and($verified->markUnsupported()->supportedPaths())->toBe([]);
    $partial = $verified->verify(record(['/interfaces'], ['/interfaces/interface']));
    expect($partial->state())->toBe(AssociationState::Partial);
});

test('unsupported can be replaced by a later verification', function (): void {
    $again = association()->markUnsupported()->verify(record(['/interfaces']));
    expect($again->state())->toBe(AssociationState::Verified);
});
