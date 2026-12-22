<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Selector;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;

/**
 * Restore the measurements from a --coverage-php report.
 *
 * The library expands files and functions no test reached before it writes the
 * report. Those lines come from static analysis and can differ from the ones a
 * driver reports, so combining them with another producer's measurements would
 * invent uncovered statements. Only driver data is restored; the final report
 * expands the rest once.
 */
final class SerializedCoverage
{
    public static function load(string $path): CodeCoverage
    {
        $report = (new Unserializer())->unserialize($path);
        $files = self::files($report);
        $measured = self::measured($report['codeCoverage']);
        $data = new ProcessedCodeCoverageData($measured->collectsHitCounts());
        $data->setTestIds($measured->testIds());
        $data->setLineCoverage(self::absolute($measured->lineCoverage(), $files));
        $data->setFunctionCoverage(self::absolute($measured->functionCoverage(), $files));

        $filter = new Filter();
        // includeFile() ignores a path that does not exist here. A copied CLI
        // source its test has removed must stay visible to the poller merger.
        (new \ReflectionProperty(Filter::class, 'files'))->setValue($filter, array_fill_keys($files, true));
        $coverage = new CodeCoverage((new Selector())->forLineCoverage($filter), $filter);
        $coverage->setData($data);
        $coverage->setTests($report['testResults']);
        return $coverage;
    }

    /** The library records its own expansion but has no public way to read it. */
    public static function measured(ProcessedCodeCoverageData $data): ProcessedCodeCoverageData
    {
        $expandedFiles = (new \ReflectionProperty($data, 'filesSeededFromStaticAnalysis'))->getValue($data);
        $expandedUnits = (new \ReflectionProperty($data, 'codeUnitsSeededFromStaticAnalysis'))->getValue($data);
        $lines = array_diff_key($data->lineCoverage(), $expandedFiles);
        foreach (array_intersect_key($expandedUnits, $lines) as $file => $units) {
            $lines[$file] = array_diff_key($lines[$file], ...$units);
        }
        $measured = new ProcessedCodeCoverageData($data->collectsHitCounts());
        $measured->setTestIds($data->testIds());
        $measured->setLineCoverage($lines);
        $measured->setFunctionCoverage(array_diff_key($data->functionCoverage(), $expandedFiles));
        return $measured;
    }

    /**
     * @param array{basePath: string, codeCoverage: ProcessedCodeCoverageData} $report
     * @return array<string,string> Path in the report => absolute path.
     */
    public static function files(array $report): array
    {
        $files = [];
        foreach ($report['codeCoverage']->coveredFiles() as $file) {
            $files[$file] = $report['basePath'] === '' ? $file : rtrim($report['basePath'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $file;
        }
        return $files;
    }

    /**
     * @template T
     * @param array<string,T> $data
     * @param array<string,string> $files
     * @return array<string,T>
     */
    private static function absolute(array $data, array $files): array
    {
        $absolute = [];
        foreach ($data as $file => $value) $absolute[$files[$file]] = $value;
        return $absolute;
    }
}
