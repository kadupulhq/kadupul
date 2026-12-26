<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\Tests\SerializedCoverage;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;

$root = dirname(__DIR__, 3);
require $root . '/tests/vendor/autoload.php';
require $root . '/tests/Symfony/SerializedCoverage.php';

if ($argc !== 2 || !is_file($argv[1]) || in_array(filesize($argv[1]), [0, false], true)) {
    throw new RuntimeException('Expected a nonempty merged unit coverage report');
}
$report = (new Unserializer())->unserialize($argv[1]);
$measured = SerializedCoverage::measured($report['codeCoverage']);
$lines = $measured->lineCoverage();
$ids = $measured->testIds();
$paths = SerializedCoverage::files($report);
foreach ([
    'src/Inventory/Infrastructure/Symfony/Controller/DeviceMaintenanceController.php',
    'src/Platform/Contract/IconRegistry.php',
    'lib/html.php',
] as $source) {
    $key = array_search($root . '/' . $source, $paths, true);
    $hits = [];
    foreach ($key === false ? [] : ($lines[$key] ?? []) as $number => $tests) {
        foreach (array_keys($tests ?? []) as $index) {
            if (preg_match('/^native RRD child [0-9]+-[0-9a-f]{32}$/D', $ids[$index] ?? '') === 1) {
                $hits[] = $number;
                break;
            }
        }
    }
    if ($hits === []) {
        throw new RuntimeException('No measured child coverage for ' . $source);
    }
    echo $source, '  ', count($hits), ' hit lines', PHP_EOL;
}
