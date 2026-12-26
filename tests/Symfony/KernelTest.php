<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpFoundation\Request;

abstract class KernelFixture extends TestCase
{
    use RestoresErrorHandlers;

    public static function environments(): iterable
    {
        yield ['test', true];
        yield ['prod', false];
    }
}

pest()->extend(KernelFixture::class);

dataset('environments', KernelFixture::environments(...));

test('liveness without legacy bootstrap', function (string $environment, bool $debug): void {
    $kernel = new Kernel($environment, $debug);
    try {
        $request = Request::create('/healthz');
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe(200);
        expect(json_decode($response->getContent(), true))->toBe(['status' => 'ok']);
        expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
        expect($response->headers->getCookies())->toBe([]);
        expect(defined('CACTI_VERSION'))->toBeFalse();
        $kernel->terminate($request, $response);
    } finally {
        $kernel->shutdown();
    }
})->with('environments');

test('legacy and private paths are not routed', function (): void {
    $kernel = new Kernel('test', false);
    try {
        foreach (['/', '/host.php', '/auth_login.php', '/include/config.php', '/.env', '/config/services.yaml'] as $path) {
            expect($kernel->handle(Request::create($path))->getStatusCode())->toBe(404, $path);
        }
        expect($kernel->handle(Request::create('/healthz', 'POST'))->getStatusCode())->toBe(405);
        expect($kernel->handle(Request::create('/healthz', 'HEAD'))->getContent())->toBe('');
    } finally {
        $kernel->shutdown();
    }
});

test('console and twig boot without database', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        expect($tester->run(['command' => 'about']))->toBe(0);
        expect($tester->getDisplay())->toContain('7.4.');
        $twig = $kernel->getContainer()->get('test.service_container')->get('twig');
        expect($twig->render('base.html.twig'))->toContain('<title>Kadupul</title>');
        expect($twig->createTemplate('{{ value }}')->render(['value' => '<script>']))->toBe('&lt;script&gt;');
    } finally {
        $kernel->shutdown();
    }
});

test('console offers no doctrine schema or sql commands', function (): void {
    foreach (['test', 'prod'] as $environment) {
        $kernel = new Kernel($environment, false);
        try {
            $names = array_keys((new Application($kernel))->all());
            expect(array_values(array_filter($names, static fn(string $name): bool => str_starts_with($name, 'doctrine:') || str_starts_with($name, 'dbal:'))))->toBe([]);
        } finally {
            $kernel->shutdown();
        }
    }
});

test('identity rejects untrusted cookies without legacy bootstrap', function (): void {
    $kernel = new Kernel('test', false);
    try {
        $request = Request::create('/session', 'GET', [], ['Cacti' => 'untrusted-cookie']);
        $request->headers->set('X-Remote-User', 'admin');
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe(401);
        expect(json_decode($response->getContent(), true))->toBe(['error' => 'authentication_required']);
        expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
        expect($response->headers->getCookies())->toBe([]);
        expect($kernel->handle(Request::create('/session', 'POST'))->getStatusCode())->toBe(405);
        expect($kernel->handle(Request::create('/session', 'HEAD'))->getContent())->toBe('');
        expect(defined('CACTI_VERSION'))->toBeFalse();
    } finally {
        $kernel->shutdown();
    }
});

test('inventory fails closed without legacy bootstrap', function (): void {
    $kernel = new Kernel('test', true);
    try {
        foreach (['/inventory/devices', '/inventory/devices.json', '/inventory/devices.csv'] as $path) {
            expect($kernel->handle(Request::create($path))->getStatusCode())->toBe(401);
            expect($kernel->handle(Request::create($path, 'POST'))->getStatusCode())->toBe(405);
        }
        expect($kernel->handle(Request::create('/inventory/devices/1/edit'))->getStatusCode())->toBe(401);
        expect($kernel->handle(Request::create('/inventory/devices?page[]=1'))->getStatusCode())->toBe(400);
        expect(defined('CACTI_VERSION'))->toBeFalse();
    } finally {
        $kernel->shutdown();
    }
});

test('device forms reject anonymous requests before loading installation configuration', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $configuration = $this->createMock(\Kadupul\Platform\Contract\LegacyConfiguration::class);
        $configuration->expects(self::never())->method('values');
        $kernel->getContainer()->get('test.service_container')->set(\Kadupul\Platform\Contract\LegacyConfiguration::class, $configuration);
        foreach (['/inventory/devices/1/edit', '/inventory/devices/new'] as $path) {
            $response = $kernel->handle(Request::create($path));
            expect($response->getStatusCode())->toBe(401);
            expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
        }
    } finally {
        $kernel->shutdown();
    }
});

test('production device edit route rejects anonymous request without installation configuration', function (): void {
    $kernel = new Kernel('prod', false);
    try {
        $response = $kernel->handle(Request::create('/inventory/devices/1/edit'));
        expect($response->getStatusCode())->toBe(401);
    } finally {
        $kernel->shutdown();
    }
});
