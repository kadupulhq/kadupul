<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Translation\TranslationResources;

use Kadupul\Platform\Infrastructure\Symfony\GettextMoLoader;
use Kadupul\Platform\Infrastructure\Symfony\TranslationResources;
use Kadupul\Tests\Translation\RenderedCorpus;
use Symfony\Component\Translation\Translator;

test('registers one cacti catalog per shipped locale', function (): void {
    $root = RenderedCorpus::root();
    $manifest = json_decode((string) file_get_contents($root . '/locales/catalogs.json'), true, 16, JSON_THROW_ON_ERROR);
    expect($manifest)->toBeArray()
        ->and(TranslationResources::shippedLocales($root))->toBe($manifest['translated_locales']);
    $resources = (new TranslationResources($root))->cactiResources();
    expect(count($resources))->toBe(72);
    $locales = [];
    foreach ($resources as $resource) {
        expect($resource['format'])->toBe(GettextMoLoader::FORMAT)
            ->and($resource['domain'])->toBe(TranslationResources::CACTI_DOMAIN)
            ->and($resource['resource'])->toBeFile();
        $locales[$resource['locale']] = basename($resource['resource']);
    }
    expect($locales['fr'])->toBe('fr-FR.mo')
        ->and($locales['fr_FR'])->toBe('fr-FR.mo')
        ->and($locales['pt_BR'])->toBe('pt-BR.mo');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('en', $locales);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('en_US', $locales);

    $translator = new Translator('en');
    (new TranslationResources($root))->registerInto($translator);
    expect($translator->trans('Devices', [], TranslationResources::CACTI_DOMAIN, 'de_DE'))->toBe('Zielsysteme')
        ->and($translator->trans("A short textual representation of a month, three letters\x04May", [], TranslationResources::CACTI_DOMAIN, 'cs_CZ'))->toBe('Kvě');
});

dataset('manifests', function (): iterable {
    yield 'unreadable' => ['', 'unavailable'];
    yield 'not an object' => ['"de-DE"', 'invalid'];
    yield 'no locales' => ['{"translated_locales": []}', 'invalid'];
    yield 'a map' => ['{"translated_locales": {"a": "de-DE"}}', 'invalid'];
    yield 'a path' => ['{"translated_locales": ["../de-DE"]}', 'identity is invalid'];
    yield 'lower-case region' => ['{"translated_locales": ["de-de"]}', 'identity is invalid'];
    yield 'not a string' => ['{"translated_locales": [7]}', 'identity is invalid'];
});

test('refuses an unusable manifest', function (string $manifest, string $message): void {
    $root = sys_get_temp_dir() . '/kadupul-manifest-' . bin2hex(random_bytes(8));
    mkdir($root . '/locales', 0700, true);
    if ($manifest !== '') {
        file_put_contents($root . '/locales/catalogs.json', $manifest);
    }
    try {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            TranslationResources::shippedLocales($root);
        } finally {
            restore_error_handler();
        }
    } finally {
        @unlink($root . '/locales/catalogs.json');
        rmdir($root . '/locales');
        rmdir($root);
    }
})->with('manifests');
