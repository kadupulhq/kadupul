<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DevicePageCsv;

use Kadupul\Inventory\Application\ReadModel\DevicePage;
use Kadupul\Inventory\Application\ReadModel\DeviceSummary;
use Kadupul\Inventory\Infrastructure\Symfony\Export\DevicePageCsv;

test('text round trips as literal cells', function (string $text): void {
    $csv = (new DevicePageCsv())->encode(new DevicePage([
        new DeviceSummary(42, $text, $text, false, 'Up', $text, $text),
        new DeviceSummary(43, 'disabled', 'router.invalid', true, 'Up', '', ''),
    ], true));
    expect($csv)->toStartWith("\xEF\xBB\xBFID,Name,Hostname,Status,Location,\"External ID\"\r\n");
    $stream = new \SplTempFileObject();
    $stream->fwrite(substr($csv, 3));
    $stream->rewind();
    expect($stream->fgetcsv(',', '"', ''))->toBe(['ID', 'Name', 'Hostname', 'Status', 'Location', 'External ID'])
        ->and($stream->fgetcsv(',', '"', ''))->toBe(['42', "'" . $text, "'" . $text, 'Up', "'" . $text, "'" . $text])
        ->and($stream->fgetcsv(',', '"', ''))->toBe(['43', "'disabled", "'router.invalid", 'Disabled', "'", "'"])
        ->and($stream->fgetcsv(',', '"', ''))->toBeFalse();
})->with('spreadsheet text');

dataset('spreadsheet text', function (): iterable {
    foreach (['', '東京 router', 'comma,quote"backslash\\', "multi\r\nline", '=1+1', '+1+1', '-1+1', '@SUM(1,2)', " \t=1+1", "\r=1+1", "\n=1+1", "'literal"] as $text) {
        yield [$text];
    }
});

test('empty page still has column headers', function (): void {
    expect((new DevicePageCsv())->encode(new DevicePage([], false)))->toBe("\xEF\xBB\xBFID,Name,Hostname,Status,Location,\"External ID\"\r\n");
});
