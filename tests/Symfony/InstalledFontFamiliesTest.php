<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstalledFontFamilies;

use Kadupul\Graphing\Infrastructure\Fontconfig\InstalledFontFamilies;
use Symfony\Component\Filesystem\Filesystem;

// What fc-list --format '%{family}\n' prints: one line per face, and every
// name of a family with more than one, separated by commas. A comma inside a
// name is escaped with a backslash.
const LISTING = "DejaVu Sans\nDejaVu Sans Mono\nDejaVu Sans\nNoto Sans CJK JP,Noto Sans CJK JP Regular\nCaf\u{e9} Sans\nAcme\\, Inc Sans\n";

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/kadupul-fc-list-' . bin2hex(random_bytes(8));
    mkdir($this->root, 0700);
});

afterEach(function (): void {
    (new Filesystem())->remove($this->root);
});

/** A stand-in fc-list that prints $output, records its arguments and exits with $status. */
function fcList(string $output, int $status = 0): string
{
    $path = test()->root . '/fc-list';
    file_put_contents(test()->root . '/output', $output);
    file_put_contents($path, "#!/bin/sh\nprintf '%s\\n' \"\$@\" >> '" . test()->root . "/calls'\ncat '" . test()->root . "/output'\nexit " . $status . "\n");
    chmod($path, 0700);

    return $path;
}

dataset('descriptions', function (): iterable {
    yield 'a family' => ['DejaVu Sans', true];
    yield 'another case and no blanks' => ['dejavusans', true];
    yield 'styles and a size' => ['DejaVu Sans Mono Bold Italic 9', true];
    yield 'the second name of a family' => ['Noto Sans CJK JP Regular', true];
    yield 'a later family in a list' => ['Ubuntu, DejaVu Sans Bold', true];
    yield 'a generic family' => ['Monospace 8', true];
    yield 'accents' => ["Caf\u{e9} Sans", true];
    yield 'a family that is not installed' => ['Roboto Mono', false];
    yield 'a longer name that starts like one' => ['DejaVuSansCondensed', false];
    yield 'a malformed style suffix' => ['DejaVu Sans B-o-l-d', false];
    yield 'an invalid named style value' => ['DejaVu Sans style=Bold', false];
    yield 'an oversized named weight' => ['DejaVu Sans weight=2147483648', false];
    yield 'a valid named numeric weight' => ['DejaVu Sans weight=900', true];
    yield 'negative zero is a nonnegative Pango size' => ['DejaVu Sans -0', true];
    yield 'negative zero is a nonnegative Pango field value' => ['DejaVu Sans style=-0', true];
    yield 'a negative Pango size remains part of the family' => ['DejaVu Sans -1', false];
    yield 'a negative Pango field remains part of the family' => ['DejaVu Sans style=-1', false];
    yield 'unknown suffix' => ['DejaVu Sans Typo', false];
    yield 'unknown suffix after a style' => ['DejaVu Sans Bold Typo', false];
    yield 'unknown suffix before a style' => ['DejaVu Sans Typo Bold', false];
    yield 'recognized nonhyphenated styles and absolute size' => ['DejaVu Sans SemiBold Condensed 9.5px', true];
    yield 'variation coordinates' => ['DejaVu Sans Bold 10 @wght=600,wdth=80', true];
    yield 'a later known family cannot erase an unknown suffix' => ['Ubuntu, DejaVu Sans Typo', false];
    yield 'an earlier family is not shortened by trailing styles' => ['DejaVu Sans Typo, Ubuntu Bold', false];
    yield 'a trailing comma disambiguates a family name' => ['Noto Sans CJK JP Regular,', true];
    yield 'a style alone' => ['Bold', false];
    yield 'the end of a name that holds a comma' => ['Inc Sans', false];
});

test('a description matches when it names an installed family', function (string $description, bool $installed): void {
    expect((new InstalledFontFamilies(fcList(LISTING)))->contains($description))->toBe($installed);
})->with('descriptions');

test('fontconfig is asked once for the families', function (): void {
    $families = new InstalledFontFamilies(fcList(LISTING));

    $families->contains('DejaVu Sans');
    $families->contains('Roboto');

    expect(file_get_contents($this->root . '/calls'))->toBe("--format\n%{family}\\n\n");
});

dataset('unanswered', function (): iterable {
    yield 'fc-list fails' => [LISTING, 1];
});

test('an unanswered listing is unknown rather than empty', function (string $output, int $status): void {
    expect((new InstalledFontFamilies(fcList($output, $status)))->contains('DejaVu Sans'))->toBeNull();
})->with('unanswered');

test('a successful empty listing rejects families and aliases', function (): void {
    $families = new InstalledFontFamilies(fcList(''));
    expect($families->contains('DejaVu Sans'))->toBeFalse()
        ->and($families->contains('An Arbitrary Font'))->toBeFalse()
        ->and($families->contains('monospace'))->toBeFalse()
        ->and(file_get_contents($this->root . '/calls'))->toBe("--format\n%{family}\\n\n");
});

test('no fc list is unknown', function (): void {
    expect((new InstalledFontFamilies(null))->contains('DejaVu Sans'))->toBeNull()
        ->and((new InstalledFontFamilies($this->root . '/missing'))->contains('DejaVu Sans'))->toBeNull();
});

test('a hung fc list is given up on', function (): void {
    $path = $this->root . '/fc-list';
    file_put_contents($path, "#!/bin/sh\nexec sleep 5\n");
    chmod($path, 0700);
    $started = hrtime(true);

    expect((new InstalledFontFamilies($path, 0.2))->contains('DejaVu Sans'))->toBeNull()
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(3);
});
