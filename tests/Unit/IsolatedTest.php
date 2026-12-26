<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Unit\Isolated;

use Symfony\Component\Process\Process;

/** Runs one case of the fixture and returns its entry in the JUnit report. */
function result(string $filter, ?string $skipReason = null): \SimpleXMLElement
{
    $report = tempnam(sys_get_temp_dir(), 'kadupul-isolated-test-');
    $events = $report . '.events';
    try {
        $run = new Process(
            [PHP_BINARY, 'vendor/bin/pest', '--test-directory=.', '--bootstrap', 'bootstrap-unit.php', '--colors=never', '--filter', $filter, '--log-junit', $report, '--log-events-text', $events, 'Fixtures/isolated/isolated.php'],
            dirname(__DIR__),
            ['KADUPUL_ISOLATED_TEST' => false, 'PARATEST' => false, 'TEST_TOKEN' => false, 'UNIQUE_TEST_TOKEN' => false],
        );
        $run->run();
        $cases = simplexml_load_string((string) file_get_contents($report))->xpath('//testcase');
        expect($cases)->toHaveCount(1, $run->getOutput() . $run->getErrorOutput());

        if ($skipReason !== null) {
            expect(file_get_contents($events))->toContain(PHP_EOL . $skipReason . PHP_EOL);
        }

        return $cases[0];
    } finally {
        unlink($report);
        if (is_file($events)) {
            unlink($events);
        }
    }
}

it('passes a test whose body passes in the child', function (string $filter): void {
    $case = result($filter);

    expect(isset($case->failure) || isset($case->error))->toBeFalse((string) $case->failure . $case->error)
        ->and((int) $case['assertions'])->toBeGreaterThan(0);
})->with([
    'state stays in the child' => ['leaves nothing behind'],
    'the child gets the same data set' => ['"second"'],
]);

it('fails a test whose body does not pass in the child', function (string $filter, string $reason): void {
    $case = result($filter);

    expect((string) $case->failure . $case->error)
        ->toContain('The isolated test failed')
        ->toContain($reason);
})->with([
    'failed expectation' => ['/fails/', 'Failed asserting that 1 is identical to 2.'],
    'other data set' => ['"first"', "Failed asserting that two strings are identical."],
    'child that ends before it reports' => ['ends early', 'no result'],
]);

it('passes a skip on', function (): void {
    expect(isset(result('/skips/', 'Synthetic missing prerequisite in the isolated child')->skipped))->toBeTrue();
});
