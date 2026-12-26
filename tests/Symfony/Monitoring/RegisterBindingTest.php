<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\RegisterBinding;

use Kadupul\Monitoring\Application\RegisterBinding;
use Kadupul\Monitoring\Domain\BindingConflict;
use Kadupul\Monitoring\Domain\BindingMatch;
use Kadupul\Monitoring\Domain\BindingOrigin;
use Kadupul\Monitoring\Domain\BindingStatus;
use Kadupul\Monitoring\Domain\InvalidBinding;
use Kadupul\Monitoring\Domain\MatchConfidence;
use Kadupul\Monitoring\Domain\RrdDataSourceType;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryBindingRepository;
use Kadupul\Tests\Monitoring\BindingFixture;

beforeEach(function (): void {
    $this->bindings = new InMemoryBindingRepository();
    $this->register = new RegisterBinding($this->bindings);
});

test('registering the same binding twice is a no op', function (): void {
    $first = $this->register->register(BindingFixture::binding());
    $again = $this->register->register(BindingFixture::binding(provenance: BindingFixture::binding()->provenance));

    expect($again)->toBe($first)
        ->and($this->bindings->matching(BindingFixture::key()))->toHaveCount(1);
});

test('repeating an already approved binding keeps its approval', function (): void {
    $this->bindings->save(BindingFixture::binding()->withStatus(BindingStatus::Approved));

    expect($this->register->register(BindingFixture::binding())->status)->toBe(BindingStatus::Approved);
});

test('redefining a key is rejected and leaves the original', function (): void {
    $this->register->register(BindingFixture::binding());

    foreach ([
        'another field' => BindingFixture::binding(field: BindingFixture::field(9, 'traffic_in')),
        'another type' => BindingFixture::binding(type: RrdDataSourceType::Derive),
    ] as $name => $conflicting) {
        expect(fn() => $this->register->register($conflicting))->toThrow(function (BindingConflict $e) use (&$name): void {
            expect($e->getMessage())->toInclude(BindingFixture::key()->bindingId(), $name);
        }, message: $name . ' was accepted');
    }
    expect($this->bindings->matching(BindingFixture::key())[0]->definitionEquals(BindingFixture::binding()))->toBeTrue();
});

test('a rejected binding makes way for a new definition', function (): void {
    $this->bindings->save(BindingFixture::binding()->withStatus(BindingStatus::Rejected));

    $replacement = $this->register->register(BindingFixture::binding(field: BindingFixture::field(9, 'traffic_in')));
    $reused = $this->register->register(BindingFixture::binding(key: BindingFixture::key(identity: 'eth1')));

    expect($this->bindings->matching(BindingFixture::key())[0])->toBe($replacement)
        ->and($reused->status)->toBe(BindingStatus::Proposed);
});

test('two keys cannot share one storage field', function (): void {
    $this->register->register(BindingFixture::binding());

    $this->expectException(BindingConflict::class);
    $this->expectExceptionMessage('7:traffic_in');
    $this->register->register(BindingFixture::binding(key: BindingFixture::key(identity: 'eth1')));
});

test('several fields of one rrd file bind to different keys', function (): void {
    $this->register->register(BindingFixture::binding());
    $this->register->register(BindingFixture::binding(key: BindingFixture::key(metric: 'interface.out_octets'), field: BindingFixture::field(7, 'traffic_out')));

    expect($this->bindings->forDevice(42))->toHaveCount(2);
});

test('a new binding starts as proposed', function (): void {
    $this->expectException(InvalidBinding::class);
    $this->expectExceptionMessage('proposed');

    $this->register->register(BindingFixture::binding()->withStatus(BindingStatus::Approved));
});

test('a confirmed legacy match becomes a proposed legacy discovered binding', function (): void {
    $match = new BindingMatch(MatchConfidence::Confirmed, ['ifName eth0 matches', 'traffic_in carries interface.in_octets'], BindingFixture::field(), RrdDataSourceType::Counter);

    $binding = $this->register->discovered(BindingFixture::key(), 'openconfig-interfaces', '1.0.0', $match, new \DateTimeImmutable('2026-10-23T14:05:00Z'));

    expect($binding->status)->toBe(BindingStatus::Proposed)
        ->and($binding->provenance->origin)->toBe(BindingOrigin::LegacyDiscovered)
        ->and($binding->provenance->sourceDetail)->toBe('ifName eth0 matches; traffic_in carries interface.in_octets')
        ->and($this->bindings->matching(BindingFixture::key())[0])->toBe($binding);
});

test('an ambiguous or heuristic match is never bound', function (): void {
    foreach ([MatchConfidence::Ambiguous, MatchConfidence::Heuristic, MatchConfidence::None] as $confidence) {
        expect(fn() => $this->register->discovered(BindingFixture::key(), 'openconfig-interfaces', '1.0.0', new BindingMatch($confidence, ['two candidates'], BindingFixture::field(), RrdDataSourceType::Counter), new \DateTimeImmutable()))->toThrow(function (InvalidBinding $e) use (&$confidence): void {
            expect($e->getMessage())->toContain($confidence->value);
        }, message: $confidence->value . ' was bound');
    }
    expect($this->bindings->forDevice(42))->toBe([]);
});
