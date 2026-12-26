<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LocaleResolver;

use Kadupul\Platform\Application\Locale\KnownLocales;
use Kadupul\Platform\Application\Locale\LocaleInput;
use Kadupul\Platform\Application\Locale\LocaleResolver;

const SHIPPED = ['de-DE', 'fil-PH', 'fr-FR', 'pt-BR', 'pt-PT', 'ru-RU', 'zh-CN', 'zh-TW'];

/** @param array<string, mixed> $values */
function input(array $values = [], ?array &$calls = null): LocaleInput
{
    $calls = [];

    return new LocaleInput(
        $values['support'] ?? null,
        $values['detection'] ?? null,
        $values['default'] ?? null,
        static function () use ($values, &$calls): ?string {
            $calls[] = 'settingDefault';

            return $values['settingDefault'] ?? null;
        },
        $values['forced'] ?? null,
        static function () use ($values, &$calls): ?string {
            $calls[] = 'request';

            return $values['request'] ?? null;
        },
        $values['session'] ?? null,
        static function () use ($values, &$calls): string|false|null {
            $calls[] = 'saved';

            return $values['saved'] ?? false;
        },
        $values['accept'] ?? null,
        static function (string $locale) use (&$calls): bool {
            $calls[] = 'catalog:' . $locale;

            return in_array($locale, SHIPPED, true);
        },
    );
}

test('selects the locale', function (array $values, string $locale, bool $english): void {
    $resolution = (new LocaleResolver())->resolve(input($values));

    expect($resolution->locale)->toBe($locale)
        ->and($resolution->showsEnglish())->toBe($english);
})->with('selections');

dataset('selections', function (): iterable {
    yield 'nothing names a language' => [[], 'en-US', true];
    yield 'strict mode is still enabled' => [['support' => '2', 'accept' => 'de'], 'de-DE', false];
    yield 'forced zero is empty' => [['forced' => '0', 'request' => 'ru'], 'ru-RU', false];
    yield 'request zero is empty' => [['request' => '0', 'session' => 'fr-FR'], 'fr-FR', false];
    yield 'session zero is empty' => [['session' => '0', 'saved' => 'ru-RU'], 'ru-RU', false];
    yield 'saved zero is repaired to nothing' => [['saved' => '0', 'accept' => 'de'], 'de-DE', false];
    yield 'saved null is no preference' => [['saved' => null, 'accept' => 'de'], 'de-DE', false];
    yield 'bare zh is the first listed Chinese' => [['saved' => 'zh'], 'zh-CN', false];
    yield 'one character is no locale' => [['saved' => 'd', 'default' => 'ru-RU'], 'ru-RU', false];
    yield 'a known locale without a catalog stops the search' => [['saved' => 'is-IS', 'accept' => 'de'], 'is-IS', true];
    yield 'detection reads numeric one loosely' => [['detection' => ' 1', 'accept' => 'de'], 'de-DE', false];
    yield 'detection reads other values as off' => [['detection' => 'on', 'accept' => 'de', 'default' => 'ru'], 'ru-RU', false];
    yield 'unknown default uses the setting default' => [['default' => 'xx', 'settingDefault' => 'pt_BR'], 'pt-BR', false];
    yield 'unknown default and setting default select nothing' => [['default' => 'xx', 'settingDefault' => 'yy'], 'en-US', true];
    yield 'Accept-Language case does not matter' => [['accept' => 'PT-br'], 'pt-BR', false];
    yield 'Accept-Language underscore spelling' => [['accept' => 'pt_BR'], 'pt-BR', false];
    yield 'Accept-Language three-letter language' => [['accept' => 'FIL-ph,de;q=0.9'], 'fil-PH', false];
    yield 'Accept-Language wildcard names nothing' => [['accept' => '*', 'default' => 'ru'], 'ru-RU', false];
    yield 'Accept-Language skips empty members' => [['accept' => ' , ,de;q=0.4'], 'de-DE', false];
    yield 'Accept-Language skips q=0' => [['accept' => 'fr;q=0,de;q=0.1'], 'de-DE', false];
    yield 'Accept-Language skips an invalid weight' => [['accept' => 'fr;q=2,ru;q=abc,de;q=0.001'], 'de-DE', false];
    yield 'Accept-Language reads the weight parameter by name' => [['accept' => 'fr;level=1;Q=0.2,de;q=0.3'], 'de-DE', false];
    yield 'Accept-Language keeps order between equal weights' => [['accept' => 'ru;q=0.5,de;q=0.5'], 'ru-RU', false];
    yield 'Accept-Language skips a locale without a catalog' => [['accept' => 'zh-HK,zh-TW;q=0.9'], 'zh-TW', false];
    yield 'Accept-Language English needs no catalog' => [['accept' => 'en-AU,de;q=0.9'], 'en-US', true];
});

test('later sources are read only when needed', function (): void {
    $resolver = new LocaleResolver();

    $resolution = $resolver->resolve(input(['forced' => 'de_DE', 'request' => 'fr', 'session' => 'ru-RU'], $calls));
    expect($calls)->toBe(['catalog:de-DE'])
        ->and($resolution->requested)->toBeTrue()
        ->and($resolution->requestLanguage)->toBe('de-DE')
        ->and($resolution->selected)->toBe('de-DE');

    $resolution = $resolver->resolve(input(['request' => 'xx', 'session' => 'ru-RU'], $calls));
    expect($calls)->toBe(['request', 'catalog:ru-RU'])
        ->and($resolution->requested)->toBeFalse()
        ->and($resolution->requestLanguage)->toBe('');

    $resolution = $resolver->resolve(input(['saved' => 'xx', 'accept' => 'xx,yy', 'default' => 'xx', 'settingDefault' => 'yy'], $calls));
    expect($calls)->toBe(['request', 'saved', 'settingDefault', 'catalog:en-US']);

    $resolver->resolve(input(['session' => 'xx', 'saved' => 'xx', 'default' => 'ru'], $calls));
    expect($calls)->toBe(['request', 'saved', 'catalog:ru-RU'])
        ->and($resolution->selected)->toBeFalse()
        ->and($resolution->requestLanguage)->toBeNull()
        ->and($resolution->catalogMissing)->toBeTrue();
});

test('disabled support reads nothing', function (): void {
    $resolution = (new LocaleResolver())->resolve(input(['support' => '0', 'forced' => 'de-DE'], $calls));

    expect($calls)->toBe([])
        ->and($resolution->disabled)->toBeTrue()
        ->and($resolution->showsEnglish())->toBeTrue()
        ->and($resolution->locale)->toBe('en-US')
        ->and($resolution->requestLanguage)->toBeNull();
});

test('apply is the legacy apply locale', function (): void {
    $resolver = new LocaleResolver();

    expect($resolver->apply(input(), 'ru'))->toBe('ru-RU')
        ->and($resolver->apply(input(['accept' => 'de-AT']), 'xx'))->toBe('de-DE')
        ->and($resolver->apply(input(['accept' => 'de-AT']), false))->toBe('de-DE')
        ->and($resolver->apply(input(['accept' => 'de-AT', 'detection' => '0']), null))->toBe('en-US')
        ->and($resolver->apply(input(), ''))->toBe('en-US');
});

dataset('repairs', function (): iterable {
    yield 'null' => [null, 'en-US'];
    yield 'empty' => ['', 'en-US'];
    yield 'exact' => ['pt-BR', 'pt-BR'];
    yield 'underscore' => ['zh_TW', 'zh-TW'];
    yield 'bare Portuguese' => ['pt', 'pt-PT'];
    yield 'other Portuguese region' => ['pt-AO', 'pt-PT'];
    yield 'listed without a catalog' => ['zh-HK', 'zh-HK'];
    yield 'three-letter language' => ['fil', 'fil-PH'];
    yield 'three-letter underscore' => ['fil_PH', 'fil-PH'];
    yield 'two letters never pick a three-letter language' => ['fi', 'fi-FI'];
    yield 'unknown three-letter language uses two letters' => ['deu', 'de-DE'];
    yield 'legacy Czech spelling' => ['cs-GZ', 'cs-CZ'];
    yield 'bare Bosnian' => ['bs', 'bs-BA'];
    yield 'case is significant' => ['DE-de', ''];
    yield 'zero' => ['0', ''];
    yield 'path' => ['../../locales/po/ru-RU', ''];
});

test('repair is the legacy repair locale', function (?string $language, string $expected): void {
    expect((new LocaleResolver())->repair($language))->toBe($expected);
})->with('repairs');

test('strict mode needs every plugin catalog', function (): void {
    $resolver = new LocaleResolver();
    $strict = input(['support' => '2.0']);

    expect($resolver->strictMode($strict))->toBeTrue()
        ->and($resolver->requiresStrictFallback($strict, 2, 1))->toBeTrue()
        ->and($resolver->requiresStrictFallback($strict, 2, 2))->toBeFalse()
        ->and($resolver->requiresStrictFallback($strict, 0, 0))->toBeFalse();
    foreach ([null, '', '1', '2abc', '0'] as $support) {
        expect($resolver->strictMode(input(['support' => $support])))->toBeFalse()
            ->and($resolver->requiresStrictFallback(input(['support' => $support]), 2, 1))->toBeFalse();
    }
});

test('known locales are the legacy table in order', function (): void {
    expect(KnownLocales::ALL)->toHaveCount(82)
        ->and(array_values(array_filter(array_keys(KnownLocales::ALL), static fn(string $locale): bool => str_starts_with($locale, 'pt-'))))->toBe(['pt-PT', 'pt-BR']);
    foreach (KnownLocales::ALL as $locale => $properties) {
        expect($locale)->toMatch('/\A[a-z]{2,3}-[A-Z]{2}\z/')
            ->and(array_keys($properties))->toBe(['language', 'direction', 'country', 'filename']);
    }
});
