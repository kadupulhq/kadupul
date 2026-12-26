<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataSourceProfileSizing;

use Kadupul\Graphing\Domain\DataSourceProfileSizing;
use Kadupul\Graphing\Infrastructure\Symfony\DataSourceProfileText;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

// The retention and RRDfile size text the profile form shows. The expected
// strings were recorded from the legacy get_span() and get_size() before the
// page moved to Symfony (commit "test(profiles): record the profile size and
// retention text").

dataset('spans', function (): array {
    return [
        'under an hour' => [3599, ''],
        'one hour' => [3600, '1 Hour'],
        'a day is still hours' => [86400, '24 Hours'],
        'just over a day' => [86401, '1 Day'],
        'day and hour' => [90000, '1 Day, 1 Hour'],
        'a week is still days' => [604800, '7 Days'],
        'thirty days' => [2592000, '4 Weeks, 2 Days'],
        'a year is still months' => [31536000, '12 Months, 5 Days'],
        'just over a year' => [31536001, '1 Year'],
        'default daily rra' => [86400 * 797, '2 Years, 2 Months, 7 Days'],
        'default hourly rra' => [7200 * 775, '2 Months, 4 Days, 14 Hours'],
        'largest row count' => [4294967295 * 604800, '82369235 Years, 9 Months, 2 Weeks, 6 Days'],
    ];
});

test('span text', function (int $seconds, string $expected): void {
    expect(text('en')->span($seconds))->toBe($expected);
})->with('spans');

dataset('sizes', function (): array {
    return [
        'profile with stored functions' => ['profile', 3000, 4, '96 KBytes per Data Source and 284 Bytes for the Header'],
        'profile with checked functions' => ['profile', 3000, 2, '48 KBytes per Data Source and 284 Bytes for the Header'],
        'profile without archives' => ['profile', 0, 4, '0 KBytes per Data Source and 284 Bytes for the Header'],
        'large profile groups digits' => ['profile', 600000, 4, '19,200 KBytes per Data Source and 284 Bytes for the Header'],
        'archive rows' => ['rra', 600, 4, '19 KBytes per Data Source'],
        'half a kilobyte rounds to even' => ['profile', 25, 1, '0 KBytes per Data Source and 284 Bytes for the Header'],
        'one and a half kilobytes rounds to even' => ['profile', 150, 1, '2 KBytes per Data Source and 284 Bytes for the Header'],
        'archive without rows' => ['rra', 0, 4, 'Enter a valid number of Rows to obtain the RRA size.'],
        'archive with negative rows' => ['rra', -5, 4, 'Enter a valid number of Rows to obtain the RRA size.'],
    ];
});

test('size text', function (string $type, int $rows, int $functions, string $expected): void {
    $text = text('en');
    expect($type === 'profile' ? $text->profileSize($rows, $functions) : $text->archiveSize($rows, $functions))->toBe($expected);
})->with('sizes');

test('french uses the request locale for words and digits', function (): void {
    $text = text('fr');
    expect($text->span(86400 * 797))->toBe('2 ans, 2 mois, 7 jours')
        ->and($text->profileSize(600000, 4))->toBe("19\u{202F}200 Ko par source de données et 284 octets pour l'en-tête");
});

test('a translator can add plural categories the shipped messages do not', function (): void {
    $translator = new Translator('ru');
    $translator->addLoader('array', new ArrayLoader());
    $translator->addResource('array', [
        '{count, plural, one {{number} Day} other {{number} Days}}' => '{count, plural, one {{number} день} few {{number} дня} many {{number} дней} other {{number} дня}}',
    ], 'ru', 'data_source_profile+intl-icu');
    $text = new DataSourceProfileText($translator, new RequestStack());

    expect(array_map($text->heartbeat(...), [86400, 172800, 432000, 1814400, 1900800, 2160000, 8640000]))->toBe(['1 день', '2 дня', '5 дней', '21 день', '22 дня', '25 дней', '100 дней']);
});

dataset('labels', function (): array {
    return [
        'interval seconds' => ['interval', 30, 'Every 30 Seconds'],
        'interval minute' => ['interval', 60, 'Every Minute'],
        'interval minutes' => ['interval', 300, 'Every 5 Minutes'],
        'interval hour' => ['interval', 3600, 'Every Hour'],
        'interval hours' => ['interval', 43200, 'Every 12 Hours'],
        'interval day' => ['interval', 86400, 'Every 1 Day'],
        'heartbeat seconds' => ['heartbeat', 90, '90 Seconds'],
        'heartbeat half minutes' => ['heartbeat', 330, '5.5 Minutes'],
        'heartbeat hour' => ['heartbeat', 3600, '1 Hour'],
        'heartbeat days' => ['heartbeat', 172800, '2 Days'],
        'level per sample' => ['level', 1, 'Selected Poller Interval'],
        'level minute' => ['level', 60, '1 Minute'],
        'level hours' => ['level', 21600, '6 Hours'],
        'level week' => ['level', 604800, '1 Week'],
        'timespan weeks' => ['timespan', 1814400, '3 Weeks'],
        'timespan month' => ['timespan', 2618784, '1 Month'],
        'timespan months' => ['timespan', 15712704, '6 Months'],
        'timespan years' => ['timespan', 315360000, '10 Years'],
        'timespan off the list' => ['timespan', 90000, '1 Day, 1 Hour'],
    ];
});

test('choice labels match the legacy lists', function (string $kind, int $seconds, string $expected): void {
    expect(text('en')->{$kind}($seconds))->toBe($expected);
})->with('labels');

test('retention overflow is unknown rather than a float', function (): void {
    expect(DataSourceProfileSizing::retention(300, 1, 600))->toBe(300 * 600)
        ->and(DataSourceProfileSizing::retention(4294967295, 4294967295, 4294967295))->toBeNull()
        ->and(text('en')->retention(4294967295, 4294967295, 4294967295))->toBe('N/A');
});

function text(string $locale): DataSourceProfileText
{
    $translator = new Translator($locale);
    $translator->addLoader('yaml', new YamlFileLoader());
    $translator->addResource('yaml', dirname(__DIR__, 2) . '/config/translations/data_source_profile.' . $locale . '.yaml', $locale, 'data_source_profile');
    $translator->addResource('yaml', dirname(__DIR__, 2) . '/config/translations/data_source_profile+intl-icu.' . $locale . '.yaml', $locale, 'data_source_profile+intl-icu');
    $requests = new RequestStack();
    $request = new Request();
    $request->setLocale($locale);
    $requests->push($request);
    return new DataSourceProfileText($translator, $requests);
}

dataset('unrepresentable archives', function (): array {
    return [
        'negative step' => [-300, 1, 600],
        'negative rows' => [300, 1, -600],
        'smallest integer, signs agreeing' => [PHP_INT_MIN, -1, 1],
    ];
});

test('retention of an archive without a non negative product is unknown', function (int $step, int $steps, int $rows): void {
    expect(DataSourceProfileSizing::retention($step, $steps, $rows))->toBeNull();
})->with('unrepresentable archives');
