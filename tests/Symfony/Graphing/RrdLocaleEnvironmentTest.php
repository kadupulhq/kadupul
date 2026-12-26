<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Graphing\RrdLocaleEnvironment;

use Kadupul\Graphing\Infrastructure\Rrd\RrdLocaleEnvironment;
use Kadupul\Platform\Application\Locale\KnownLocales;

dataset('valid locales', function (): iterable {
    yield 'US English' => ['en-US', 'en_US.UTF-8'];
    yield 'German' => ['de-DE', 'de_DE.UTF-8'];
    yield 'Japanese' => ['ja-JP', 'ja_JP.UTF-8'];
    yield 'Moroccan Arabic' => ['ar-MA', 'ar_MA.UTF-8'];
    yield 'Egyptian Arabic' => ['ar-EG', 'ar_EG.UTF-8'];
    yield 'Canadian French' => ['fr-CA', 'fr_CA.UTF-8'];
    yield 'Moroccan French' => ['fr-MA', 'fr_MA.UTF-8'];
    yield 'Simplified Chinese' => ['zh-CN', 'zh_CN.UTF-8'];
    yield 'Malagasy' => ['mg-MG', 'mg_MG.UTF-8'];
    yield 'Kinyarwanda' => ['rw-RW', 'rw_RW.UTF-8'];
    yield 'Somali' => ['so-SO', 'so_SO.UTF-8'];
    yield 'POSIX underscore form' => ['de_DE', 'de_DE.UTF-8'];
    yield 'POSIX UTF-8 form' => ['ar_MA.UTF-8', 'ar_MA.UTF-8'];
});

test('normalize time locale maps kadupul locales to posix utf8', function (string $input, string $expected): void {
    $known = array_keys(KnownLocales::ALL);

    expect(RrdLocaleEnvironment::normalizeTimeLocale($input, $known))->toBe($expected)
        ->and(RrdLocaleEnvironment::normalizeTimeLocale($input))->toBe($expected);
})->with('valid locales');

dataset('neutral or invalid locales', function (): iterable {
    yield 'null' => [null];
    yield 'empty' => [''];
    yield 'C' => ['C'];
    yield 'POSIX' => ['POSIX'];
    yield 'C.UTF-8' => ['C.UTF-8'];
    yield 'legacy neutral en' => ['en'];
    yield 'bogus legacy en_EN.UTF-8' => ['en_EN.UTF-8'];
    yield 'unlisted locale' => ['xx-ZZ'];
    yield 'wrong case' => ['DE-de'];
    yield 'path traversal' => ['../../etc/passwd'];
    yield 'newline env injection' => ["de-DE\nLC_NUMERIC=de_DE"];
    yield 'trailing newline' => ["de-DE\n"];
    yield 'NUL byte' => ["de-DE\0"];
    yield 'shell metacharacters' => ['de-DE;id'];
    yield 'non-UTF-8 codeset' => ['de_DE.ISO-8859-1'];
});

test('normalize time locale falls back to c for neutral or untrusted input', function (?string $input): void {
    $known = array_keys(KnownLocales::ALL);

    expect(RrdLocaleEnvironment::normalizeTimeLocale($input, $known))->toBe('C');
})->with('neutral or invalid locales');

test('process overrides pins lc numeric to c and unsets lc all', function (): void {
    $known = array_keys(KnownLocales::ALL);

    expect(RrdLocaleEnvironment::processOverrides('de-DE', $known))->toBe([
        'LC_ALL' => false,
        'LC_NUMERIC' => 'C',
        'LC_TIME' => 'de_DE.UTF-8',
        'LANG' => 'de_DE.UTF-8',
    ]);

    expect(RrdLocaleEnvironment::processOverrides('xx-ZZ', $known))->toBe([
        'LC_ALL' => false,
        'LC_NUMERIC' => 'C',
        'LC_TIME' => 'C',
        'LANG' => 'C',
    ]);
});

test('apply and restore manage scoped process environment including unset variables', function (): void {
    $managed = ['LC_ALL', 'LC_NUMERIC', 'LC_TIME', 'LANG'];
    $original = [];
    foreach ($managed as $name) {
        $original[$name] = getenv($name);
    }

    try {
        putenv('LC_ALL=fr_FR.UTF-8');
        putenv('LC_NUMERIC=de_DE.UTF-8');
        putenv('LC_TIME');
        putenv('LANG=en_US.UTF-8');

        $env = new RrdLocaleEnvironment();
        // Empty restore is a safe no-op.
        $env->restore();

        $applied = $env->apply('ar-MA', array_keys(KnownLocales::ALL));
        expect($applied)->toBe('ar_MA.UTF-8')
            ->and(getenv('LC_ALL'))->toBeFalse()
            ->and(getenv('LC_NUMERIC'))->toBe('C')
            ->and(getenv('LC_TIME'))->toBe('ar_MA.UTF-8')
            ->and(getenv('LANG'))->toBe('ar_MA.UTF-8');

        // Nested neutral override (e.g. fetch/info) restores back to outer ar_MA.UTF-8.
        expect($env->apply('en', array_keys(KnownLocales::ALL)))->toBe('C')
            ->and(getenv('LC_ALL'))->toBeFalse()
            ->and(getenv('LC_NUMERIC'))->toBe('C')
            ->and(getenv('LC_TIME'))->toBe('C')
            ->and(getenv('LANG'))->toBe('C');

        $env->restore();
        expect(getenv('LC_ALL'))->toBeFalse()
            ->and(getenv('LC_NUMERIC'))->toBe('C')
            ->and(getenv('LC_TIME'))->toBe('ar_MA.UTF-8')
            ->and(getenv('LANG'))->toBe('ar_MA.UTF-8');

        $env->restore();
        expect(getenv('LC_ALL'))->toBe('fr_FR.UTF-8')
            ->and(getenv('LC_NUMERIC'))->toBe('de_DE.UTF-8')
            ->and(getenv('LC_TIME'))->toBeFalse()
            ->and(getenv('LANG'))->toBe('en_US.UTF-8');
    } finally {
        foreach ($original as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
    }
});
