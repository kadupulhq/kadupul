<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The preflight runs unchanged in a child process. Its version constant is
 * unqualified, so a namespace can stand in for another PHP release.
 */
function runtime_floor_preflight(int $version): array
{
    $source = file_get_contents(dirname(__DIR__, 2) . '/include/runtime.php');
    expect($source)->toStartWith('<?php');
    $code = "namespace OtherRelease; const PHP_VERSION_ID = $version;" . substr($source, strlen('<?php')) . "\necho 'started';";
    $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = [stream_get_contents($pipes[1]), trim(stream_get_contents($pipes[2]))];

    return [proc_close($process), ...$output];
}

test('the preflight stops releases below the floor before anything loads', function (int $version, array $expected): void {
    expect(runtime_floor_preflight($version))->toBe($expected);
})->with([
    '8.3.99' => [80399, [1, '', 'Kadupul main requires PHP 8.4.1 or later.']],
    '8.4.0' => [80400, [1, '', 'Kadupul main requires PHP 8.4.1 or later.']],
    '8.4.1' => [80401, [0, 'started', '']],
    '8.5.0' => [80500, [0, 'started', '']],
]);

test('every declaration of the PHP floor names the same release', function (): void {
    $root = dirname(__DIR__, 2);
    $application = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $runner = json_decode(file_get_contents($root . '/tests/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $infrastructure = $root . '/src/Platform/Infrastructure/Legacy/';
    $comparison = file_get_contents($infrastructure . 'InstallerRuntimeComparison.php');

    expect($application['require']['php'])->toBe('>=8.4.1')
        ->and($application['config']['platform']['php'])->toBe('8.4.1')
        ->and($runner['config']['platform']['php'])->toBe('8.4.1')
        ->and(file_get_contents($infrastructure . 'NativeInstallerBackend.php'))->toContain("version_compare(PHP_VERSION, '8.4.1', '>=')")
        ->and($comparison)->toContain('$web[\'version_id\'] >= 80401 && $worker[\'version_id\'] >= 80401', 'Both runtimes must support PHP 8.4.1;')
        ->and(file_get_contents($root . '/include/global_constants.php'))->toContain("define('CACTI_PHP_VERSION_MINIMUM', '8.4.1');")
        ->and(file_get_contents($root . '/README.md'))->toContain('| `main` | 8.4.1 or later |');
});

test('tests load the application\'s packages and only the runner from its own tree', function (string $class, string $tree): void {
    $file = (new ReflectionClass($class))->getFileName();

    expect($file)->toStartWith(dirname(__DIR__, 2) . $tree);
})->with([
    'Symfony Console' => [Symfony\Component\Console\Application::class, '/include/vendor/symfony/console/'],
    'Symfony HTTP kernel' => [Symfony\Component\HttpKernel\Kernel::class, '/include/vendor/symfony/http-kernel/'],
    'Symfony Process' => [Symfony\Component\Process\Process::class, '/include/vendor/symfony/process/'],
    'class no test file loads' => [Symfony\Component\Process\ExecutableFinder::class, '/include/vendor/symfony/process/'],
    'service contracts' => [Symfony\Contracts\Service\ResetInterface::class, '/include/vendor/symfony/service-contracts/'],
    'PHPUnit' => [PHPUnit\Framework\TestCase::class, '/tests/vendor/phpunit/phpunit/'],
    'coverage' => [SebastianBergmann\CodeCoverage\CodeCoverage::class, '/tests/vendor/phpunit/php-code-coverage/'],
    'Pest' => [Pest\Expectation::class, '/tests/vendor/pestphp/pest/'],
]);

// Pest loads every test file before it runs the first test, so one file could
// change the order for all of them.
test('no test file puts the application\'s loader behind the runner\'s', function (): void {
    $tests = dirname(__DIR__);
    $moved = [];
    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($tests, FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $file): bool => !in_array($file->getFilename(), ['vendor', 'node_modules'], true),
    ));
    foreach ($files as $file) {
        // Composer's register() puts a loader last unless its argument is true. Only code at file level runs that early.
        if (str_ends_with($file->getFilename(), 'Test.php') && preg_match('/^\S.*->register\(\s*(?:prepend:\s*)?(?:false\s*)?\)/mi', file_get_contents($file->getPathname())) === 1) {
            $moved[] = substr($file->getPathname(), strlen($tests) + 1);
        }
    }
    sort($moved);

    expect($moved)->toBe([]);
});

test('a child that loads the application first still gets its packages', function (): void {
    $root = dirname(__DIR__, 2);
    $code = 'require $argv[1]; require $argv[2]; echo (new ReflectionClass(Symfony\Component\Process\Process::class))->getFileName(), "\n", (new ReflectionClass(PHPUnit\Framework\TestCase::class))->getFileName();';
    $child = new Symfony\Component\Process\Process([PHP_BINARY, '-r', $code, $root . '/include/vendor/autoload.php', $root . '/tests/vendor/autoload.php']);
    $child->mustRun();

    expect(explode("\n", $child->getOutput()))->toBe([
        $root . '/include/vendor/symfony/process/Process.php',
        $root . '/tests/vendor/phpunit/phpunit/src/Framework/TestCase.php',
    ]);
});
