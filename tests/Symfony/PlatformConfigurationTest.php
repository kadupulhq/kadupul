<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PlatformConfiguration;

use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\LinkStore;
use Kadupul\Platform\Contract\PlatformConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;

// include/global.php still fills $config, and the array stays the contract.
// These cases run a byte-identical copy of it and hold the typed object to
// the values it produced.

const KEYS = [
    'base_path' => 'basePath',
    'url_path' => 'urlPath',
    'library_path' => 'libraryPath',
    'include_path' => 'includePath',
    'poller_id' => 'pollerId',
    'cacti_server_os' => 'serverOs',
];
const DATABASE = '$database_default = "cacti"; $database_hostname = "localhost"; $database_username = "cactiuser"; $database_password = "secret";';
const REMOTE = '$rdatabase_default = "cacti"; $rdatabase_hostname = "main.invalid"; $rdatabase_username = "cactiuser"; $rdatabase_password = "secret";';

beforeEach(function (): void {
    $this->scratch = '';
});

afterEach(function (): void {
    if ($this->scratch !== '') {
        exec('rm -rf ' . escapeshellarg($this->scratch));
    }
});

dataset('bootstraps', function (): iterable {
    yield 'web page on the main collector' => [DATABASE . ' $poller_id = 1; $url_path = "/kadupul/";', false];
    yield 'command-line script on the main collector' => [DATABASE . ' $poller_id = 1; $url_path = "/kadupul/";', true];
    yield 'remote collector' => [DATABASE . REMOTE . ' $poller_id = 2; $url_path = "/";', true];
    yield 'config.php without $url_path or $poller_id' => [DATABASE, false];
    yield 'empty $url_path' => [DATABASE . ' $url_path = "";', false];
    yield 'null $url_path' => [DATABASE . ' $url_path = null; $poller_id = null;', true];
});

test('object holds the values and types global php sets', function (string $config, bool $cli): void {
    $legacy = bootstrap($config, $cli);
    $platform = (new InstallationConfiguration($this->scratch))->platform();

    foreach (KEYS as $key => $property) {
        \PHPUnit\Framework\Assert::assertArrayHasKey($key, $legacy);
        expect($platform->{$property})->toBe($legacy[$key], $key);
    }
})->with('bootstraps');

test('array is still populated for legacy callers', function (): void {
    $legacy = bootstrap(DATABASE . ' $poller_id = 1; $url_path = "/kadupul/";', false);
    $root = (string) realpath($this->scratch);

    expect(array_intersect_key($legacy, array_flip(['poller_id', 'cacti_server_os', 'url_path', 'base_path', 'library_path', 'include_path', 'rra_path'])))->toBe([
        'poller_id' => 1,
        'cacti_server_os' => str_contains(PHP_OS, 'WIN') ? 'win32' : 'unix',
        'url_path' => '/kadupul/',
        'base_path' => $root,
        'library_path' => $root . '/lib',
        'include_path' => $root . '/include',
        'rra_path' => $root . '/rra',
    ]);
});

test('quoted collector id stays a string in the array only', function (): void {
    $legacy = bootstrap(DATABASE . REMOTE . ' $poller_id = "2";', true);

    expect($legacy['poller_id'])->toBe('2')
        ->and((new InstallationConfiguration($this->scratch))->platform()->pollerId)->toBe(2);
});

test('windows paths follow global php', function (): void {
    $platform = PlatformConfiguration::fromBootstrap('C:\\kadupul\\include', 3, '/graphs/', 'WINNT');

    expect($platform->basePath)->toBe('C:/kadupul')
        ->and($platform->libraryPath)->toBe('C:/kadupul/lib')
        ->and($platform->includePath)->toBe('C:\\kadupul\\include')
        ->and($platform->serverOs)->toBe('win32')
        ->and($platform->pollerId)->toBe(3)
        ->and($platform->urlPath)->toBe('/graphs/');
});

test('values the object cannot hold are refused', function (): void {
    foreach ([[0, '/'], [['1'], '/'], [new \stdClass(), '/'], [1, ['/']]] as [$pollerId, $urlPath]) {
        expect(fn() => PlatformConfiguration::fromBootstrap('/srv/kadupul/include', $pollerId, $urlPath, 'Linux'))->toThrow(\InvalidArgumentException::class, message: 'Accepted poller ' . var_export($pollerId, true) . ' and url path ' . var_export($urlPath, true));
    }
});

test('object is immutable', function (): void {
    $class = new \ReflectionClass(PlatformConfiguration::class);

    expect($class->isFinal())->toBeTrue()
        ->and($class->isReadOnly())->toBeTrue();
    foreach ($class->getProperties() as $property) {
        expect($property->isReadOnly())->toBeTrue($property->getName());
    }
    $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), $class->getMethods(\ReflectionMethod::IS_PUBLIC));
    sort($methods);
    expect($methods)->toBe(['__construct', 'fromBootstrap']);

    $platform = PlatformConfiguration::fromBootstrap('/srv/kadupul/include', 1, '/', 'Linux');
    $this->expectException(\Error::class);
    (static function (object $platform): void {
        $platform->basePath = '/tmp';
    })($platform);
});

test('container defers configuration until a value is read', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $platform = $container->get(PlatformConfiguration::class);
        $container->get(LinkStore::class);

        expect($platform)->toBeInstanceOf(PlatformConfiguration::class)
            ->and((new \ReflectionClass($platform))->isUninitializedLazyObject($platform))->toBeTrue();
    } finally {
        $kernel->shutdown();
    }
});

/**
 * @return array<string, mixed>
 */
function bootstrap(string $config, bool $cli): array
{
    test()->scratch = sys_get_temp_dir() . '/platform-configuration-' . bin2hex(random_bytes(6));
    mkdir(test()->scratch, 0700);
    $scenario = json_encode(['config' => $config, 'cli' => $cli], JSON_THROW_ON_ERROR);
    $command = escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file= '
        . escapeshellarg(dirname(__DIR__) . '/Fixtures/platform-configuration-bootstrap.php') . ' '
        . escapeshellarg($scenario) . ' ' . escapeshellarg(test()->scratch) . ' 2>&1';
    exec($command, $lines, $status);
    $output = implode("\n", $lines);
    expect($status)->toBe(0, $output);

    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}
