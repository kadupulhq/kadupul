<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ModelDrivenWorkflow;

use Kadupul\Kernel;
use Kadupul\Monitoring\Application\ApproveBinding;
use Kadupul\Monitoring\Application\DiscoverDeviceCapabilities;
use Kadupul\Monitoring\Domain\BindingApprovalDenied;
use Kadupul\Monitoring\Domain\BindingStatus;
use Kadupul\Monitoring\Domain\Capability;
use Kadupul\Monitoring\Domain\CapabilityStatus;
use Kadupul\Monitoring\Domain\ModelReference;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryDeviceCapabilityStore;
use Kadupul\Monitoring\Infrastructure\Workflow\BindingApprovalGuard;
use Kadupul\Monitoring\Infrastructure\Workflow\WorkflowBindingApprovalAuthorizer;
use Kadupul\Tests\Monitoring\BindingFixture;
use Kadupul\Tests\Monitoring\Fakes\FakeSnmpCapabilityProvider;
use Kadupul\Tests\Monitoring\Fakes\RecordingAuditTrail;
use Kadupul\Tests\Monitoring\RegistryFixture;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Workflow\Dumper\MermaidDumper;
use Symfony\Component\Workflow\WorkflowInterface;

// The workflows are a second statement of rules the domain already enforces.
// These tests compare them with the domain for every pair of states, so a rule
// changed on one side only fails here, and they boot the real container to
// check the authorizer is the one wired.

beforeEach(function (): void {
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $this->services = $this->kernel->getContainer()->get('test.service_container');
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

dataset('binding state pairs', function (): iterable {
    foreach (BindingStatus::cases() as $from) {
        foreach (BindingStatus::cases() as $to) {
            yield $from->value . ' to ' . $to->value => [$from, $to];
        }
    }
});

test('the binding workflow allows exactly the moves the domain allows', function (BindingStatus $from, BindingStatus $to): void {
    expect(reachable(workflow('binding'), $from->value, $to->value))->toBe($from->canMoveTo($to));
})->with('binding state pairs');

test('the binding workflow has exactly the domain states', function (): void {
    expect(array_keys(workflow('binding')->getDefinition()->getPlaces()))->toEqualCanonicalizing(array_map(static fn(BindingStatus $s): string => $s->value, BindingStatus::cases()))
        ->and(workflow('binding')->getDefinition()->getInitialPlaces())->toBe([BindingStatus::Proposed->value]);
});

dataset('capability state pairs', function (): iterable {
    foreach (CapabilityStatus::cases() as $from) {
        foreach (CapabilityStatus::cases() as $to) {
            if ($from !== $to) {
                yield $from->value . ' to ' . $to->value => [$from, $to];
            }
        }
    }
});

// What rediscovery would store: seed the stored state, let a provider
// report the new one, and see whether the report took effect.
test('the capability workflow allows exactly the changes discovery stores', function (CapabilityStatus $from, CapabilityStatus $to): void {
    $model = new ModelReference('snmp-mib', RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);
    $store = new InMemoryDeviceCapabilityStore();
    $store->replace(42, [new Capability($model, 'snmp', $from)]);
    $provider = new FakeSnmpCapabilityProvider();
    $provider->report(42, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV, $to);

    (new DiscoverDeviceCapabilities([$provider], $store, RegistryFixture::catalog()))(42);

    $stored = $store->capabilitiesFor(42);
    expect($stored)->toHaveCount(1)
        ->and(reachable(workflow('capability'), $from->value, $to->value))->toBe($stored[0]->status === $to, sprintf('discovery %s the move from %s to %s', $stored[0]->status === $to ? 'stores' : 'refuses', $from->value, $to->value));
})->with('capability state pairs');

test('the capability workflow has exactly the domain states', function (): void {
    expect(array_keys(workflow('capability')->getDefinition()->getPlaces()))->toEqualCanonicalizing(array_map(static fn(CapabilityStatus $s): string => $s->value, CapabilityStatus::cases()))
        ->and(workflow('capability')->getDefinition()->getInitialPlaces())->toBe([CapabilityStatus::Advertised->value]);
});

test('approval is decided by the workflow guard and still denied without a signed in actor', function (): void {
    expect($this->services->get('test.model_driven.binding_authorizer'))->toBeInstanceOf(WorkflowBindingApprovalAuthorizer::class);
    $dispatcher = $this->kernel->getContainer()->get('event_dispatcher');
    expect($dispatcher)->toBeInstanceOf(EventDispatcherInterface::class);
    $guards = array_filter(
        $dispatcher->getListeners('workflow.metric_binding.guard.approve'),
        static fn(mixed $listener): bool => is_array($listener) && $listener[0] instanceof BindingApprovalGuard,
    );
    expect($guards)->toHaveCount(1);

    $approve = $this->services->get('test.model_driven.approve_binding');
    expect($approve)->toBeInstanceOf(ApproveBinding::class);
    expect(fn() => $approve->approve(BindingFixture::key(), '1'))->toThrow(function (BindingApprovalDenied $denied): void {
        expect($denied->getMessage())->toContain('not authorized');
    }, message: 'Approval without a signed-in actor must be denied.');

    $audit = $this->services->get('test.model_driven.audit_trail');
    expect($audit)->toBeInstanceOf(RecordingAuditTrail::class)
        ->and($audit->events)->toHaveCount(1)
        ->and($audit->events[0]->decision)->toBe('denied');
});

test('the rrd write gate stays closed', function (): void {
    expect($this->kernel->getContainer()->getParameter('kadupul.monitoring.rrd_writes_enabled'))->toBeFalse();
});

test('the documented diagrams match the workflows', function (): void {
    $document = file_get_contents(dirname(__DIR__, 2) . '/docs/model-driven-monitoring-workflows.md');
    expect($document)->toBeString();
    $dumper = new MermaidDumper(MermaidDumper::TRANSITION_TYPE_STATEMACHINE);
    foreach (['capability', 'metric_binding'] as $name) {
        $workflow = $this->services->get($name === 'capability' ? 'test.model_driven.capability_workflow' : 'test.model_driven.binding_workflow');
        expect($workflow)->toBeInstanceOf(WorkflowInterface::class)
            ->and($document)->toInclude(trim($dumper->dump($workflow->getDefinition())), sprintf('docs/model-driven-monitoring-workflows.md is out of date for %s; regenerate it with bin/console workflow:dump.', $name));
    }
});

function workflow(string $which): WorkflowInterface
{
    $workflow = test()->services->get($which === 'binding' ? 'test.model_driven.binding_workflow' : 'test.model_driven.capability_workflow');
    expect($workflow)->toBeInstanceOf(WorkflowInterface::class);

    return $workflow;
}

function reachable(WorkflowInterface $workflow, string $from, string $to): bool
{
    foreach ($workflow->getDefinition()->getTransitions() as $transition) {
        if (in_array($from, $transition->getFroms(), true) && in_array($to, $transition->getTos(), true)) {
            return true;
        }
    }

    return false;
}
