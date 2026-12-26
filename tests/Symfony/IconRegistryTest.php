<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IconRegistry;

use Kadupul\Platform\Contract\IconRegistry;

test('themes redraw only the names they override', function (): void {
    $icons = new IconRegistry(
        ['add' => 'fa fa-plus', 'export' => 'fa fa-arrow-down'],
        ['paw' => ['export' => 'fa fa-chevron-down']],
    );

    expect($icons->classes('export', 'modern'))->toBe('fa fa-arrow-down')
        ->and($icons->classes('export', 'paw'))->toBe('fa fa-chevron-down')
        ->and($icons->classes('add', 'paw'))->toBe('fa fa-plus')
        ->and($icons->forTheme('paw'))->toBe(['add' => 'fa fa-plus', 'export' => 'fa fa-chevron-down'])
        ->and($icons->forTheme('not-installed'))->toBe(['add' => 'fa fa-plus', 'export' => 'fa fa-arrow-down'])
        ->and($icons->has('add'))->toBeTrue()
        ->and($icons->has('fa fa-plus'))->toBeFalse('a class list is not a name');
});

test('an unknown name is an error', function (): void {
    $this->expectExceptionObject(new \InvalidArgumentException('Unknown icon: ad'));

    (new IconRegistry(['add' => 'fa fa-plus']))->classes('ad', 'modern');
});

test('rejects entries that could not render safely', function (array $icons, array $themes, string $message): void {
    $this->expectExceptionObject(new \InvalidArgumentException($message));

    new IconRegistry($icons, $themes);
})->with('invalid registries');

dataset('invalid registries', function (): iterable {
    yield 'empty' => [[], [], 'The icon registry is empty'];
    yield 'upper-case name' => [['Add' => 'fa fa-plus'], [], 'Invalid icon name in icons: Add'];
    yield 'list instead of map' => [['fa fa-plus'], [], 'Invalid icon name in icons: 0'];
    yield 'quote in classes' => [['add' => "fa fa-plus' onclick='x"], [], 'Icon add in icons needs a space-separated class list'];
    yield 'empty classes' => [['add' => ''], [], 'Icon add in icons needs a space-separated class list'];
    yield 'double space' => [['add' => 'fa  fa-plus'], [], 'Icon add in icons needs a space-separated class list'];
    yield 'non-string classes' => [['add' => ['fa']], [], 'Icon add in icons needs a space-separated class list'];
    yield 'theme path' => [['add' => 'fa fa-plus'], ['../x' => []], 'Invalid theme name in the icon registry: ../x'];
    yield 'theme not a map' => [['add' => 'fa fa-plus'], ['paw' => 'fa fa-paw'], 'Theme paw must map icon names to classes'];
    yield 'theme adds a name' => [['add' => 'fa fa-plus'], ['paw' => ['paw' => 'fa fa-paw']], 'Theme paw overrides unknown icons: paw'];
    yield 'bad theme classes' => [['add' => 'fa fa-plus'], ['paw' => ['add' => '<i>']], 'Icon add in theme paw needs a space-separated class list'];
});

test('reads the json document', function (): void {
    $icons = IconRegistry::fromJson('{"icons": {"add": "fa fa-plus"}, "themes": {"midwinter": {"add": "fas fa-plus"}}}');

    expect($icons->classes('add', 'midwinter'))->toBe('fas fa-plus')
        ->and(IconRegistry::fromJson('{"icons": {"add": "fa fa-plus"}}')->forTheme('midwinter'))->toBe(['add' => 'fa fa-plus']);
});

test('rejects malformed documents', function (string $json, string $exception): void {
    $this->expectException($exception);

    IconRegistry::fromJson($json);
})->with('invalid documents');

dataset('invalid documents', function (): iterable {
    yield 'missing file read as empty' => ['', \JsonException::class];
    yield 'truncated' => ['{"icons": {', \JsonException::class];
    yield 'too deep' => ['{"icons": {"add": {"x": {"y": "z"}}}}', \JsonException::class];
    yield 'no icons' => ['{"themes": {}}', \InvalidArgumentException::class];
    yield 'icons not an object' => ['{"icons": "fa fa-plus"}', \InvalidArgumentException::class];
    yield 'themes not an object' => ['{"icons": {"add": "fa fa-plus"}, "themes": "paw"}', \InvalidArgumentException::class];
    yield 'top level list' => ['["fa fa-plus"]', \InvalidArgumentException::class];
});

test('the shipped registry loads', function (): void {
    $json = file_get_contents(dirname(__DIR__, 2) . '/config/icons.json');
    expect($json)->toBeString();
    $icons = IconRegistry::fromJson($json);

    foreach (['add', 'delete', 'edit', 'filter', 'refresh', 'help', 'collapse-all', 'expand-all'] as $name) {
        expect($icons->has($name))->toBeTrue($name);
    }
    expect($icons->classes('filter', 'midwinter'))->toBe('fas fa-sliders', 'the regular face has no sliders glyph');
});
