<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SerializedCoverage;

use Kadupul\Tests\SerializedCoverage;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Driver;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Serialization\Serializer;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/SerializedCoverage.php';

beforeEach(function (): void {
    $this->directory = (string) realpath(sys_get_temp_dir()) . '/serialized-coverage-' . bin2hex(random_bytes(8));
    expect(mkdir($this->directory, 0700))->toBeTrue();
    // The second function is the one the driver does not report.
    expect(file_put_contents($this->directory . '/measured.php', "<?php\nfunction serialized_reached(): int\n{\n    return 1;\n}\nfunction serialized_unreported(): int\n{\n    return 2;\n}\n"))->not->toBeFalse()
        ->and(file_put_contents($this->directory . '/unloaded.php', "<?php\nfunction serialized_unloaded(): int\n{\n    return 3;\n}\n"))->not->toBeFalse();
});

afterEach(function (): void {
    foreach (glob($this->directory . '/*') ?: [] as $file) unlink($file);
    rmdir($this->directory);
});

test('the library expansion is separated from the measurements', function (): void {
    $report = report('first', [4 => 1]);
    $written = (new Unserializer())->unserialize($report)['codeCoverage'];
    expect(array_keys($written->lineCoverage()['measured.php']))->toBe([4, 8], 'The report must contain the expanded function.')
        ->and($written->lineCoverage()['unloaded.php'])->toBe([4 => []], 'The report must contain the expanded file.');

    $measured = SerializedCoverage::measured($written);
    expect($measured->lineCoverage())->toBe(['measured.php' => [4 => [0 => 1]]])
        ->and($measured->testIds())->toBe([0 => 'first'])
        ->and($measured->functionCoverage())->toBe([]);
});

test('a loaded report keeps paths tests and every filtered file', function (): void {
    if (!extension_loaded('pcov')) $this->markTestSkipped('A loaded report needs the coverage job\'s PCOV extension.');
    $coverage = SerializedCoverage::load(report('first', [4 => 1]));
    expect($coverage->getData(true)->lineCoverage())->toBe([$this->directory . '/measured.php' => [4 => [0 => 1]]])
        ->and(array_keys($coverage->getTests()))->toBe(['first'])
        ->and($coverage->filter()->files())->toBe([$this->directory . '/measured.php', $this->directory . '/unloaded.php'])
        ->and($coverage->getData()->lineCoverage()[$this->directory . '/unloaded.php'])->toBe([4 => []], 'The final report must still expand the unloaded file.');
});

test('a copy removed after measurement stays visible', function (): void {
    if (!extension_loaded('pcov')) $this->markTestSkipped('A loaded report needs the coverage job\'s PCOV extension.');
    $report = report('first', [4 => 1]);
    expect(unlink($this->directory . '/measured.php'))->toBeTrue();
    $coverage = SerializedCoverage::load($report);
    expect($coverage->filter()->files())->toContain($this->directory . '/measured.php')
        ->and($coverage->getData(true)->lineCoverage()[$this->directory . '/measured.php'])->toBe([4 => [0 => 1]]);
});

dataset('foreign reports', function (): iterable {
    yield 'missing format header' => [static fn(string $report): string => substr($report, strpos($report, "\n") + 1)];
    yield 'another format' => [static fn(string $report): string => preg_replace('/format \d+/', 'format 4', $report, 1)];
    yield 'truncated payload' => [static fn(string $report): string => str_replace('s:11:"testResults"', 's:12:"testResults"', $report)];
    yield 'another object' => [static fn(string $report): string => strtok($report, "\n") . "\nreturn new stdClass;"];
    yield 'empty file' => [static fn(string $report): string => ''];
});

test('foreign or damaged reports are refused', function (\Closure $change): void {
    $report = report('first', [4 => 1]);
    $changed = $change((string) file_get_contents($report));
    expect($changed)->not->toBe(file_get_contents($report))
        ->and(file_put_contents($report, $changed))->toBe(strlen($changed));
    $merged = merge([report('second', [4 => 1]), $report]);
    expect($merged->getExitCode())->not->toBe(0)
        ->and($this->directory . '/merged.php')->not->toBeFile();
    $this->expectException(\SebastianBergmann\CodeCoverage\Exception::class);
    SerializedCoverage::load($report);
})->with('foreign reports');

test('shards keep every test and do not count the expansion as measured', function (): void {
    $merged = merge([report('first', [4 => 1]), report('second', [4 => 1, 8 => 1]), report('third', [4 => -1, 8 => 1])]);
    expect($merged->getExitCode())->toBe(0, $merged->getErrorOutput() . $merged->getOutput());
    $report = (new Unserializer())->unserialize($this->directory . '/merged.php');
    expect(array_keys($report['testResults']))->toBe(['first', 'second', 'third'])
        ->and($report['codeCoverage']->testIds())->toBe(['first', 'second', 'third'])
        ->and(SerializedCoverage::measured($report['codeCoverage'])->lineCoverage())->toBe(['measured.php' => [4 => [0 => 1, 1 => 1], 8 => [1 => 1, 2 => 1]]])
        ->and($report['basePath'])->toBe($this->directory);
});

test('a shard without measurements or from another checkout is refused', function (): void {
    $valid = report('first', [4 => 1]);
    $empty = merge([$valid, report('second', [4 => -1])]);
    expect($empty->getExitCode())->not->toBe(0)
        ->and($empty->getErrorOutput() . $empty->getOutput())->toContain('recorded nothing');

    $moved = (new Unserializer())->unserialize($valid);
    $moved['basePath'] = '/another/checkout';
    (new Serializer())->write($this->directory . '/moved.php', $moved);
    $foreign = merge([$valid, $this->directory . '/moved.php']);
    expect($foreign->getExitCode())->not->toBe(0)
        ->and($foreign->getErrorOutput() . $foreign->getOutput())->toContain('outside this checkout: /another/checkout/measured.php')
        ->and($this->directory . '/merged.php')->not->toBeFile();
});

/** @param array<int,int> $lines */
function report(string $test, array $lines): string
{
    $filter = new Filter();
    $filter->includeFiles([test()->directory . '/measured.php', test()->directory . '/unloaded.php']);
    $driver = new class ([test()->directory . '/measured.php' => $lines]) extends Driver {
        /** @param array<string,array<int,int>> $lines */
        public function __construct(private readonly array $lines) {}

        public function name(): string
        {
            return 'Recorded shard data';
        }

        public function version(): string
        {
            return '1';
        }

        public function start(): void {}

        public function stop(): RawCodeCoverageData
        {
            return RawCodeCoverageData::fromLineCoverage($this->lines);
        }
    };
    $coverage = new CodeCoverage($driver, $filter);
    $coverage->start($test);
    $coverage->stop();
    $report = test()->directory . '/' . $test . '.php';
    (new Serializer())->serialize($report, $coverage);
    return $report;
}

/** @param list<string> $shards */
function merge(array $shards): Process
{
    $process = new Process([PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__) . '/Support/Behavior/merge_unit_coverage_shards.php', test()->directory . '/merged.php', ...$shards]);
    $process->run();
    return $process;
}
