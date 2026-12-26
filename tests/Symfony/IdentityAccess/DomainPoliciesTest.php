<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\DomainPolicies;

use Kadupul\IdentityAccess\Domain\GraphAuthMode;
use Kadupul\IdentityAccess\Domain\PasswordComplexity;
use Kadupul\IdentityAccess\Domain\Policy\DeviceVisibilityPolicy;
use Kadupul\IdentityAccess\Domain\Policy\GraphVisibilityPolicy;
use Kadupul\IdentityAccess\Domain\Policy\LockoutPolicy;
use Kadupul\IdentityAccess\Domain\Policy\PasswordComplexityPolicy;
use Kadupul\IdentityAccess\Domain\Policy\PrincipalVisibilityProfile;
use Kadupul\IdentityAccess\Domain\Policy\TreeVisibilityPolicy;
use Kadupul\IdentityAccess\Domain\Policy\VisibilityRuleSet;
use Kadupul\IdentityAccess\Domain\VisibilityDefault;

test('device visibility enforces exceptions and auth modes', function (): void {
    $policy = new DeviceVisibilityPolicy();
    $allowExceptDevice5 = new PrincipalVisibilityProfile(
        graphs: new VisibilityRuleSet(VisibilityDefault::Deny),
        devices: new VisibilityRuleSet(VisibilityDefault::Allow, [5]),
        trees: new VisibilityRuleSet(VisibilityDefault::Allow),
        graphTemplates: new VisibilityRuleSet(VisibilityDefault::Allow),
    );

    // Explicit device exception is never bypassed in DeviceOnly mode.
    expect($policy->canViewDevice(5, GraphAuthMode::DeviceOnly, [$allowExceptDevice5]))->toBeFalse()
        ->and($policy->canViewDevice(6, GraphAuthMode::DeviceOnly, [$allowExceptDevice5]))->toBeTrue();

    // In Restrictive mode, device 6 with graph 10 on allowed template 2 is visible; device 5 is denied.
    $graphs = [['graphId' => 10, 'graphTemplateId' => 2]];
    expect($policy->canViewDevice(5, GraphAuthMode::Restrictive, [$allowExceptDevice5], $graphs))->toBeFalse()
        ->and($policy->canViewDevice(6, GraphAuthMode::Restrictive, [$allowExceptDevice5], $graphs))->toBeTrue();

    // An enabled group profile granting device 5 makes it visible through union semantics.
    $groupGrantingDevice5 = new PrincipalVisibilityProfile(
        graphs: new VisibilityRuleSet(VisibilityDefault::Deny),
        devices: new VisibilityRuleSet(VisibilityDefault::Deny, [5]),
        trees: new VisibilityRuleSet(VisibilityDefault::Deny),
        graphTemplates: new VisibilityRuleSet(VisibilityDefault::Deny),
    );
    expect($policy->canViewDevice(5, GraphAuthMode::DeviceOnly, [$allowExceptDevice5, $groupGrantingDevice5]))->toBeTrue();
});

test('graph visibility across all four modes', function (): void {
    $policy = new GraphVisibilityPolicy();
    $profile = new PrincipalVisibilityProfile(
        graphs: new VisibilityRuleSet(VisibilityDefault::Deny),
        devices: new VisibilityRuleSet(VisibilityDefault::Deny, [10]),
        trees: new VisibilityRuleSet(VisibilityDefault::Deny),
        graphTemplates: new VisibilityRuleSet(VisibilityDefault::Deny, [20]),
    );

    // Device 10 allowed, template 99 denied.
    expect($policy->canViewGraph(1, 10, 99, GraphAuthMode::Permissive, [$profile]))->toBeTrue()
        ->and($policy->canViewGraph(1, 10, 99, GraphAuthMode::Restrictive, [$profile]))->toBeFalse()
        ->and($policy->canViewGraph(1, 10, 99, GraphAuthMode::DeviceOnly, [$profile]))->toBeTrue()
        ->and($policy->canViewGraph(1, 10, 99, GraphAuthMode::GraphTemplateOnly, [$profile]))->toBeFalse();

    // Device 10 AND template 20 both allowed passes Restrictive.
    expect($policy->canViewGraph(1, 10, 20, GraphAuthMode::Restrictive, [$profile]))->toBeTrue();
});

test('tree visibility and ownership rules', function (): void {
    $policy = new TreeVisibilityPolicy();
    $denyExceptTree4 = new PrincipalVisibilityProfile(
        graphs: new VisibilityRuleSet(VisibilityDefault::Deny),
        devices: new VisibilityRuleSet(VisibilityDefault::Deny),
        trees: new VisibilityRuleSet(VisibilityDefault::Deny, [4]),
        graphTemplates: new VisibilityRuleSet(VisibilityDefault::Deny),
    );

    expect($policy->canViewTree(4, [$denyExceptTree4]))->toBeTrue()
        ->and($policy->canViewTree(5, [$denyExceptTree4]))->toBeFalse();

    expect($policy->canManageTree(7, 99, true, false))->toBeTrue()
        ->and($policy->canManageTree(7, 7, false, true))->toBeTrue()
        ->and($policy->canManageTree(7, 99, false, true))->toBeFalse()
        ->and($policy->canManageTree(0, 0, true, true))->toBeFalse();
});

test('lockout policy caps window and uses strict expiry', function (): void {
    $disabled = new LockoutPolicy(0, 15);
    expect($disabled->isEnabled())->toBeFalse()
        ->and($disabled->shouldLock(100))->toBeFalse()
        ->and($disabled->hasLockoutExpired(0, 999999))->toBeFalse();

    $capped = new LockoutPolicy(3, 5000);
    expect($capped->unlockMinutes)->toBe(1440)
        ->and($capped->unlockWindowSeconds())->toBe(86400)
        ->and($capped->shouldLock(2))->toBeFalse()
        ->and($capped->shouldLock(3))->toBeTrue()
        ->and($capped->hasLockoutExpired(1000, 87400))->toBeFalse()
        ->and($capped->hasLockoutExpired(1000, 87401))->toBeTrue();

    $manualUnlock = new LockoutPolicy(3, 0);
    expect($manualUnlock->hasLockoutExpired(0, 999999))->toBeFalse();
});

test('password complexity policy reports violations', function (): void {
    $checker = new PasswordComplexity();
    $strict = new PasswordComplexityPolicy(true, 10, true, true, true);
    expect($strict->violations('short', $checker))->toBe(['min_length', 'require_number', 'require_mixed_case', 'require_special'])
        ->and($strict->isSatisfiedBy('ValidPass9!', $checker))->toBeTrue();

    $relaxed = new PasswordComplexityPolicy(false);
    expect($relaxed->isSatisfiedBy('a', $checker))->toBeTrue();
});
