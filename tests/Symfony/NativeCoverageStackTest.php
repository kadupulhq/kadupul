<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\NativeCoverageStack;

use Kadupul\Tests\NativeCoverageStack;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/NativeCoverageStack.php';
require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

const PRODUCER = 'tests/Fixtures/native-coverage-stack-prepend.php';
const TARGET = 'tests/Fixtures/native-coverage-stack-target.php';
const UNEXECUTED = 'src/Alerting/Domain/AdministratorRecipient.php';
const SOURCES = ['composer.lock', 'tests/composer.lock', 'tests/Symfony/NativeCoverageStack.php', 'tests/Symfony/NativeCoverageStackTest.php',
    'tests/Helpers/NativeChildCoverageEvidence.php', 'tests/Fixtures/rrd-process-coverage.php', TARGET, UNEXECUTED];

beforeEach(function (): void {
    $this->directory = null;
});

afterEach(function (): void {
    if ($this->directory !== null) {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
            else unlink($file->getPathname());
        }
        rmdir($this->directory);
    }
});

test('the active parent is matched to a canonical installed library and version', function (): void {
    $root = dirname(__DIR__, 2);
    $stack = NativeCoverageStack::capture($root);
    expect(['application', 'tests'])->toContain($stack['stack'])
        ->and($stack['version'])->not->toBe('')
        ->and(preg_match('/\A[a-f0-9]{64}\z/D', $stack['class_sha256']))->toBe(1);
    $expected = getenv('KADUPUL_EXPECT_COVERAGE_STACK');
    if ($expected !== false) expect($stack['stack'])->toBe($expected);
    if (getenv('KADUPUL_EXPECT_NODEV_APPLICATION') === '1') expect($root . '/include/vendor/phpunit/php-code-coverage/src/CodeCoverage.php')->not->toBeFile();
    expect(NativeCoverageStack::bootstrap($root, $stack))->toBe($root . ($stack['stack'] === 'application' ? '/include/vendor' : '/tests/vendor'));
});

test('unknown stacks arbitrary paths and stale identities are refused before any autoload', function (): void {
    $root = dirname(__DIR__, 2);
    $stack = NativeCoverageStack::capture($root);
    $directory = directory();
    $arbitrary = $directory . '/arbitrary.php';
    expect(file_put_contents($arbitrary, '<?php file_put_contents(__DIR__ . "/executed", "unexpected");'))->not->toBeFalse();
    foreach ([[], array_replace($stack, ['stack' => $arbitrary]), array_replace($stack, ['stack' => 'unknown']),
        array_replace($stack, ['version' => 'stale']), array_replace($stack, ['class_sha256' => str_repeat('0', 64)]),
        $stack + ['autoload' => $arbitrary]] as $description) {
        try {
            NativeCoverageStack::bootstrap($root, $description);
            $this->fail('An untrusted or stale coverage handoff was accepted.');
        } catch (\RuntimeException) {
            expect($directory . '/executed')->not->toBeFile();
        }
    }
});

test('a parent library from another project root cannot be rebound', function (): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('outside the installed test stacks');
    NativeCoverageStack::capture(directory());
});

test('a rebound root cannot run its autoloader before the loaded class is verified', function (): void {
    $root = dirname(__DIR__, 2);
    $stack = NativeCoverageStack::capture($root);
    $directory = directory();
    $vendor = $directory . ($stack['stack'] === 'application' ? '/include/vendor' : '/tests/vendor');
    expect(mkdir($vendor . '/phpunit/php-code-coverage/src', 0700, true))->toBeTrue()
        ->and(mkdir($vendor . '/composer', 0700))->toBeTrue();
    $class = (new \ReflectionClass(\SebastianBergmann\CodeCoverage\CodeCoverage::class))->getFileName();
    expect($class)->toBeString()
        ->and(copy($class, $vendor . '/phpunit/php-code-coverage/src/CodeCoverage.php'))->toBeTrue()
        ->and(file_put_contents($vendor . '/composer/installed.json', json_encode(['packages' => [
            ['name' => 'phpunit/php-code-coverage', 'version_normalized' => $stack['version']],
        ]], JSON_THROW_ON_ERROR)))->not->toBeFalse()
        ->and(file_put_contents($vendor . '/autoload.php', '<?php file_put_contents(' . var_export($directory . '/executed', true) . ', "unexpected");'))->not->toBeFalse();
    try {
        NativeCoverageStack::bootstrap($directory, $stack);
        $this->fail('A different project rebound the active parent.');
    } catch (\RuntimeException) {
        expect($directory . '/executed')->not->toBeFile()
            ->and(NativeCoverageStack::capture($root))->toBe($stack);
    }
});

dataset('library loaders', function (): iterable {
    yield 'helper' => ['require $argv[1] . "/tests/Helpers/NativeChildCoverageEvidence.php"; NativeChildCoverageEvidence::loadLibrary($argv[1]);'];
    yield 'bootstrap' => ['require $argv[1] . "/tests/Symfony/NativeCoverageStack.php"; Kadupul\Tests\NativeCoverageStack::bootstrap($argv[1], Kadupul\Tests\NativeCoverageStack::installed($argv[1], "tests"));'];
});

test('a child loads the unit library without the application', function (string $load): void {
    $root = (string) realpath(dirname(__DIR__, 2));
    expect($root . '/tests/vendor/phpunit/php-code-coverage')->toBeDirectory('Install the tests dependencies.');
    $child = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', '-r', $load . ' '
            . 'echo json_encode([(new ReflectionClass(SebastianBergmann\CodeCoverage\CodeCoverage::class))->getFileName(), '
            . 'array_keys(Composer\Autoload\ClassLoader::getRegisteredLoaders()), class_exists("Kadupul\Kernel"), '
            . 'array_values(array_filter(get_included_files(), static fn(string $file): bool => str_contains($file, "/include/")))]);', $root]);
    $child->mustRun();
    expect($child->getErrorOutput())->toBe('')
        ->and(json_decode($child->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe([
            $root . '/tests/vendor/phpunit/php-code-coverage/src/CodeCoverage.php', [$root . '/tests/vendor'], false, [],
        ]);
})->with('library loaders');

test('an already registered unit library keeps its loader order', function (): void {
    $root = (string) realpath(dirname(__DIR__, 2));
    $child = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', '-r', 'require $argv[1] . "/include/vendor/autoload.php"; require $argv[1] . "/tests/vendor/autoload.php"; '
            . '$loader = Composer\Autoload\ClassLoader::getRegisteredLoaders()[$argv[1] . "/tests/vendor"]; $loader->unregister(); $loader->register(false); $order = spl_autoload_functions(); '
            . 'require $argv[1] . "/tests/Helpers/NativeChildCoverageEvidence.php"; '
            . 'echo json_encode([NativeChildCoverageEvidence::loadLibrary($argv[1]) === $loader, spl_autoload_functions() === $order, '
            . '(new ReflectionClass(Symfony\Contracts\Service\ResetInterface::class))->getFileName(), '
            . '(new ReflectionClass(SebastianBergmann\CodeCoverage\CodeCoverage::class))->getFileName()]);', $root]);
    $child->mustRun();
    expect($child->getErrorOutput())->toBe('')
        ->and(json_decode($child->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe([true, true, $root . '/include/vendor/symfony/service-contracts/ResetInterface.php',
            $root . '/tests/vendor/phpunit/php-code-coverage/src/CodeCoverage.php']);
});

dataset('copy modes', function (): iterable {
    yield 'executed primary copy' => [false];
    yield 'executed primary and unexecuted additional alias' => [true];
});

test('actual collector serializes and merges only the version bound parent stack', function (bool $additionalCopy): void {
    if (!extension_loaded('pcov')) $this->markTestSkipped('The collector round-trip requires the coverage job\'s PCOV extension.');
    $root = dirname(__DIR__, 2);
    $stack = NativeCoverageStack::capture($root);
    $directory = directory();
    $copy = $directory . '/target.php';
    expect(copy($root . '/' . TARGET, $copy))->toBeTrue();
    $unused = $directory . '/never-included.php';
    $unexecuted = $directory . '/never-recipient.php';
    if ($additionalCopy) {
        expect(copy($root . '/' . TARGET, $unused))->toBeTrue()
            ->and(copy($root . '/' . UNEXECUTED, $unexecuted))->toBeTrue();
    }
    $scenario = hash('sha256', json_encode([$stack, $additionalCopy], JSON_THROW_ON_ERROR));
    $probe = new Process([PHP_BINARY, '-r', 'exit(extension_loaded("pcov") ? 0 : 1);']);
    $probe->run();
    expect([0, 1])->toContain($probe->getExitCode());
    $extension = $probe->isSuccessful() ? [] : ['-d', 'extension=pcov.so'];
    $child = new Process([PHP_BINARY, ...$extension, '-d', 'pcov.enabled=1', '-d', 'pcov.directory=/',
        '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'auto_prepend_file=' . $root . '/' . PRODUCER, $copy], null, [
            'KADUPUL_NATIVE_COVERAGE_STACK' => json_encode($stack, JSON_THROW_ON_ERROR),
            'KADUPUL_NATIVE_COVERAGE_DIRECTORY' => $directory, 'KADUPUL_NATIVE_COVERAGE_COPY' => $copy, 'KADUPUL_NATIVE_COVERAGE_SCENARIO' => $scenario,
            'KADUPUL_NATIVE_UNUSED_COVERAGE_COPY' => $additionalCopy ? $unused : false,
            'KADUPUL_NATIVE_UNUSED_PRODUCTION_COPY' => $additionalCopy ? $unexecuted : false,
        ], timeout: 20);
    $child->mustRun();
    expect($child->getOutput())->toBe('42')
        ->and($child->getErrorOutput())->toBe('');
    $reports = glob($directory . '/*.coverage');
    expect($reports)->toBeArray()
        ->toHaveCount(1);
    $markers = ['native-parent-stack-probe-terminated'];
    $coverage = \NativeChildCoverageEvidence::load($reports[0], $root, PRODUCER, $scenario, SOURCES, $markers, [TARGET], $stack);
    expect(\NativeChildCoverageEvidence::load($reports[0], $root, PRODUCER, $scenario, SOURCES, $markers, [TARGET]))->toBeInstanceOf(\SebastianBergmann\CodeCoverage\CodeCoverage::class)
        ->and(\NativeChildCoverageEvidence::verifyRejections($reports[0], $root, PRODUCER, $scenario, SOURCES, $markers, [TARGET], TARGET, $stack))->toBe(count(SOURCES) + count($markers) + 15)
        ->and($coverage->getTests())->toHaveCount(1)
        ->and(array_key_first($coverage->getTests()))->toBe('native RRD child ' . substr(basename($reports[0], '.coverage'), strlen('child-')));
    foreach (array_keys($coverage->getTests()) as $id) {
        expect(preg_match('/\Anative RRD child [1-9][0-9]*-[a-f0-9]{32}\z/D', $id))->toBe(1);
    }
    expect($coverage->getData(true)->lineCoverage()[realpath($root . '/' . TARGET)])->not->toBeEmpty()
        ->and($coverage->filter()->files())->toHaveCount($additionalCopy ? 2 : 1)
        ->and($coverage->filter()->files())->toContain(realpath($root . '/' . TARGET));
    if ($additionalCopy) {
        \PHPUnit\Framework\Assert::assertArrayNotHasKey(realpath($unused), $coverage->getData(true)->lineCoverage());
        \PHPUnit\Framework\Assert::assertArrayNotHasKey(realpath($unexecuted), $coverage->getData(true)->lineCoverage());
        $canonicalUnexecuted = realpath($root . '/' . UNEXECUTED);
        expect($coverage->filter()->files())->toContain($canonicalUnexecuted);
        \PHPUnit\Framework\Assert::assertArrayNotHasKey($canonicalUnexecuted, $coverage->getData(true)->lineCoverage());
        $final = $coverage->getData()->lineCoverage();
        \PHPUnit\Framework\Assert::assertArrayHasKey($canonicalUnexecuted, $final);
        expect($final[$canonicalUnexecuted])->not->toBeEmpty()
            ->and(array_filter($final[$canonicalUnexecuted], static fn($hits): bool => is_array($hits) && $hits !== []))->toBe([]);
    }
    if (\PHPUnit\Runner\CodeCoverage::instance()->isActive()) \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage()->merge($coverage);
    $original = file_get_contents($reports[0] . '.json');
    expect($original)->toBeString();
    $evidence = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
    $evidence['coverage_stack']['version'] = 'foreign';
    expect(file_put_contents($reports[0], 'invalid serialized data'))->not->toBeFalse();
    $evidence['report'] = hash_file('sha256', $reports[0]);
    expect(file_put_contents($reports[0] . '.json', json_encode($evidence, JSON_THROW_ON_ERROR)))->not->toBeFalse();
    foreach ([$stack, null] as $expectedStack) {
        expect(fn() => \NativeChildCoverageEvidence::load($reports[0], $root, PRODUCER, $scenario, SOURCES, $markers, [TARGET], $expectedStack))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('coverage stack');
        }, message: 'A foreign stack reached deserialization.');
    }
})->with('copy modes');

function directory(): string
{
    if (test()->directory === null) {
        $directory = (string) realpath(sys_get_temp_dir()) . '/native-coverage-stack-' . bin2hex(random_bytes(8));
        expect(mkdir($directory, 0700))->toBeTrue();
        test()->directory = $directory;
    }
    return test()->directory;
}
