<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Tests\SerializedCoverage;
use SebastianBergmann\CodeCoverage\Serialization\Merger;
use SebastianBergmann\CodeCoverage\Serialization\Serializer;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;

$root = dirname(__DIR__, 3);
require $root . '/tests/vendor/autoload.php';
require $root . '/tests/Symfony/SerializedCoverage.php';

if ($argc < 4) {
    throw new RuntimeException('Usage: merge_unit_coverage_shards.php OUTPUT.php SHARD.php SHARD.php [...]');
}

$shards = array_slice($argv, 2);
$temporaryRoot = rtrim(realpath(sys_get_temp_dir()) ?: sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
foreach ($shards as $shard) {
    // Each report was written by PHPUnit in a shard job of this run.
    $report = (new Unserializer())->unserialize($shard);
    $lines = SerializedCoverage::measured($report['codeCoverage'])->lineCoverage();
    if (!array_filter($lines, static fn(array $measured): bool => array_filter($measured) !== [])) {
        throw new RuntimeException('Unit coverage shard recorded nothing: ' . $shard);
    }
    // Shards and this job must share one checkout path, or the merged report
    // would describe files that do not exist here.
    foreach (array_intersect_key(SerializedCoverage::files($report), $lines) as $path) {
        if (!str_starts_with($path, $root . DIRECTORY_SEPARATOR) && !str_starts_with($path, $temporaryRoot)) {
            throw new RuntimeException('Unit coverage shard measured a file outside this checkout: ' . $path);
        }
    }
}

// Without matching base paths the library would keep one shard's base for
// files that are relative to another.
(new Serializer())->write($argv[1], (new Merger())->merge($shards, requireMatchingBasePaths: true));
echo 'Merged ', count($shards), ' unit coverage shards into ', $argv[1], PHP_EOL;
