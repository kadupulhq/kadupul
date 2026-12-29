<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\ModelDrivenWiring;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\RecordSamples;
use Kadupul\Graphing\Application\Port\Clock as GraphingClock;
use Kadupul\Graphing\Application\Port\RrdTargetLocator;
use Kadupul\Graphing\Application\Port\StorageRejected;
use Kadupul\Graphing\Infrastructure\Clock\SymfonyClock as GraphingSymfonyClock;
use Kadupul\Kernel;
use Kadupul\ModelRegistry\Contract\ModelCatalog;
use Kadupul\Monitoring\Application\ApproveBinding;
use Kadupul\Monitoring\Contract\StorageReference;
use Kadupul\Monitoring\Domain\BindingApprovalDenied;
use Kadupul\Monitoring\Domain\BindingKey;
use Kadupul\Monitoring\Domain\PlanActivationDenied;
use Kadupul\Monitoring\Infrastructure\Persistence\DbalBindingRepository;
use Kadupul\Monitoring\Infrastructure\Persistence\DbalWriterClaimStore;
use Kadupul\Monitoring\Infrastructure\Persistence\WriterOwnershipRegistry;
use Kadupul\Telemetry\Application\Contract\Clock as TelemetryClock;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Telemetry\Contract\SampleSink;
use Kadupul\Telemetry\Infrastructure\Clock\SymfonyClock as TelemetrySymfonyClock;
use Kadupul\Tests\Graphing\GraphingSamples;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

// Boots the real container because a service that compiles can still be wired
// to the wrong implementation, and the sink must never write by default.

beforeEach(function (): void {
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $this->services = $this->kernel->getContainer()->get('test.service_container');
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

dataset('wired services', function (): iterable {
    foreach ([
        'sample_sink',
        'binding_catalog',
        'model_catalog',
        'telemetry_clock',
        'graphing_clock',
        'rrd_locator',
        'register_model',
        'record_device_observation',
        'lookup_model',
        'resolve_dependencies',
        'register_binding',
        'approve_binding',
        'activate_collection_plan',
        'discover_device_capabilities',
        'monitoring_planner',
        'counter_normalizer',
        'plan_serializer',
        'pack_reader',
        'binding_repository',
        'writer_ownership',
    ] as $name) {
        yield $name => [$name];
    }
});

test('every wired service resolves', function (string $name): void {
    expect($this->services->get('test.model_driven.' . $name))->toBeObject();
})->with('wired services');

test('the default activation policy denies a request even for an unknown plan', function (): void {
    $activation = $this->services->get('test.model_driven.activate_collection_plan');

    expect(fn() => $activation->activate('00000000-0000-4000-8000-000000000001', '1'))
        ->toThrow(PlanActivationDenied::class, 'activation policy');
});

test('the ordinary application router exposes no remote collector intake', function (): void {
    $request = Request::create('/collector/v1/samples', 'POST');
    $router = $this->services->get('router');

    expect(fn() => $router->matchRequest($request))->toThrow(ResourceNotFoundException::class);
});

test('rrd writes are disabled by default', function (): void {
    expect($this->kernel->getContainer()->getParameter('kadupul.monitoring.rrd_writes_enabled'))->toBeFalse();
});

test('no environment variable can open the write gate', function (): void {
    $definition = file_get_contents(dirname(__DIR__, 2) . '/config/services.yaml');
    expect($definition)->toBeString()
        ->toMatch('/^\s+kadupul\.monitoring\.rrd_writes_enabled: false\s*$/m')
        ->not->toMatch('/%env\([^)]*\)%[^\n]*rrd_writes|rrd_writes[^\n]*%env\(/');
});

test('the sample sink is the guarded rrd sink', function (): void {
    expect($this->services->get('test.model_driven.sample_sink'))->toBeInstanceOf(RecordSamples::class)
        ->and($this->services->get('test.model_driven.sample_sink'))->toBeInstanceOf(SampleSink::class);
});

test('the default sink rejects every sample because writes are disabled', function (): void {
    $sink = $this->services->get('test.model_driven.sample_sink');
    $report = $sink->accept([
        GraphingSamples::sample(CounterValue::fromInt(5), GraphingSamples::EPOCH),
        GraphingSamples::sample(CounterValue::fromInt(6), GraphingSamples::EPOCH + 60),
    ]);

    expect($report->count())->toBe(2);
    foreach ($report->outcomes() as $outcome) {
        expect($outcome->reason)->toBe(RejectionReason::WritesDisabled);
    }
});

test('the clock ports are the symfony adapters', function (): void {
    expect($this->services->get('test.model_driven.telemetry_clock'))->toBeInstanceOf(TelemetrySymfonyClock::class)
        ->and($this->services->get('test.model_driven.telemetry_clock'))->toBeInstanceOf(TelemetryClock::class)
        ->and($this->services->get('test.model_driven.graphing_clock'))->toBeInstanceOf(GraphingSymfonyClock::class)
        ->and($this->services->get('test.model_driven.graphing_clock'))->toBeInstanceOf(GraphingClock::class);
});

test('unconfigured rrd storage refuses instead of guessing', function (): void {
    $locator = $this->services->get('test.model_driven.rrd_locator');
    expect($locator)->toBeInstanceOf(RrdTargetLocator::class);

    $this->expectException(StorageRejected::class);
    $this->expectExceptionMessage('not configured');
    $locator->locate(new StorageReference('local-data:7'));
});

test('bindings and claims are the database stores on the main connection', function (): void {
    expect($this->services->get('test.model_driven.binding_repository'))->toBeInstanceOf(DbalBindingRepository::class);
    $ownership = $this->services->get('test.model_driven.writer_ownership');
    expect($ownership)->toBeInstanceOf(WriterOwnershipRegistry::class);
    $claims = (new \ReflectionProperty(WriterOwnershipRegistry::class, 'claims'))->getValue($ownership);
    expect($claims)->toBeInstanceOf(DbalWriterClaimStore::class);

    $main = $this->services->get('test.model_driven.main_connection');
    expect($main)->toBeInstanceOf(Connection::class);
    foreach ([$this->services->get('test.model_driven.binding_repository'), $claims] as $store) {
        expect((new \ReflectionProperty($store, 'database'))->getValue($store))->toBe($main);
    }
    // Resolving the stores must not open a connection; the test kernel has no database.
    expect($main->isConnected())->toBeFalse();
});

test('binding approval is denied because no authorizer is wired', function (): void {
    $approve = $this->services->get('test.model_driven.approve_binding');
    expect($approve)->toBeInstanceOf(ApproveBinding::class);

    $this->expectException(BindingApprovalDenied::class);
    $approve->approve(new BindingKey(1, new MetricId('interface.in_octets'), new ResourceId('interface', 'eth0'), 'snmp'), 'admin');
});

test('the model catalog is the registry contract', function (): void {
    expect($this->services->get('test.model_driven.model_catalog'))->toBeInstanceOf(ModelCatalog::class);
});
