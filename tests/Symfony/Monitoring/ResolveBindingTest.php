<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\ResolveBinding;

use Kadupul\Monitoring\Application\Port\BindingRepository;
use Kadupul\Monitoring\Application\ResolveBinding;
use Kadupul\Monitoring\Contract\BindingCatalog;
use Kadupul\Monitoring\Contract\BindingResolution;
use Kadupul\Monitoring\Contract\ResolutionStatus;
use Kadupul\Monitoring\Contract\RrdDataSourceType as ContractRrdDataSourceType;
use Kadupul\Monitoring\Contract\WriterOwnership as ContractWriterOwnership;
use Kadupul\Monitoring\Domain\BindingKey;
use Kadupul\Monitoring\Domain\BindingStatus;
use Kadupul\Monitoring\Domain\MetricBinding;
use Kadupul\Monitoring\Domain\OwnershipClaimRefused;
use Kadupul\Monitoring\Domain\RrdDataSourceType;
use Kadupul\Monitoring\Domain\StorageField;
use Kadupul\Monitoring\Domain\WriterOwnership;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryBindingRepository;
use Kadupul\Monitoring\Infrastructure\Persistence\WriterOwnershipRegistry;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Tests\Monitoring\BindingFixture;
use Kadupul\Tests\Monitoring\Fakes\FixedWriterOwnershipProbe;

beforeEach(function (): void {
    $this->bindings = new InMemoryBindingRepository();
    $this->legacy = new FixedWriterOwnershipProbe();
    $this->owners = new WriterOwnershipRegistry($this->legacy);
});

test('a missing binding does not resolve', function (): void {
    $resolution = resolve();

    expect($resolution->status)->toBe(ResolutionStatus::NoBinding)
        ->and($resolution->isResolved())->toBeFalse()
        ->and($resolution->storage)->toBeNull()
        ->and($resolution->ownership)->toBeNull()
        ->and($resolution->bindingId)->toBeNull()
        ->and($resolution->reason)->toContain('No binding')
        ->and($resolution->metric->toString())->toBe('interface.in_octets')
        ->and($resolution->resource->toString())->toBe('interface/eth0');
});

test('a proposed or rejected binding is not approved and carries no storage', function (): void {
    $this->bindings->save(BindingFixture::binding());
    expect(resolve()->status)->toBe(ResolutionStatus::NotApproved);

    $this->bindings->save(BindingFixture::binding()->withStatus(BindingStatus::Rejected));
    $resolution = resolve();

    expect($resolution->status)->toBe(ResolutionStatus::NotApproved)
        ->and($resolution->storage)->toBeNull()
        ->and($resolution->bindingId)->toBe(BindingFixture::key()->bindingId())
        ->and($resolution->reason)->toContain('rejected');
});

test('an approved legacy field resolves but stays owned by the legacy poller', function (): void {
    $this->bindings->save(BindingFixture::binding()->withStatus(BindingStatus::Approved));
    $this->legacy->owners[BindingFixture::field()->toString()] = WriterOwnership::LegacyPoller;

    $resolution = resolve();

    expect($resolution->status)->toBe(ResolutionStatus::Resolved)
        ->and($resolution->ownership)->toBe(ContractWriterOwnership::LegacyPoller)
        ->and($resolution->permitsModelDrivenWrites())->toBeFalse()
        ->and($resolution->rrdDataSourceName)->toBe('traffic_in')
        ->and($resolution->rrdDataSourceType)->toBe(ContractRrdDataSourceType::Counter)
        ->and($resolution->packName)->toBe('openconfig-interfaces')
        ->and($resolution->packVersion)->toBe('1.0.0');
});

test('only an explicit claim makes a field model driven', function (): void {
    $this->bindings->save(BindingFixture::binding()->withStatus(BindingStatus::Approved));
    expect(resolve()->ownership)->toBe(ContractWriterOwnership::Unassigned);

    expect($this->owners->claim(BindingFixture::field()))->toBe(WriterOwnership::ModelDriven)
        ->and($this->owners->claim(BindingFixture::field()))->toBe(WriterOwnership::ModelDriven, 'claiming again is a no-op');

    $resolution = resolve();
    expect($resolution->ownership)->toBe(ContractWriterOwnership::ModelDriven)
        ->and($resolution->permitsModelDrivenWrites())->toBeTrue();
});

test('a claim on a legacy field is refused', function (): void {
    foreach ([WriterOwnership::LegacyPoller, WriterOwnership::Conflict] as $legacy) {
        $this->legacy->owners[BindingFixture::field()->toString()] = $legacy;
        expect(fn() => $this->owners->claim(BindingFixture::field()))->toThrow(function (OwnershipClaimRefused $e): void {
            expect($e->getMessage())->toContain('no handoff');
        }, message: 'Claimed a field reported as ' . $legacy->value);
    }
    expect($this->owners->claims())->toBe([]);
});

test('when both sides claim the field it is a conflict', function (): void {
    $this->bindings->save(BindingFixture::binding()->withStatus(BindingStatus::Approved)->withStatus(BindingStatus::Verified));
    $this->owners->claim(BindingFixture::field());
    $this->legacy->owners[BindingFixture::field()->toString()] = WriterOwnership::LegacyPoller;

    expect($this->owners->claim(BindingFixture::field()))->toBe(WriterOwnership::Conflict)
        ->and(resolve()->ownership)->toBe(ContractWriterOwnership::Conflict)
        ->and(resolve()->permitsModelDrivenWrites())->toBeFalse();
});

test('duplicate stored bindings are ambiguous not picked', function (): void {
    $approved = BindingFixture::binding()->withStatus(BindingStatus::Approved);
    $duplicates = new class ([$approved, BindingFixture::binding(field: BindingFixture::field(8, 'traffic_in'))->withStatus(BindingStatus::Approved)]) implements BindingRepository {
        /** @param list<MetricBinding> $found */
        public function __construct(private readonly array $found) {}

        public function matching(BindingKey $key): array
        {
            return $this->found;
        }

        public function writingTo(StorageField $field): array
        {
            return [];
        }

        public function forDevice(int $deviceId): array
        {
            return $this->found;
        }

        public function save(MetricBinding $binding): void
        {
            throw new \LogicException('Resolution must not write.');
        }
    };

    $resolution = (new ResolveBinding($duplicates, $this->owners))->resolve(42, new MetricId('interface.in_octets'), new ResourceId('interface', 'eth0'), 'snmp');

    expect($resolution->status)->toBe(ResolutionStatus::Ambiguous)
        ->and($resolution->storage)->toBeNull()
        ->and($resolution->reason)->toContain('7:traffic_in')
        ->toContain('8:traffic_in');
});

test('an invalid request is reported as no binding', function (): void {
    $resolution = (new ResolveBinding($this->bindings, $this->owners))->resolve(42, new MetricId('interface.in_octets'), new ResourceId('interface', 'eth0'), 'telnet');

    expect($resolution->status)->toBe(ResolutionStatus::NoBinding)
        ->and($resolution->reason)->toContain('telnet');
});

test('the storage reference names the file opaquely and never a path', function (): void {
    $this->bindings->save(BindingFixture::binding()->withStatus(BindingStatus::Approved));
    $this->bindings->save(BindingFixture::binding(key: BindingFixture::key(metric: 'interface.out_octets'), field: BindingFixture::field(7, 'traffic_out'))->withStatus(BindingStatus::Approved));

    $in = resolve();
    $out = resolve('interface.out_octets');

    expect($in->storage)->not->toBeNull()
        ->and($out->storage)->not->toBeNull()
        ->and($in->storage->equals($out->storage))->toBeTrue('two fields of one RRD file share the file reference')
        ->and($out->rrdDataSourceName)->not->toBe($in->rrdDataSourceName)
        ->and($in->storage->toString())->not->toMatch('/path_rra|\.rrd|\//');
});

test('contract enums mirror the domain enums', function (): void {
    expect(array_column(ContractWriterOwnership::cases(), 'value'))->toBe(array_column(WriterOwnership::cases(), 'value'))
        ->and(array_column(ContractRrdDataSourceType::cases(), 'value'))->toBe(array_column(RrdDataSourceType::cases(), 'value'))
        ->and(new ResolveBinding($this->bindings, $this->owners))->toBeInstanceOf(BindingCatalog::class);
});

function resolve(string $metric = 'interface.in_octets'): BindingResolution
{
    return (new ResolveBinding(test()->bindings, test()->owners))->resolve(42, new MetricId($metric), new ResourceId('interface', 'eth0'), 'snmp');
}
