<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Translation;

use Kadupul\Platform\Infrastructure\Legacy\LegacyTextDomain;
use PHPUnit\Framework\TestCase;

/**
 * The Symfony language handler through the legacy runtime: the corpus that
 * RenderedCorpus::shared() renders over php-gettext is rendered again with no
 * handler chosen, so include/global_languages.php selects, loads and calls
 * the Symfony handler itself, and every result must be the same.
 */
abstract class LegacySymfonyHandlerFixture extends TestCase
{
    /** CACTI_LANGUAGE_HANDLER_* in include/global_constants.php. */
    protected const int FALLBACK = 0;

    protected const int PHP_GETTEXT = 1;

    protected const int MOTRANSLATOR = 3;

    protected const int SYMFONY = 4;

    /** @var list<string> */
    protected array $owned = [];

    public static function tearDownAfterClass(): void
    {
        RenderedCorpus::release();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->owned) as $path) {
            self::remove($path);
        }
        $this->owned = [];
    }

    protected static function assertSameRendering(RenderedCorpus $gettext, RenderedCorpus $symfony, string $pass): void
    {
        // Booleans and counts, not arrays: PHPUnit exports every asserted value, even on success.
        self::assertTrue($gettext->calls === $symfony->calls);
        self::assertSame(array_keys($gettext->renderings), array_keys($symfony->renderings));
        self::assertSame(72, count($symfony->renderings));
        foreach ($gettext->renderings as $locale => $expected) {
            $actual = $symfony->renderings[$locale];
            self::assertSame($locale, $actual['locale'], $pass);
            self::assertSame([], $actual['log'], $pass . ' ' . $locale);
            self::assertSame(array_keys($expected['domains']), array_keys($actual['domains']), $pass . ' ' . $locale);
            if ($locale === 'en-US') {
                self::assertSame([self::FALLBACK, []], [$actual['handler'], $actual['readers']], $pass);
            } else {
                // Every domain php-gettext read was answered by the Symfony handler.
                self::assertSame(self::PHP_GETTEXT, $expected['handler'], $pass . ' ' . $locale);
                self::assertSame(self::SYMFONY, $actual['handler'], $pass . ' ' . $locale);
                self::assertArrayHasKey('cacti', $actual['readers'], $pass . ' ' . $locale);
                self::assertSame(array_fill_keys(array_keys($expected['domains']), LegacyTextDomain::class), $actual['readers'], $pass . ' ' . $locale);
            }
            $differing = 0;
            $examples = [];
            foreach ($gettext->calls as $index => $call) {
                $before = [$expected['values'][$index], $expected['errors'][$index] ?? null, $expected['warnings'][$index] ?? []];
                $after = [$actual['values'][$index], $actual['errors'][$index] ?? null, $actual['warnings'][$index] ?? []];
                if ($before !== $after && $differing++ < 5) {
                    $examples[] = json_encode([$call, $before, $after], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                }
            }
            self::assertSame(0, $differing, $pass . ' ' . $locale . ' differs from php-gettext, for example ' . implode("\n", $examples));
        }
    }

    protected function directory(): string
    {
        $directory = sys_get_temp_dir() . '/kadupul-legacy-handler-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $this->owned[] = $directory;

        return $directory;
    }

    protected static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        chmod($path, 0700);
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}

pest()->extend(LegacySymfonyHandlerFixture::class);

test('no chosen handler renders every locale exactly as php gettext', function (): void {
    $root = RenderedCorpus::root();
    $gettext = RenderedCorpus::shared();
    // The counts each plural identity must be compared at.
    expect(array_values(array_diff([0, 1, 2, 5, 11, 21, 101], RenderedCorpus::COUNTS)))->toBe([]);
    $cache = $this->directory();

    $cold = RenderedCorpus::render($root, RenderedCorpus::locales($root), $gettext->calls, null, RenderedCorpus::NO_HANDLER, [], $cache);
    self::assertSameRendering($gettext, $cold, 'cold');
    $compiled = glob($cache . '/legacy-translations/catalogue.*.php') ?: [];
    // One compiled catalogue per shipped locale, holding all of its text domains.
    expect($compiled)->toHaveCount(71);
    // A rebuilt catalogue is a new file renamed into place, so a new inode.
    $written = array_map('fileinode', $compiled);

    $warm = RenderedCorpus::render($root, RenderedCorpus::locales($root), $gettext->calls, null, RenderedCorpus::NO_HANDLER, [], $cache);
    self::assertSameRendering($gettext, $warm, 'warm');
    clearstatcache();
    // The second pass read the compiled catalogues; it did not rebuild them.
    expect(glob($cache . '/legacy-translations/catalogue.*.php') ?: [])->toBe($compiled);
    expect(array_map('fileinode', $compiled))->toBe($written);

    // Spot checks, so an oracle that broke would not make both sides agree on nothing.
    expect($warm->result('de-DE', '__gettext', 'Devices')['value'])->toBe('Zielsysteme');
    expect($warm->result('cs-CZ', '__x', 'A short textual representation of a month, three letters', 'May')['value'])->toBe('Kvě');
    expect(array_map(static fn(int $n): mixed => $warm->result('ru-RU', '__n', 'Delete Data Input Method', 'Delete Data Input Methods', $n)['value'], [1, 2, 5]))->toBe(['Удалить метод ввода данных', 'Удалить методы ввода данных', 'Удалить методы ввода данных']);
    expect($warm->result('de-DE', '__', 'Devices', 'i18nprobe')['value'])->toBe('Sondengeräte');
    expect($warm->result('de-DE', '__x', 'probe', 'Delete', 'i18nprobe')['value'])->toBe('Sonde entfernen');
    expect($warm->result('de-DE', '__gettext', 'Devices', 'absent')['value'])->toBe('Devices');
    expect($warm->result('de-DE', '__', 'Plain value', 'i18nprobe')['value'])->toBe('Wert 0');
    expect($warm->result('de-DE', '__n', 'Delete Data Input Method', 'Delete Data Input Methods', '2')['error'])->toBe('InvalidArgumentException');
    self::assertStringStartsWith('Project-Id-Version: ', (string) $warm->result('de-DE', '__', '')['value']);
});

test('a saved handler is still selected', function (): void {
    $root = RenderedCorpus::root();
    $calls = [['__gettext', ['Devices']], ['__n', ['Delete Data Input Method', 'Delete Data Input Methods', 2]]];
    $locales = ['en-US', 'de-DE'];

    // php-gettext, as the settings page stores it. The shared corpus is rendered this way.
    $gettext = RenderedCorpus::render($root, $locales, $calls, null, RenderedCorpus::PHP_GETTEXT);
    expect($gettext->renderings['de-DE']['handler'])->toBe(self::PHP_GETTEXT);
    expect($gettext->renderings['de-DE']['readers'])->toBe(['cacti' => 'gettext_reader', 'i18nprobe' => 'gettext_reader', 'folder' => 'gettext_reader']);
    expect(RenderedCorpus::shared()->renderings['ja-JP']['handler'])->toBe(self::PHP_GETTEXT);

    // "Use the First Handler Found" and the Symfony handler by its own value.
    foreach (['0', '4'] as $setting) {
        $symfony = RenderedCorpus::render($root, $locales, $calls, null, $setting);
        expect($symfony->renderings['de-DE']['handler'])->toBe(self::SYMFONY, $setting);
        expect($symfony->renderings['de-DE']['readers'])->toBe(array_fill_keys(['cacti', 'i18nprobe', 'folder'], LegacyTextDomain::class), $setting);
        expect($symfony->renderings['de-DE']['values'])->toBe($gettext->renderings['de-DE']['values'], $setting);
        expect($symfony->renderings['en-US']['handler'])->toBe(self::FALLBACK, $setting);
    }

    // Oscarotero needs PHP 8.0 or older and MoTranslator is not shipped, so
    // without their libraries both settings get the first handler found.
    foreach (['2', '3'] as $setting) {
        $first = RenderedCorpus::render($root, $locales, $calls, null, $setting, ['de-DE' => ['de-DE', self::SYMFONY]]);
        expect($first->renderings['de-DE']['handler'])->toBe(self::SYMFONY, $setting);
    }
});

test('mo translator is selected where its library is installed', function (): void {
    $root = RenderedCorpus::root();
    // The runtime's own files, plus an installed MoTranslator.
    $copy = $this->directory();
    mkdir($copy . '/include/vendor/motranslator', 0700, true);
    $links = [
        $copy . '/locales' => $root . '/locales',
        $copy . '/include/global_constants.php' => $root . '/include/global_constants.php',
        $copy . '/include/global_languages.php' => $root . '/include/global_languages.php',
        $copy . '/include/vendor/autoload.php' => $root . '/include/vendor/autoload.php',
        $copy . '/include/vendor/phpgettext' => $root . '/include/vendor/phpgettext',
        $copy . '/include/vendor/motranslator/autoload.php' => $root . '/tests/Symfony/Fixtures/translation/motranslator-autoload.php',
    ];
    foreach ($links as $link => $target) {
        expect(symlink($target, $link))->toBeTrue();
    }
    $calls = [['__gettext', ['Devices']]];

    $selected = RenderedCorpus::render($copy, ['en-US', 'de-DE'], $calls, null, '3', ['de-DE' => ['de-DE', self::MOTRANSLATOR]]);
    expect($selected->renderings['de-DE']['handler'])->toBe(self::MOTRANSLATOR);
    expect($selected->renderings['de-DE']['readers'])->toBe(array_fill_keys(['cacti', 'i18nprobe', 'folder'], 'PhpMyAdmin\MoTranslator\Translator'));

    // Installing it does not change the handler nobody chose.
    $default = RenderedCorpus::render($copy, ['en-US', 'de-DE'], $calls, null, RenderedCorpus::NO_HANDLER);
    expect($default->renderings['de-DE']['handler'])->toBe(self::SYMFONY);
    expect($default->result('de-DE', '__gettext', 'Devices')['value'])->toBe('Zielsysteme');
});

test('a locale without a catalog renders english', function (): void {
    $root = RenderedCorpus::root();
    $gettext = RenderedCorpus::shared();
    // zh-HK is a known locale that ships no catalog; xx-XX is not a locale.
    $expect = ['zh-HK' => ['en-US', self::FALLBACK], 'xx-XX' => ['en-US', self::FALLBACK]];
    $rendered = RenderedCorpus::render($root, ['en-US', 'zh-HK', 'xx-XX'], $gettext->calls, null, RenderedCorpus::NO_HANDLER, $expect);
    foreach (['en-US', 'zh-HK', 'xx-XX'] as $locale) {
        $rendering = $rendered->renderings[$locale];
        expect([$rendering['locale'], $rendering['handler'], $rendering['readers'], $rendering['log']])->toBe(['en-US', self::FALLBACK, [], []], $locale);
        expect($gettext->renderings['en-US']['values'] === $rendering['values'])->toBeTrue($locale);
        expect($rendering['errors'])->toBe($gettext->renderings['en-US']['errors'], $locale);
    }
});

test('an unreadable core catalog renders english and keeps the plugin domains', function (): void {
    $root = RenderedCorpus::root();
    $gettext = RenderedCorpus::shared();
    $work = $this->directory();
    $german = (string) file_get_contents($root . '/locales/LC_MESSAGES/de-DE.mo');
    // Truncated inside the string tables, and a file that is not a catalog at all.
    file_put_contents($work . '/truncated.mo', substr($german, 0, intdiv(strlen($german), 3)));
    file_put_contents($work . '/garbage.mo', str_repeat("not a catalog\n", 64));
    mkdir($work . '/cache', 0700);

    $rendered = RenderedCorpus::render($root, ['en-US', 'de-DE', 'fr-FR'], $gettext->calls, null, RenderedCorpus::NO_HANDLER, [], $work . '/cache', ['de-DE.mo' => $work . '/truncated.mo', 'fr-FR.mo' => $work . '/garbage.mo']);

    $english = $rendered->renderings['en-US'];
    $french = $rendered->renderings['fr-FR'];
    expect([$french['locale'], $french['handler'], $french['readers']])->toBe(['fr-FR', self::SYMFONY, []]);
    expect($english['values'] === $french['values'])->toBeTrue();
    expect($french['errors'])->toBe($english['errors']);
    expect($french['log'])->toHaveCount(1);
    expect($french['log'][0])->toContain("text domain 'cacti' is shown in English: The file is not a gettext catalog.");

    $german = $rendered->renderings['de-DE'];
    expect([$german['locale'], $german['handler']])->toBe(['de-DE', self::SYMFONY]);
    expect($german['readers'])->toBe(array_fill_keys(['i18nprobe', 'folder'], LegacyTextDomain::class));
    expect($german['log'])->toHaveCount(1);
    self::assertStringStartsWith("i18n: WARNING: Language file '", $german['log'][0]);
    expect($german['log'][0])->toContain("text domain 'cacti' is shown in English: ");
    $differing = 0;
    foreach ($rendered->calls as $index => [, $arguments]) {
        $plugin = in_array(end($arguments), RenderedCorpus::PLUGINS, true);
        // Core text is English; a call that names a plugin domain is what php-gettext renders.
        $expected = $plugin ? $gettext->renderings['de-DE'] : $english;
        $differing += (int) ([$expected['values'][$index], $expected['errors'][$index] ?? null] !== [$german['values'][$index], $german['errors'][$index] ?? null]);
    }
    // Only plugin calls that fall through to the core catalog differ from php-gettext.
    expect($rendered->result('de-DE', '__', 'Devices', 'i18nprobe')['value'])->toBe('Sondengeräte');
    expect($rendered->result('de-DE', '__gettext', 'Devices')['value'])->toBe('Devices');
    expect($differing)->toBe(0);
    // Nothing was compiled for a set of catalogs that could not all be read.
    expect(glob($work . '/cache/legacy-translations/catalogue.fr_FR.*') ?: [])->toBe([]);
    expect(glob($work . '/cache/legacy-translations/catalogue.de_DE.*') ?: [])->toBe([]);
});

test('an unwritable cache directory still renders the translations', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        self::markTestSkipped('Directory permissions do not bind the superuser.');
    }
    $root = RenderedCorpus::root();
    $gettext = RenderedCorpus::shared();
    $calls = array_slice($gettext->calls, 0, 400);
    $expected = array_slice($gettext->renderings['de-DE']['values'], 0, 400);
    $work = $this->directory();

    // var/cache exists and cannot be written, and var/cache is not a directory at all.
    mkdir($work . '/readonly', 0500);
    file_put_contents($work . '/file', '');
    foreach ([$work . '/readonly', $work . '/file'] as $cache) {
        $rendered = RenderedCorpus::render($root, ['en-US', 'de-DE'], $calls, null, RenderedCorpus::NO_HANDLER, [], $cache);
        expect($rendered->renderings['de-DE']['handler'])->toBe(self::SYMFONY, $cache);
        expect($expected === $rendered->renderings['de-DE']['values'])->toBeTrue($cache);
        expect($rendered->renderings['de-DE']['log'])->toBe([], $cache);
    }
    expect(scandir($work . '/readonly'))->toBe(['.', '..']);
    expect(file_get_contents($work . '/file'))->toBe('');
});
