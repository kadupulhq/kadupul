<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\WriterOwnershipRegistry;

use Kadupul\Monitoring\Domain\OwnershipClaimRefused;
use Kadupul\Monitoring\Domain\StorageField;
use Kadupul\Monitoring\Domain\WriterOwnership;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryWriterClaimStore;
use Kadupul\Monitoring\Infrastructure\Persistence\WriterClaimStore;
use Kadupul\Monitoring\Infrastructure\Persistence\WriterOwnershipRegistry;
use Kadupul\Tests\Monitoring\BindingFixture;
use Kadupul\Tests\Monitoring\Fakes\FixedWriterOwnershipProbe;

// The claim rules, independent of where claims are kept.

beforeEach(function (): void {
    $this->legacy = new FixedWriterOwnershipProbe([BindingFixture::field(7, 'traffic_in')->toString() => WriterOwnership::LegacyPoller]);
    $this->store = new InMemoryWriterClaimStore();
    $this->registry = new WriterOwnershipRegistry($this->legacy, $this->store);
});

test('without a claim the legacy answer stands', function (): void {
    expect($this->registry->ownership(BindingFixture::field(7, 'traffic_in')))->toBe(WriterOwnership::LegacyPoller)
        ->and($this->registry->ownership(BindingFixture::field(9, 'traffic_in')))->toBe(WriterOwnership::Unassigned)
        ->and($this->store->all())->toBe([]);
});

test('a legacy field is refused and nothing is recorded', function (): void {
    expect(fn() => $this->registry->claim(BindingFixture::field(7, 'traffic_in')))->toThrow(function (OwnershipClaimRefused $e): void {
        expect($e->getMessage())->toContain('no handoff');
    }, message: 'Claimed a field the legacy poller writes.');
    expect($this->store->all())->toBe([])
        ->and($this->registry->ownership(BindingFixture::field(7, 'traffic_in')))->toBe(WriterOwnership::LegacyPoller);
});

test('a claim is kept by the store and seen by another registry', function (): void {
    $field = BindingFixture::field(9, 'traffic_in');

    expect($this->registry->claim($field))->toBe(WriterOwnership::ModelDriven)
        ->and((new WriterOwnershipRegistry($this->legacy, $this->store))->ownership($field))->toBe(WriterOwnership::ModelDriven)
        ->and($this->registry->claim($field))->toBe(WriterOwnership::ModelDriven, 'claiming again changes nothing')
        ->and($this->store->all())->toHaveCount(1)
        ->and($this->store->all()[0]->equals($field))->toBeTrue();
});

test('a claim lost to a concurrent writer reports the stored owner', function (): void {
    $field = BindingFixture::field(9, 'traffic_in');
    $raced = new class ($field) implements WriterClaimStore {
        public int $recorded = 0;

        public function __construct(private StorageField $winner) {}

        public function holds(StorageField $field): bool
        {
            // The other writer commits between this check and the insert.
            return $this->recorded > 0;
        }

        public function record(StorageField $field): bool
        {
            ++$this->recorded;

            return false;
        }

        public function all(): array
        {
            return [$this->winner];
        }
    };

    expect((new WriterOwnershipRegistry($this->legacy, $raced))->claim($field))->toBe(WriterOwnership::ModelDriven)
        ->and($raced->recorded)->toBe(1);
});

test('a legacy writer appearing after the claim is a conflict', function (): void {
    $field = BindingFixture::field(9, 'traffic_in');
    $this->registry->claim($field);
    $this->legacy->owners[$field->toString()] = WriterOwnership::LegacyPoller;

    expect($this->registry->ownership($field))->toBe(WriterOwnership::Conflict)
        ->and($this->registry->claim($field))->toBe(WriterOwnership::Conflict);
});

test('the in memory store tells fields of one file apart', function (): void {
    expect($this->store->record(BindingFixture::field(9, 'traffic_in')))->toBeTrue()
        ->and($this->store->record(BindingFixture::field(9, 'traffic_in')))->toBeFalse()
        ->and($this->store->holds(BindingFixture::field(9, 'Traffic_in')))->toBeFalse()
        ->and($this->store->record(BindingFixture::field(9, 'Traffic_in')))->toBeTrue()
        ->and($this->store->all())->toHaveCount(2);
});
