<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Tools\PestInventory;

use Kadupul\Tests\Tools\PestInventory;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/tools/verify_pest_inventory.php';

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/pest-inventory-' . bin2hex(random_bytes(8));
    mkdir($this->directory . '/Unit', 0700, true);
    file_put_contents($this->directory . '/Unit/ExampleTest.php', '<?php');
    file_put_contents($this->directory . '/config.xml', '<phpunit><testsuites><testsuite><file>./Unit/ExampleTest.php</file></testsuite></testsuites></phpunit>');
    file_put_contents($this->directory . '/discovery.xml', '<testSuite><tests><testClass name="P\Unit\ExampleTest"><testMethod id="case"/></testClass></tests></testSuite>');
});

afterEach(function (): void {
    foreach (glob($this->directory . '/*') as $path) {
        if (is_dir($path)) {
            foreach (glob($path . '/*') as $file) {
                unlink($file);
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($this->directory);
});

test('an admitted case can be skipped in one mode but must execute in another', function (): void {
    file_put_contents($this->directory . '/ordinary.xml', '<testsuites><testcase file="Unit/ExampleTest.php::case"><skipped/></testcase></testsuites>');
    file_put_contents($this->directory . '/privileged.xml', '<testsuites><testcase file="Unit/ExampleTest.php::case"/></testsuites>');
    $counts = PestInventory::verify(PestInventory::files($this->directory . '/config.xml'), $this->directory . '/discovery.xml', [$this->directory . '/ordinary.xml', $this->directory . '/privileged.xml']);

    expect($counts)->toBe(['Unit/ExampleTest.php' => ['discovered' => 1, 'recorded' => 2, 'skipped' => 1]]);
});

test('missing incomplete failed and unexecuted reports are rejected', function (string $report): void {
    file_put_contents($this->directory . '/report.xml', $report);
    $this->expectException(RuntimeException::class);
    PestInventory::verify(['Unit/ExampleTest.php'], $this->directory . '/discovery.xml', [$this->directory . '/report.xml']);
})->with('invalid reports');

dataset('invalid reports', function (): iterable {
    yield 'empty file' => [''];
    yield 'missing cases despite aggregate count' => ['<testsuites tests="99"/>'];
    yield 'malformed' => ['<testsuites>'];
    yield 'unexpected file' => ['<testsuites><testcase file="Unit/OtherTest.php::case"/></testsuites>'];
    yield 'duplicate case count' => ['<testsuites><testcase file="Unit/ExampleTest.php::case"/><testcase file="Unit/ExampleTest.php::case"/></testsuites>'];
    yield 'failed case' => ['<testsuites><testcase file="Unit/ExampleTest.php::case"><failure/></testcase></testsuites>'];
    yield 'errored case' => ['<testsuites><testcase file="Unit/ExampleTest.php::case"><error/></testcase></testsuites>'];
    yield 'only skipped' => ['<testsuites><testcase file="Unit/ExampleTest.php::case"><skipped/></testcase></testsuites>'];
    yield 'DTD' => ['<!DOCTYPE testsuites [<!ENTITY case "Unit/ExampleTest.php::case">]><testsuites><testcase file="&case;"/></testsuites>'];
});

test('missing reports are rejected', function (): void {
    $this->expectException(RuntimeException::class);
    PestInventory::verify(['Unit/ExampleTest.php'], $this->directory . '/discovery.xml', [$this->directory . '/missing.xml']);
});

test('empty discovery is rejected', function (): void {
    file_put_contents($this->directory . '/discovery.xml', '<testSuite/>');
    $this->expectException(RuntimeException::class);
    PestInventory::verify(['Unit/ExampleTest.php'], $this->directory . '/discovery.xml', []);
});

test('native classes use their physical discovery file and reported class', function (string $name): void {
    $file = $this->directory . '/Unit/ExampleTest.php';
    file_put_contents($this->directory . '/discovery.xml', '<testSuite><testClass name="' . $name . '" file="' . $file . '"><testMethod id="case"/></testClass></testSuite>');
    file_put_contents($this->directory . '/report.xml', '<testsuites><testcase class="' . $name . '" classname="' . $name . '" file="Native display label::case"/></testsuites>');
    $counts = PestInventory::verify(['Unit/ExampleTest.php'], $this->directory . '/discovery.xml', [$this->directory . '/report.xml'], $this->directory);
    expect($counts)->toBe(['Unit/ExampleTest.php' => ['discovered' => 1, 'recorded' => 1, 'skipped' => 0]]);
})->with('native class names');

dataset('native class names', function (): iterable {
    yield 'global class' => ['GraphZoomNativeControllerTest'];
    yield 'namespaced class' => ['Example\\NativeTest'];
});

test('native evidence cannot admit unknown files classes or missing execution', function (string $problem): void {
    $file = $this->directory . '/Unit/ExampleTest.php';
    $class = '<testClass name="NativeTest" file="' . $file . '"><testMethod id="case"/></testClass>';
    $report = '<testsuites><testcase class="NativeTest" classname="NativeTest" file="Native display label::case"/></testsuites>';
    if ($problem === 'outside root') $class = str_replace($file, __FILE__, $class);
    if ($problem === 'symlink outside') {
        unlink($file);
        expect(symlink(__FILE__, $file))->toBeTrue();
    }
    if ($problem === 'empty class name') $class = str_replace('name="NativeTest"', 'name=""', $class);
    if ($problem === 'missing file') $class = str_replace($file, $file . '.missing', $class);
    if ($problem === 'unregistered file') $class = str_replace($file, $this->directory . '/config.xml', $class);
    if ($problem === 'duplicate discovery') $class .= $class;
    if ($problem === 'missing class') $report = '<testsuites><testcase file="Unit/ExampleTest.php::case"/></testsuites>';
    if ($problem === 'unknown class') $report = str_replace('NativeTest', 'OtherTest', $report);
    if ($problem === 'conflicting class') $report = str_replace('classname="NativeTest"', 'classname="OtherTest"', $report);
    if ($problem === 'omitted case') $report = '<testsuites/>';
    if ($problem === 'only skipped') $report = str_replace('/></testsuites>', '><skipped/></testcase></testsuites>', $report);
    file_put_contents($this->directory . '/discovery.xml', '<testSuite>' . $class . '</testSuite>');
    file_put_contents($this->directory . '/report.xml', $report);
    $this->expectException(RuntimeException::class);
    PestInventory::verify(['Unit/ExampleTest.php'], $this->directory . '/discovery.xml', [$this->directory . '/report.xml'], $this->directory);
})->with('invalid native evidence');

dataset('invalid native evidence', function (): iterable {
    foreach (['outside root', 'symlink outside', 'empty class name', 'missing file', 'unregistered file', 'duplicate discovery', 'missing class',
        'unknown class', 'conflicting class', 'omitted case', 'only skipped'] as $problem) {
        yield $problem => [$problem];
    }
});

test('the installed runner verifies mixed native and pest files', function (string $selection): void {
    $root = dirname(__DIR__, 2);
    $name = 'InventoryNative' . bin2hex(random_bytes(8)) . 'Test';
    $native = $root . '/tests/Unit/' . $name . '.php';
    $handle = fopen($native, 'x');
    expect($handle)->not->toBeFalse();
    $configuration = false;
    try {
        $configuration = tempnam($root . '/tests', 'pest-inventory-');
        $source = '<?php declare(strict_types=1); final class ' . $name . ' extends \\PHPUnit\\Framework\\TestCase { public function testNativeExecution(): void { self::assertTrue(true); } }';
        expect(fwrite($handle, $source))->toBe(strlen($source));
        fclose($handle);
        expect($configuration)->not->toBeFalse();
        $pest = 'Unit/Core/PathHelpersTest.php';
        $nativeSelector = 'Unit/' . $name . '.php';
        file_put_contents($configuration, '<phpunit bootstrap="bootstrap-unit.php"><testsuites><testsuite name="mixed"><file>' . $pest . '</file><file>' . $nativeSelector . '</file></testsuite></testsuites></phpunit>');
        $report = $this->directory . '/mixed.xml';
        $command = [PHP_BINARY, 'vendor/bin/pest', '--test-directory=.', '--configuration=' . $configuration, '--fail-on-empty-test-suite', '--colors=never', '--log-junit=' . $report];
        if ($selection !== 'all') $command[] = $selection === 'native' ? $nativeSelector : $pest;
        $run = new Process($command, $root . '/tests');
        $run->setTimeout(30);
        $run->run();
        expect($run->getExitCode())->toBe(0, $run->getOutput() . $run->getErrorOutput());
        $check = new Process([PHP_BINARY, 'tools/verify_pest_inventory.php', $configuration, $report], $root . '/tests');
        $check->setTimeout(60);
        $check->run();
        expect($check->getExitCode())->toBe($selection === 'all' ? 0 : 1, $check->getOutput() . $check->getErrorOutput())
            ->and($check->getOutput() . $check->getErrorOutput())->toContain($selection === 'all' ? 'PASS: 2 registered files' : 'recorded 0');
    } finally {
        if (is_resource($handle)) fclose($handle);
        unlink($native);
        if ($configuration !== false) unlink($configuration);
    }
})->with('native selections');

dataset('native selections', function (): iterable {
    yield 'complete mixed registration' => ['all'];
    yield 'Pest suite omitted' => ['native'];
    yield 'native suite omitted' => ['pest'];
});

test('the installed runner cannot hide an omitted suite behind a passing aggregate', function (bool $partial): void {
    $root = dirname(__DIR__, 2);
    $configuration = tempnam($root . '/tests', 'pest-inventory-');
    expect($configuration)->not->toBeFalse();
    try {
        file_put_contents($configuration, '<phpunit bootstrap="bootstrap-unit.php"><testsuites><testsuite name="probe"><file>Unit/Core/PathHelpersTest.php</file><file>Unit/PhpStatementSourceTest.php</file></testsuite></testsuites></phpunit>');
        $report = $this->directory . '/native.xml';
        $command = [PHP_BINARY, 'vendor/bin/pest', '--test-directory=.', '--configuration=' . $configuration, '--fail-on-empty-test-suite', '--colors=never', '--log-junit=' . $report];
        if ($partial) {
            $command[] = 'Unit/Core/PathHelpersTest.php';
        }
        $run = new Process($command, $root . '/tests');
        $run->setTimeout(30);
        $run->run();
        expect($run->getExitCode())->toBe(0, $run->getOutput() . $run->getErrorOutput());
        $check = new Process([PHP_BINARY, 'tools/verify_pest_inventory.php', $configuration, $report], $root . '/tests');
        $check->setTimeout(60);
        $check->run();
        expect($check->getExitCode())->toBe($partial ? 1 : 0, $check->getOutput() . $check->getErrorOutput())
            ->and($check->getOutput() . $check->getErrorOutput())->toContain($partial ? 'recorded 0' : 'PASS: 2 registered files');
    } finally {
        unlink($configuration);
    }
})->with('selections');

test('shard discovery preserves colored dsl and plain native classes exactly once', function (): void {
    $classes = ['NativeOneTest', 'NativeTwoTest', 'NativeThreeTest',
        'Unit\\ColoredOneTest', 'Unit\\Security\\Auth\\RemoteGraphQueryComponentsTest', 'Unit\\ColoredThreeTest'];
    $listing = "Available tests:\n";
    foreach ($classes as $index => $class) {
        $colored = $index >= 3;
        foreach (['first case', 'second case'] as $case) {
            $listing .= ($colored ? "\033[32m" : '') . ' - ' . ($colored ? 'P\\' : '') . $class
                . '::testCase"' . $case . '"' . ($colored ? "\033[39m" : '') . "\r\n";
        }
    }
    $filters = [];
    foreach ([1, 2, 3] as $shard) {
        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/tools/pest_shard_filter.php', (string) $shard, '3']);
        $process->setInput($listing);
        $process->mustRun();
        expect($process->getErrorOutput())->toContain('2 of 6 test classes');
        $filters[] = trim($process->getOutput());
    }
    foreach ($classes as $class) {
        $matches = 0;
        foreach ($filters as $filter) {
            $match = preg_match($filter, $class . '::testCase');
            expect($match)->not->toBeFalse();
            $matches += $match;
        }
        expect($matches)->toBe(1, $class . ' must be selected by exactly one shard.');
    }
    $invalid = new Process([PHP_BINARY, dirname(__DIR__) . '/tools/pest_shard_filter.php', '1', '1']);
    $invalid->setInput("\033[32mMalformed::testCase\033[39m\n");
    $invalid->run();
    expect($invalid->getExitCode())->toBe(1)
        ->and($invalid->getErrorOutput())->toContain('Only 0 test classes were listed');
});

test('shards are balanced by weight deterministically and cover every class once', function (): void {
    $weights = json_decode((string) file_get_contents(dirname(__DIR__) . '/tools/pest_shard_weights.json'), true, 4, JSON_THROW_ON_ERROR);
    expect($weights)->toBeArray();
    foreach ($weights as $class => $weight) {
        expect($class)->toBeString()
            ->and($weight)->toBeInt()
            ->toBeGreaterThan(0, $class);
    }

    // The checked-in heavy classes plus many unlisted ones, as in CI.
    $classes = array_keys($weights);
    for ($number = 1; $number <= 120; ++$number) {
        $classes[] = sprintf('Unit\\Filler%03dTest', $number);
    }
    $listing = "Available tests:\n";
    foreach (array_reverse($classes) as $class) {
        $listing .= ' - P\\' . $class . '::testCase"one"' . "\n";
    }
    $total = 6;
    $filters = [];
    $loads = [];
    foreach (range(1, $total) as $shard) {
        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/tools/pest_shard_filter.php', (string) $shard, (string) $total]);
        $process->setInput($listing);
        $process->mustRun();
        $filters[$shard] = trim($process->getOutput());
        expect(preg_match('/weight (\d+)/', $process->getErrorOutput(), $load))->toBe(1);
        $loads[$shard] = (int) $load[1];

        $again = new Process([PHP_BINARY, dirname(__DIR__) . '/tools/pest_shard_filter.php', (string) $shard, (string) $total]);
        $again->setInput(implode("\n", array_reverse(explode("\n", $listing))));
        $again->mustRun();
        expect(trim($again->getOutput()))->toBe($filters[$shard], 'The split must not depend on listing order.');
    }
    foreach ($classes as $class) {
        $matches = 0;
        foreach ($filters as $filter) {
            $matches += (int) preg_match($filter, $class . '::testCase');
        }
        expect($matches)->toBe(1, $class . ' must be selected by exactly one shard.');
    }
    // Longest-first assignment keeps the spread within the heaviest class.
    expect(max($loads) - min($loads))->toBeLessThanOrEqual(max($weights));
});

dataset('selections', function (): iterable {
    yield 'passing partial selection' => [true];
    yield 'canonical registration' => [false];
});
