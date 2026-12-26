<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions\ExtensionsDomain;

use Kadupul\Extensions\Domain\PluginMetadata;
use Kadupul\Extensions\Domain\PluginRealmPolicy;
use Kadupul\Extensions\Domain\PluginSlug;
use Kadupul\Extensions\Domain\PluginStatus;

test('plugin slug accepts valid identifiers', function (): void {
    $slug = PluginSlug::fromString('thold_v2-beta');
    expect($slug->value())->toBe('thold_v2-beta')
        ->and((string) $slug)->toBe('thold_v2-beta')
        ->and($slug->equals(PluginSlug::fromString('thold_v2-beta')))->toBeTrue()
        ->and($slug->equals(PluginSlug::fromString('monitor')))->toBeFalse();
});

dataset('invalid slugs', function (): iterable {
    yield 'empty' => [''];
    yield 'traversal' => ['../etc'];
    yield 'dot' => ['plugin.name'];
    yield 'slash' => ['a/b'];
    yield 'leading hyphen' => ['-plugin'];
    yield 'leading underscore' => ['_plugin'];
    yield 'too long' => [str_repeat('a', 33)];
    yield 'space' => ['my plugin'];
});

test('plugin slug rejects unsafe values', function (string $raw): void {
    $this->expectException(\InvalidArgumentException::class);
    PluginSlug::fromString($raw);
})->with('invalid slugs');

test('plugin status maps legacy status codes', function (): void {
    expect(PluginStatus::fromLegacyStatus(0))->toBe(PluginStatus::Discovered)
        ->and(PluginStatus::fromLegacyStatus(1))->toBe(PluginStatus::Enabled)
        ->and(PluginStatus::fromLegacyStatus(2))->toBe(PluginStatus::Installed)
        ->and(PluginStatus::fromLegacyStatus(3))->toBe(PluginStatus::Installed)
        ->and(PluginStatus::fromLegacyStatus(4))->toBe(PluginStatus::Disabled)
        ->and(PluginStatus::fromLegacyStatus(-1))->toBe(PluginStatus::Disabled);

    expect(PluginStatus::Enabled->isActive())->toBeTrue()
        ->and(PluginStatus::Disabled->isActive())->toBeFalse()
        ->and(PluginStatus::Installed->isActive())->toBeFalse()
        ->and(PluginStatus::Discovered->isActive())->toBeFalse();
});

test('plugin metadata validates webpage scheme', function (): void {
    $meta = new PluginMetadata(
        PluginSlug::fromString('monitor'),
        'Device Monitor',
        '2.7',
        'Kadupul',
        'https://example.org/monitor',
    );
    expect($meta->webpage)->toBe('https://example.org/monitor')
        ->and(PluginMetadata::sanitizeWebpage('javascript:alert(1)'))->toBeNull()
        ->and(PluginMetadata::sanitizeWebpage(''))->toBeNull()
        ->and(PluginMetadata::sanitizeWebpage('http://example.org'))->toBe('http://example.org');

    $this->expectException(\InvalidArgumentException::class);
    new PluginMetadata(PluginSlug::fromString('monitor'), 'Monitor', '1.0', '', 'javascript:alert(1)');
});

test('plugin realm policy protects core and reserved realms', function (): void {
    $policy = new PluginRealmPolicy();

    expect($policy->isCoreRealm(0))->toBeTrue()
        ->and($policy->isCoreRealm(15))->toBeTrue()
        ->and($policy->isCoreRealm(99))->toBeTrue()
        ->and($policy->isCoreRealm(100))->toBeFalse();

    expect($policy->canRegisterRealm(100, PluginStatus::Enabled))->toBeTrue()
        ->and($policy->canRegisterRealm(9999, PluginStatus::Enabled))->toBeTrue()
        ->and($policy->canRegisterRealm(100, PluginStatus::Disabled))->toBeFalse()
        ->and($policy->canRegisterRealm(100, PluginStatus::Installed))->toBeFalse()
        ->and($policy->canRegisterRealm(15, PluginStatus::Enabled))->toBeFalse()
        ->and($policy->canRegisterRealm(10000, PluginStatus::Enabled))->toBeFalse();

    $policy->assertRealmRegistrable(105, PluginStatus::Enabled);
});

test('plugin realm policy throws on core realm overwrite', function (): void {
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('core realm 15');
    (new PluginRealmPolicy())->assertRealmRegistrable(15, PluginStatus::Enabled);
});

test('plugin realm policy throws on disabled plugin', function (): void {
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('Inactive plugin');
    (new PluginRealmPolicy())->assertRealmRegistrable(150, PluginStatus::Disabled);
});
