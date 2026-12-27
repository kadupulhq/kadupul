<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Translation\LegacyTranslations;

use Kadupul\Platform\Infrastructure\Legacy\LegacyTextDomain;
use Kadupul\Platform\Infrastructure\Legacy\LegacyTranslations;

// The catalogue cache and failure handling of the Symfony language handler.
// LegacySymfonyHandlerTest compares what it renders with php-gettext.

const PROBE = __DIR__ . '/../Fixtures/translation/plugins/i18nprobe/locales/LC_MESSAGES/de-DE.mo';
const FOLDER = __DIR__ . '/../Fixtures/translation/plugins/folder/locales/LC_MESSAGES/german_germany.mo';

beforeEach(function (): void {
    $this->work = '';
    $this->work = sys_get_temp_dir() . '/kadupul-legacy-translations-' . bin2hex(random_bytes(8));
    mkdir($this->work . '/cache', 0700, true);
});

afterEach(function (): void {
    remove($this->work);
});

test('answers the lookups of the legacy helpers', function (): void {
    $translations = new LegacyTranslations('de-DE', ['i18nprobe' => PROBE], $this->work . '/cache');
    expect($translations->cached())->toBeTrue()
        ->and($translations->failures())->toBe([])
        ->and(array_keys($translations->domains()))->toBe(['i18nprobe']);
    $probe = $translations->domains()['i18nprobe'];

    expect($probe->translate('Devices'))->toBe('Sondengeräte')
        ->and($probe->translate("probe\x04Delete"))->toBe('Sonde entfernen')
        ->and($probe->translate("other\x04Delete"))->toBe("other\x04Delete")
        ->and($probe->translate('Untranslated probe'))->toBe('Untranslated probe');
    // %% is left for __uf().
    expect($probe->translate('Usage %d%%'))->toBe('Auslastung %d%%')
        ->and((string) $probe->translate(''))->toContain("Plural-Forms: nplurals=2; plural=n != 1;\n");
    // php-gettext looks null up as the empty msgid and returns other values untouched.
    expect($probe->translate(null))->toBe($probe->translate(''))
        ->and($probe->translate(404))->toBe(404)
        ->and($probe->translate(1.5))->toBe(1.5);

    expect(array_map(static fn(int $n): ?string => $probe->ngettext('%d probe', '%d probes', $n), [0, 1, 2]))->toBe(['%d Sonden', '%d Sonde', '%d Sonden']);
    // An empty compiled form stays empty.
    expect([$probe->ngettext('%d slot', '%d slots', 1), $probe->ngettext('%d slot', '%d slots', 2)])->toBe(['%d Platz', ''])
        ->and(array_map(static fn(int $n): ?string => $probe->ngettext('One', 'Many', $n), [1, 0, 2]))->toBe(['One', 'Many', 'Many']);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Select_string only accepts integers: 2');
    $probe->ngettext('%d probe', '%d probes', '2');
});

test('selects forms with the catalogs own rule', function (): void {
    // Symfony's own rule for a locale named "de" has two forms; this catalog declares three.
    $catalog = catalog('rule.mo', ['' => "Plural-Forms: nplurals=3; plural=n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2;\n", "file\0files" => "one\0few\0many", "short\0shorts" => 'only']);
    $domain = (new LegacyTranslations('de-DE', ['rule' => $catalog], null))->domains()['rule'];
    expect(array_map(static fn(int $n): ?string => $domain->ngettext('file', 'files', $n), [0, 1, 2, 5, 11, 21, 101]))->toBe(['many', 'one', 'few', 'many', 'many', 'one', 'one']);
    // Fewer forms than the rule selects: php-gettext yields null there.
    expect([$domain->ngettext('short', 'shorts', 1), $domain->ngettext('short', 'shorts', 2)])->toBe(['only', null]);
});

test('compiled catalogues are kept per locale and per set of catalogs', function (): void {
    $cache = $this->work . '/cache';
    $german = new LegacyTranslations('de-DE', ['i18nprobe' => PROBE], $cache);
    expect(compiled())->toHaveCount(1);
    // The same catalogs again reuse the file; another domain set or locale does not.
    new LegacyTranslations('de-DE', ['i18nprobe' => PROBE], $cache);
    expect(compiled())->toHaveCount(1);
    $both = new LegacyTranslations('de-DE', ['i18nprobe' => PROBE, 'folder' => FOLDER], $cache);
    expect(compiled())->toHaveCount(2);
    // The same file under another domain name or locale is a different catalogue.
    $renamed = new LegacyTranslations('de-DE', ['folder' => PROBE], $cache);
    $austrian = new LegacyTranslations('de-AT', ['i18nprobe' => FOLDER], $cache);
    expect(compiled())->toHaveCount(4)
        ->and(array_map(static fn(string $file): string => substr(basename($file), 0, 16), compiled()))->toBe(['catalogue.de_AT.', 'catalogue.de_DE.', 'catalogue.de_DE.', 'catalogue.de_DE.']);

    foreach ([$german, $both, new LegacyTranslations('de-DE', ['i18nprobe' => PROBE, 'folder' => FOLDER], $cache)] as $translations) {
        expect($translations->cached())->toBeTrue()
            ->and($translations->domains()['i18nprobe']->translate('Devices'))->toBe('Sondengeräte');
    }
    expect([$both->domains()['folder']->translate('Folder'), $both->domains()['folder']->translate('Devices')])->toBe(['Ordner', 'Devices'])
        ->and([$renamed->domains()['folder']->translate('Folder'), $renamed->domains()['folder']->translate('Devices')])->toBe(['Folder', 'Sondengeräte'])
        ->and([$austrian->domains()['i18nprobe']->translate('Folder'), $austrian->domains()['i18nprobe']->translate('Devices')])->toBe(['Ordner', 'Devices']);
});

test('a replaced catalog is recompiled', function (): void {
    $cache = $this->work . '/cache';
    $catalog = catalog('probe.mo', ['' => "Plural-Forms: nplurals=2; plural=n != 1;\n", 'Devices' => 'Geräte']);
    expect((new LegacyTranslations('de-DE', ['probe' => $catalog], $cache))->domains()['probe']->translate('Devices'))->toBe('Geräte');
    [$compiled] = compiled();
    $inode = fileinode($compiled);

    // Unchanged: served from the compiled file.
    expect((new LegacyTranslations('de-DE', ['probe' => $catalog], $cache))->domains()['probe']->translate('Devices'))->toBe('Geräte');
    clearstatcache();
    expect(fileinode($compiled))->toBe($inode);

    // Replaced after the catalogue was compiled.
    // Symfony checks the resources against the metadata timestamp.
    touch($compiled . '.meta', time() - 60);
    catalog('probe.mo', ['' => "Plural-Forms: nplurals=2; plural=n != 1;\n", 'Devices' => 'Zielsysteme', 'Folder' => 'Ordner']);
    clearstatcache();
    $replaced = new LegacyTranslations('de-DE', ['probe' => $catalog], $cache);
    expect($replaced->cached())->toBeTrue()
        ->and([$replaced->domains()['probe']->translate('Devices'), $replaced->domains()['probe']->translate('Folder')])->toBe(['Zielsysteme', 'Ordner']);
    clearstatcache();
    expect(compiled())->toBe([$compiled])
        ->and(fileinode($compiled))->not->toBe($inode);
});

test('one unreadable catalog costs only its own domain', function (): void {
    $truncated = $this->work . '/truncated.mo';
    file_put_contents($truncated, substr((string) file_get_contents(PROBE), 0, 90));
    $catalogs = ['i18nprobe' => PROBE, 'truncated' => $truncated, 'missing' => $this->work . '/missing.mo', 'folder' => FOLDER];
    foreach ([$this->work . '/cache', null] as $cache) {
        $translations = new LegacyTranslations('de-DE', $catalogs, $cache);
        expect($translations->cached())->toBeFalse()
            ->and(array_keys($translations->domains()))->toBe(['i18nprobe', 'folder'])
            ->and($translations->failures())->toBe(['truncated' => 'The gettext catalog tables are out of bounds.', 'missing' => 'The gettext catalog does not exist.'])
            ->and($translations->domains()['i18nprobe']->translate('Devices'))->toBe('Sondengeräte')
            ->and($translations->domains()['folder']->translate('Folder'))->toBe('Ordner');
    }
    expect(compiled())->toBe([]);

    // A catalog that vanished after the legacy bootstrap found it, listed first.
    $translations = new LegacyTranslations('de-DE', ['missing' => $this->work . '/missing.mo', 'i18nprobe' => PROBE], $this->work . '/cache');
    expect($translations->failures())->toBe(['missing' => 'The gettext catalog does not exist.'])
        ->and($translations->domains()['i18nprobe']->translate('Devices'))->toBe('Sondengeräte')
        ->and(compiled())->toBe([]);
});

test('an unusable cache is read around', function (): void {
    $cache = $this->work . '/cache';
    $expect = function (LegacyTranslations $translations): void {
        expect($translations->cached())->toBeFalse()
            ->and($translations->failures())->toBe([])
            ->and($translations->domains()['i18nprobe']->translate('Devices'))->toBe('Sondengeräte');
    };

    // No cache directory was given.
    $expect(new LegacyTranslations('de-DE', ['i18nprobe' => PROBE], null));
    expect(compiled())->toBe([]);

    // The cache path is below a regular file.
    file_put_contents($this->work . '/file', '');
    $expect(new LegacyTranslations('de-DE', ['i18nprobe' => PROBE], $this->work . '/file/cache'));

    // A directory that cannot be written and holds nothing for the locale.
    mkdir($this->work . '/readonly/cache', 0700, true);
    expect((new LegacyTranslations('de-DE', ['i18nprobe' => PROBE], $this->work . '/readonly/cache'))->cached())->toBeTrue();
    if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
        chmod($this->work . '/readonly/cache', 0500);
        chmod($this->work . '/readonly', 0500);
        try {
            $expect(new LegacyTranslations('fr-FR', ['i18nprobe' => PROBE], $this->work . '/readonly/cache'));
            $expect(new LegacyTranslations('de-DE', ['i18nprobe' => PROBE], $this->work . '/readonly/absent/cache'));
            // What was compiled while it could be written is still read.
            $compiled = new LegacyTranslations('de-DE', ['i18nprobe' => PROBE], $this->work . '/readonly/cache');
            expect($compiled->cached())->toBeTrue()
                ->and($compiled->domains()['i18nprobe']->translate('Devices'))->toBe('Sondengeräte');
        } finally {
            chmod($this->work . '/readonly', 0700);
            chmod($this->work . '/readonly/cache', 0700);
        }
    }

    // A compiled catalogue that no longer parses, and one that returns something else.
    expect((new LegacyTranslations('de-DE', ['i18nprobe' => PROBE], $cache))->cached())->toBeTrue();
    [$compiled] = compiled();
    foreach (['<?php return [', '<?php return 1;'] as $damaged) {
        file_put_contents($compiled, $damaged);
        $expect(new LegacyTranslations('de-DE', ['i18nprobe' => PROBE], $cache));
    }
});

test('a domain without messages is still loaded', function (): void {
    $empty = catalog('empty.mo', []);
    foreach ([null, $this->work . '/cache', $this->work . '/cache'] as $cache) {
        $translations = new LegacyTranslations('de-DE', ['empty' => $empty], $cache);
        expect($translations->failures())->toBe([])
            ->and($translations->domains()['empty'] ?? null)->toBeInstanceOf(LegacyTextDomain::class)
            ->and($translations->domains()['empty']->translate('Devices'))->toBe('Devices');
        // php-gettext's default rule without a header.
        expect(array_map(static fn(int $n): ?string => $translations->domains()['empty']->ngettext('One', 'Many', $n), [0, 1, 2]))->toBe(['Many', 'One', 'Many']);
    }
});

/** @return list<string> */
function compiled(): array
{
    $files = glob(test()->work . '/cache/catalogue.*.php') ?: [];
    sort($files);

    return $files;
}

/**
 * Writes a little-endian .mo file with the given entries.
 *
 * @param array<string, string> $entries
 */
function catalog(string $name, array $entries): string
{
    ksort($entries, SORT_STRING);
    $count = count($entries);
    $offset = 28 + $count * 16;
    $originals = $translations = $pool = '';
    foreach ([array_map('strval', array_keys($entries)), array_values($entries)] as $index => $strings) {
        foreach ($strings as $string) {
            $entry = pack('VV', strlen($string), $offset + strlen($pool));
            $index === 0 ? $originals .= $entry : $translations .= $entry;
            $pool .= $string . "\0";
        }
    }
    $path = test()->work . '/' . $name;
    file_put_contents($path, pack('V7', 0x950412de, 0, $count, 28, 28 + $count * 8, 0, 0) . $originals . $translations . $pool);

    return $path;
}

function remove(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);

        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            remove($path . '/' . $entry);
        }
    }
    rmdir($path);
}
