<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\ApproveBinding;

use Kadupul\Monitoring\Application\ApproveBinding;
use Kadupul\Monitoring\Domain\BindingApprovalDenied;
use Kadupul\Monitoring\Domain\BindingStatus;
use Kadupul\Monitoring\Domain\BindingTransitionRejected;
use Kadupul\Monitoring\Domain\WriterOwnership;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryBindingRepository;
use Kadupul\Monitoring\Infrastructure\Persistence\WriterOwnershipRegistry;
use Kadupul\Tests\Monitoring\BindingFixture;
use Kadupul\Tests\Monitoring\Fakes\FakeBindingApprovalAuthorizer;
use Kadupul\Tests\Monitoring\Fakes\FixedWriterOwnershipProbe;

beforeEach(function (): void {
    $this->bindings = new InMemoryBindingRepository();
    $this->bindings->save(BindingFixture::binding());
});

test('without an authorizer nothing is approved', function (): void {
    assertDenied(fn() => (new ApproveBinding($this->bindings))->approve(BindingFixture::key(), 'admin'), 'No binding approval authorizer');
});

test('an unauthorized or anonymous actor is denied', function (): void {
    $authorizer = new FakeBindingApprovalAuthorizer(['admin']);
    $approve = new ApproveBinding($this->bindings, $authorizer);

    assertDenied(fn() => $approve->approve(BindingFixture::key(), 'guest'), 'guest is not authorized');
    assertDenied(fn() => $approve->approve(BindingFixture::key(), ' '), 'actor id is required');
    expect($authorizer->asked)->toBe(['guest ' . BindingFixture::key()->bindingId()]);
});

test('authorization is checked before the store is read', function (): void {
    $approve = new ApproveBinding(new InMemoryBindingRepository(), new FakeBindingApprovalAuthorizer([]));

    // An unknown key must not be distinguishable from a denied one.
    assertDenied(fn() => $approve->approve(BindingFixture::key(identity: 'nope'), 'guest'), 'not authorized');
});

test('an authorized actor approves a proposed binding', function (): void {
    $approved = (new ApproveBinding($this->bindings, new FakeBindingApprovalAuthorizer(['admin'])))->approve(BindingFixture::key(), 'admin');

    expect($approved->status)->toBe(BindingStatus::Approved)
        ->and($this->bindings->matching(BindingFixture::key())[0])->toBe($approved);
});

test('approving an unknown or rejected binding fails', function (): void {
    $approve = new ApproveBinding($this->bindings, new FakeBindingApprovalAuthorizer(['admin']));
    expect(fn() => $approve->approve(BindingFixture::key(identity: 'eth9'), 'admin'))->toThrow(function (BindingTransitionRejected $e): void {
        expect($e->getMessage())->toContain('No binding');
    }, message: 'Approved a binding that does not exist');
    $this->bindings->save(BindingFixture::binding()->withStatus(BindingStatus::Rejected));

    $this->expectException(BindingTransitionRejected::class);
    $approve->approve(BindingFixture::key(), 'admin');
});

test('approval never changes writer ownership', function (): void {
    $registry = new WriterOwnershipRegistry(new FixedWriterOwnershipProbe([BindingFixture::field()->toString() => WriterOwnership::LegacyPoller]));
    $before = $registry->ownership(BindingFixture::field());

    (new ApproveBinding($this->bindings, new FakeBindingApprovalAuthorizer(['admin'])))->approve(BindingFixture::key(), 'admin');

    expect($before)->toBe(WriterOwnership::LegacyPoller)
        ->and($registry->ownership(BindingFixture::field()))->toBe($before)
        ->and($registry->claims())->toBe([]);
});

function assertDenied(\Closure $approve, string $message): void
{
    expect(fn() => $approve())->toThrow(function (BindingApprovalDenied $e) use (&$message): void {
        expect($e->getMessage())->toContain($message);
    }, message: 'Expected the approval to be denied.');
    expect(test()->bindings->matching(BindingFixture::key())[0]->status)->toBe(BindingStatus::Proposed);
}
