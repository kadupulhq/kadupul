<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Driver;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Serialization\Serializer;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/SerializedCoverage.php';

final class SerializedCoverageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/serialized-coverage-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        // The second function is the one the driver does not report.
        self::assertNotFalse(file_put_contents($this->directory . '/measured.php', "<?php\nfunction serialized_reached(): int\n{\n    return 1;\n}\nfunction serialized_unreported(): int\n{\n    return 2;\n}\n"));
        self::assertNotFalse(file_put_contents($this->directory . '/unloaded.php', "<?php\nfunction serialized_unloaded(): int\n{\n    return 3;\n}\n"));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) unlink($file);
        rmdir($this->directory);
    }

    public function testTheLibraryExpansionIsSeparatedFromTheMeasurements(): void
    {
        $report = $this->report('first', [4 => 1]);
        $written = (new Unserializer())->unserialize($report)['codeCoverage'];
        self::assertSame([4, 8], array_keys($written->lineCoverage()['measured.php']), 'The report must contain the expanded function.');
        self::assertSame([4 => []], $written->lineCoverage()['unloaded.php'], 'The report must contain the expanded file.');

        $measured = SerializedCoverage::measured($written);
        self::assertSame(['measured.php' => [4 => [0 => 1]]], $measured->lineCoverage());
        self::assertSame([0 => 'first'], $measured->testIds());
        self::assertSame([], $measured->functionCoverage());
    }

    public function testALoadedReportKeepsPathsTestsAndEveryFilteredFile(): void
    {
        if (!extension_loaded('pcov')) $this->markTestSkipped('A loaded report needs the coverage job\'s PCOV extension.');
        $coverage = SerializedCoverage::load($this->report('first', [4 => 1]));
        self::assertSame([$this->directory . '/measured.php' => [4 => [0 => 1]]], $coverage->getData(true)->lineCoverage());
        self::assertSame(['first'], array_keys($coverage->getTests()));
        self::assertSame([$this->directory . '/measured.php', $this->directory . '/unloaded.php'], $coverage->filter()->files());
        self::assertSame([4 => []], $coverage->getData()->lineCoverage()[$this->directory . '/unloaded.php'], 'The final report must still expand the unloaded file.');
    }

    public function testACopyRemovedAfterMeasurementStaysVisible(): void
    {
        if (!extension_loaded('pcov')) $this->markTestSkipped('A loaded report needs the coverage job\'s PCOV extension.');
        $report = $this->report('first', [4 => 1]);
        self::assertTrue(unlink($this->directory . '/measured.php'));
        $coverage = SerializedCoverage::load($report);
        self::assertContains($this->directory . '/measured.php', $coverage->filter()->files());
        self::assertSame([4 => [0 => 1]], $coverage->getData(true)->lineCoverage()[$this->directory . '/measured.php']);
    }

    /** @return iterable<string,array{\Closure(string): string}> */
    public static function foreignReports(): iterable
    {
        yield 'missing format header' => [static fn(string $report): string => substr($report, strpos($report, "\n") + 1)];
        yield 'another format' => [static fn(string $report): string => preg_replace('/format \d+/', 'format 4', $report, 1)];
        yield 'truncated payload' => [static fn(string $report): string => str_replace('s:11:"testResults"', 's:12:"testResults"', $report)];
        yield 'another object' => [static fn(string $report): string => strtok($report, "\n") . "\nreturn new stdClass;"];
        yield 'empty file' => [static fn(string $report): string => ''];
    }

    /** @param \Closure(string): string $change */
    #[DataProvider('foreignReports')]
    public function testForeignOrDamagedReportsAreRefused(\Closure $change): void
    {
        $report = $this->report('first', [4 => 1]);
        $changed = $change((string) file_get_contents($report));
        self::assertNotSame(file_get_contents($report), $changed);
        self::assertSame(strlen($changed), file_put_contents($report, $changed));
        $merged = $this->merge([$this->report('second', [4 => 1]), $report]);
        self::assertNotSame(0, $merged->getExitCode());
        self::assertFileDoesNotExist($this->directory . '/merged.php');
        $this->expectException(\SebastianBergmann\CodeCoverage\Exception::class);
        SerializedCoverage::load($report);
    }

    public function testShardsKeepEveryTestAndDoNotCountTheExpansionAsMeasured(): void
    {
        $merged = $this->merge([$this->report('first', [4 => 1]), $this->report('second', [4 => 1, 8 => 1]), $this->report('third', [4 => -1, 8 => 1])]);
        self::assertSame(0, $merged->getExitCode(), $merged->getErrorOutput() . $merged->getOutput());
        $report = (new Unserializer())->unserialize($this->directory . '/merged.php');
        self::assertSame(['first', 'second', 'third'], array_keys($report['testResults']));
        self::assertSame(['first', 'second', 'third'], $report['codeCoverage']->testIds());
        self::assertSame(['measured.php' => [4 => [0 => 1, 1 => 1], 8 => [1 => 1, 2 => 1]]], SerializedCoverage::measured($report['codeCoverage'])->lineCoverage());
        self::assertSame($this->directory, $report['basePath']);
    }

    public function testAShardWithoutMeasurementsOrFromAnotherCheckoutIsRefused(): void
    {
        $valid = $this->report('first', [4 => 1]);
        $empty = $this->merge([$valid, $this->report('second', [4 => -1])]);
        self::assertNotSame(0, $empty->getExitCode());
        self::assertStringContainsString('recorded nothing', $empty->getErrorOutput() . $empty->getOutput());

        $moved = (new Unserializer())->unserialize($valid);
        $moved['basePath'] = '/another/checkout';
        (new Serializer())->write($this->directory . '/moved.php', $moved);
        $foreign = $this->merge([$valid, $this->directory . '/moved.php']);
        self::assertNotSame(0, $foreign->getExitCode());
        self::assertStringContainsString('outside this checkout: /another/checkout/measured.php', $foreign->getErrorOutput() . $foreign->getOutput());
        self::assertFileDoesNotExist($this->directory . '/merged.php');
    }

    /** @param array<int,int> $lines */
    private function report(string $test, array $lines): string
    {
        $filter = new Filter();
        $filter->includeFiles([$this->directory . '/measured.php', $this->directory . '/unloaded.php']);
        $driver = new class ([$this->directory . '/measured.php' => $lines]) extends Driver {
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
        $report = $this->directory . '/' . $test . '.php';
        (new Serializer())->serialize($report, $coverage);
        return $report;
    }

    /** @param list<string> $shards */
    private function merge(array $shards): Process
    {
        $process = new Process([PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__) . '/Support/Behavior/merge_unit_coverage_shards.php', $this->directory . '/merged.php', ...$shards]);
        $process->run();
        return $process;
    }
}
