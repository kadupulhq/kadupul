<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Translation;

use PHPUnit\Framework\TestCase;

/**
 * The corpus is the oracle for moving legacy __() onto Symfony Translation, so
 * these tests pin that it really is the legacy runtime's output and that it
 * cannot silently shrink to nothing.
 */
abstract class RenderedCorpusFixture extends TestCase
{
    public static function tearDownAfterClass(): void
    {
        RenderedCorpus::release();
    }
}

pest()->extend(RenderedCorpusFixture::class);

test('corpus covers every identity and every locale', function (): void {
    $root = RenderedCorpus::root();
    $pot = (string) file_get_contents($root . '/locales/po/cacti.pot');
    $identities = RenderedCorpus::identities($root);
    // Every msgid line of the POT except its header entry.
    expect(count($identities))->toBe(preg_match_all('/^msgid "/m', $pot) - 1);
    $historical = json_decode((string) file_get_contents($root . '/locales/historical-compatibility.json'), true, 64, JSON_THROW_ON_ERROR);
    expect($historical)->toBeArray();
    expect(count($historical['identities']))->toBe(195);
    foreach ($historical['identities'] as $item) {
        expect(in_array($item['identity'], $identities, true))->toBeTrue(implode(' / ', $item['identity']));
    }
    $plurals = count(array_filter($identities, static fn(array $identity): bool => $identity[2] !== ''));
    $contexts = count(array_filter($identities, static fn(array $identity): bool => $identity[0] !== ''));
    expect($plurals)->toBeGreaterThan(0);
    expect($contexts)->toBeGreaterThan(0);

    $corpus = RenderedCorpus::shared();
    // Counts, not arrays: PHPUnit exports every asserted value, even on success.
    expect(count($corpus->calls))->toBe(count($identities) - $plurals + $plurals * count(RenderedCorpus::COUNTS) + count(RenderedCorpus::fixedCalls()));
    expect(array_keys($corpus->renderings))->toBe(RenderedCorpus::locales($root));
    expect(count($corpus->renderings))->toBe(72);
    // CACTI_LANGUAGE_HANDLER_DEFAULT and _PHPGETTEXT in include/global_constants.php.
    [$fallback, $phpGettext] = [0, 1];
    foreach ($corpus->renderings as $locale => $rendering) {
        expect($rendering['locale'])->toBe($locale);
        expect(count($rendering['values']))->toBe(count($corpus->calls), $locale);
        if ($locale === 'en-US') {
            expect($rendering['handler'])->toBe($fallback);
            expect($rendering['domains'])->toBe([]);
            continue;
        }
        expect($rendering['handler'])->toBe($phpGettext, $locale);
        self::assertStringEndsWith('/locales/LC_MESSAGES/' . $locale . '.mo', $rendering['domains']['cacti'], $locale);
        // en-GB shares most strings with en-US and differs only on British spelling/terminology.
        expect($corpus->translatedCount($locale))->toBeGreaterThan($locale === 'en-GB' ? 100 : 1000, $locale);
    }
    expect(array_keys($corpus->renderings['de-DE']['domains']))->toBe(['cacti', 'i18nprobe', 'folder']);
    self::assertStringEndsWith('/plugins/folder/locales/LC_MESSAGES/german_germany.mo', $corpus->renderings['de-DE']['domains']['folder']);
});

test('renderings are the legacy runtime output', function (): void {
    $corpus = RenderedCorpus::shared();
    $value = static fn(string $locale, string $function, int|string ...$arguments): mixed => $corpus->result($locale, $function, ...$arguments)['value'];

    expect($value('de-DE', '__gettext', 'Devices'))->toBe('Zielsysteme');
    expect($value('en-US', '__gettext', 'Devices'))->toBe('Devices');
    expect($value('ru-RU', '__gettext', 'Devices'))->toBe('Устройства');
    // Context and no context are different messages.
    expect([$value('cs-CZ', '__gettext', 'May'), $value('cs-CZ', '__x', 'A short textual representation of a month, three letters', 'May')])->toBe(['Květen', 'Kvě']);
    // gettext's own Plural-Forms choose the form: Russian has three.
    expect(array_map(static fn(int $n): int => (int) $corpus->renderings['ru-RU']['plural_index']['cacti'][$n], [1, 2, 5]))->toBe([0, 1, 2]);
    expect(array_map(static fn(int $n): mixed => $value('ru-RU', '__n', 'Delete Data Input Method', 'Delete Data Input Methods', $n), [1, 2, 5]))->toBe(['Удалить метод ввода данных', 'Удалить методы ввода данных', 'Удалить методы ввода данных']);
    // An empty compiled plural form renders as an empty string.
    expect($value('de-DE', '__n', '%d slot', '%d slots', 2, 'i18nprobe'))->toBe('');
    expect($value('de-DE', '__n', '%d slot', '%d slots', 1, 'i18nprobe'))->toBe('%d Platz');
    // A literal | is ordinary text.
    expect($value('de-DE', '__', 'Left|Right', 'i18nprobe'))->toBe('Links|Rechts');
    expect($value('de-DE', '__n', 'One|item', 'Many|items', 3, 'i18nprobe'))->toBe('Viele|Elemente');
    expect($value('fr-FR', '__', 'Version %s | %s', '1.2', 'Kadupul'))->toBe('Version 1.2 | Kadupul');
    // %% is unescaped by __gettext, before __() decides whether to sprintf.
    expect($value('de-DE', '__', 'Plain value', 'i18nprobe'))->toBe('Wert 0');
    expect($corpus->result('de-DE', '__', 'Usage %d%%', 50, 'i18nprobe')['error'])->toBe('ValueError');
    // php-gettext refuses a non-int count once a catalog is loaded.
    expect($corpus->result('de-DE', '__n', 'Delete Data Input Method', 'Delete Data Input Methods', '2')['error'])->toBe('InvalidArgumentException');
    expect($value('en-US', '__n', 'Delete Data Input Method', 'Delete Data Input Methods', '2'))->toBe('Delete Data Input Methods');
    // __xn prefixes the plural with the context too, so php-gettext never
    // finds a contextual plural entry.
    expect($value('de-DE', '__xn', 'probe', 'Item', 'Items', 2, 'i18nprobe'))->toBe('Items');
    expect($value('de-DE', '__x', 'probe', 'Delete', 'i18nprobe'))->toBe('Sonde entfernen');
    expect($value('de-DE', '__date', 'l, j F Y H:i', 1700000000))->toBe('Dienstag, 14 November 2023 22:13');
    expect($value('en-US', '__date', 'l, j F Y H:i', 1700000000))->toBe('Tuesday, 14 November 2023 22:13');
});

test('last argument is a domain only when that domain is loaded', function (): void {
    $corpus = RenderedCorpus::shared();
    $value = static fn(string $locale, int|string ...$arguments): mixed => $corpus->result($locale, '__', ...$arguments)['value'];
    $rrd = ['Website does not have write access to %s, may be unable to create/update RRDs', 'folder'];

    // German has a "folder" plugin catalog, so lib/rrd.php's argument names a
    // domain that lacks the message and the text stays English.
    expect($value('de-DE', ...$rrd))->toBe('Website does not have write access to folder, may be unable to create/update RRDs');
    expect($value('de-DE', 'Folder', 'folder'))->toBe('Ordner');
    // Elsewhere it is a sprintf argument to the core translation.
    expect((string) $value('fr-FR', ...$rrd))->toContain(' folder');
    self::assertStringStartsNotWith('Website', (string) $value('fr-FR', ...$rrd));
    expect($value('fr-FR', 'Folder', 'folder'))->toBe('Folder');
    // A plugin domain shadows the core catalog only for its own messages.
    expect($value('de-DE', 'Devices', 'i18nprobe'))->toBe('Sondengeräte');
    expect($value('fr-FR', 'Devices', 'i18nprobe'))->toBe('Équipements');
    expect($value('de-DE', '%d Minutes', 5, 'i18nprobe'))->toBe('5 Sondenminuten');
    // 'cacti' and names no plugin uses select the core catalog.
    expect($value('de-DE', 'Devices', 'cacti'))->toBe('Zielsysteme');
    expect($value('de-DE', 'Graph Template Height', 'pagkage'))->toBe($corpus->result('de-DE', '__gettext', 'Graph Template Height')['value']);
});

test('plural index is recorded for every loaded domain', function (): void {
    foreach (RenderedCorpus::shared()->renderings as $locale => $rendering) {
        expect(array_keys($rendering['plural_index']))->toBe(array_keys($rendering['domains']), $locale);
        foreach ($rendering['plural_index'] as $domain => $indexes) {
            expect(array_keys($indexes))->toBe(range(0, 1000), $locale . ' ' . $domain);
        }
    }
    $indexes = RenderedCorpus::shared()->renderings;
    // hi-IN's header puts n = 0 and 1 in form 1.
    expect(array_map(static fn(int $n): int => (int) $indexes['hi-IN']['plural_index']['cacti'][$n], [0, 1, 2]))->toBe([1, 1, 0]);
    expect(array_map(static fn(int $n): int => (int) $indexes['he-IL']['plural_index']['cacti'][$n], [0, 1, 2, 20, 21]))->toBe([3, 0, 1, 2, 3]);
    expect(array_map(static fn(int $n): int => (int) $indexes['ar-SA']['plural_index']['cacti'][$n], [0, 1, 2, 3, 11, 100]))->toBe([0, 1, 2, 3, 4, 5]);
});

test('empty corpus is refused', function (): void {
    $root = RenderedCorpus::root();
    foreach ([[[], RenderedCorpus::fixedCalls()], [RenderedCorpus::locales($root), []]] as [$locales, $calls]) {
        try {
            RenderedCorpus::render($root, $locales, $calls);
            self::fail('An empty corpus was accepted.');
        } catch (\RuntimeException $exception) {
            expect($exception->getMessage())->toBe('An empty corpus proves nothing.');
        }
    }
});

test('locale with no translated entry is refused', function (): void {
    $this->expectExceptionMessage('de-DE has no translated entries.');
    RenderedCorpus::render(RenderedCorpus::root(), ['en-US', 'de-DE'], [['__gettext', ['No catalog has this message']]]);
});

test('missing gettext reader fails instead of rendering english', function (): void {
    $root = RenderedCorpus::root();
    // The runtime's own files and catalogs, without include/vendor/phpgettext.
    $copy = sys_get_temp_dir() . '/kadupul-corpus-root-' . bin2hex(random_bytes(8));
    mkdir($copy . '/include', 0700, true);
    $links = [$copy . '/locales' => $root . '/locales'];
    foreach (['global_constants.php', 'global_languages.php'] as $file) {
        $links[$copy . '/include/' . $file] = $root . '/include/' . $file;
    }
    try {
        foreach ($links as $link => $target) {
            expect(symlink($target, $link))->toBeTrue();
        }
        RenderedCorpus::render($copy, ['en-US', 'de-DE'], [['__gettext', ['Devices']]]);
        self::fail('The corpus rendered without php-gettext.');
    } catch (\RuntimeException $exception) {
        expect($exception->getMessage())->toContain('Legacy oracle for de-DE exited 3: legacy runtime selected locale de-DE with handler 0');
    } finally {
        array_map('unlink', array_keys($links));
        rmdir($copy . '/include');
        rmdir($copy);
    }
});
