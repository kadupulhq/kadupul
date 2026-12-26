<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReportCollector;

use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

// Every report route runs on a remote collector only against an online
// primary, through the real InstallationConfiguration, and an offline
// collector answers 503 without diagnostics.

beforeEach(function (): void {
    $this->directory = '';
    $this->directory = sys_get_temp_dir() . '/report-collector-' . bin2hex(random_bytes(8));
    expect(mkdir($this->directory . '/include', 0700, true))->toBeTrue();
});

afterEach(function (): void {
    if (is_file($this->directory . '/include/config.php')) {
        unlink($this->directory . '/include/config.php');
    }
    rmdir($this->directory . '/include');
    rmdir($this->directory);
});

/** @return list<string> */
function routes(): array
{
    $kernel = new Kernel('test', true);
    $kernel->boot();
    $names = array_values(array_filter(array_keys($kernel->getContainer()->get('router')->getRouteCollection()->all()), static fn(string $name): bool => str_starts_with($name, 'reporting_')));
    $kernel->shutdown();

    return $names;
}

test('every report route needs an online primary on a collector', function (): void {
    $routes = routes();
    expect($routes)->toHaveCount(12);
    foreach (["\$poller_id = 2;\n\$conn_mode = 'offline';\n" => 'Online primary configuration is required for collector administration.',
        "\$poller_id = 2;\n" => 'Online primary configuration is required for collector administration.'] as $config => $refusal) {
        config($config);
        foreach ([...$routes, 'not_a_report_route'] as $route) {
            expect(fn() => configuration($route)->values())->toThrow(function (\RuntimeException $error) use (&$route, &$refusal): void {
                // A route outside the allowlist is refused before the primary is considered.
                expect($error->getMessage())->toBe($route === 'not_a_report_route' ? 'The Symfony application requires the primary MySQL installation outside supported online collector administration routes.' : $refusal, $route);
            }, message: $route . ' used the collector database.');
        }
    }
    config("\$poller_id = 1;\n\$database_default = 'cacti';\n");
    expect([($values = configuration('reporting_reports_admin')->values())['database'], $values['collector_id']])->toBe(['cacti', 1]);
});

test('an offline collector answers 503 without diagnostics', function (): void {
    config("\$poller_id = 2;\n\$conn_mode = 'offline';\n");
    $kernel = new Kernel('test', true);
    $kernel->boot();
    $container = $kernel->getContainer()->get('test.service_container');
    $container->set(LegacyConfiguration::class, new InstallationConfiguration($this->directory, $container->get('request_stack')));
    $origin = ['HTTP_ORIGIN' => 'http://localhost'];
    foreach ([['GET', '/reports/user'], ['GET', '/reports/admin/1?tab=items'], ['GET', '/reports/user/1/preview'], ['GET', '/reports/user/options/hosts'],
        ['POST', '/reports/user/1/send'], ['POST', '/reports/admin/action/delete'], ['POST', '/reports/user/1/items/2/up'], ['GET', '/reports/user/legacy?action=edit&id=1']] as [$method, $path]) {
        $response = $kernel->handle(Request::create($path, $method, cookies: ['Cacti' => 'session'], server: $origin));
        expect($response->getStatusCode())->toBe(503, $path)
            ->and($response->getContent())->toBe('Reports are unavailable. Reload before retrying.', $path)
            ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    }
    // Other routes keep their own handling.
    expect($kernel->handle(Request::create('/graph-definitions/vdefs', cookies: ['Cacti' => 'session']))->getStatusCode())->not->toBe(503);
    $kernel->shutdown();
});

function config(string $body): void
{
    expect(file_put_contents(test()->directory . '/include/config.php', "<?php\n" . $body))->not->toBeFalse();
}

function configuration(string $route): InstallationConfiguration
{
    $requests = new RequestStack();
    $request = Request::create('/');
    $request->attributes->set('_route', $route);
    $requests->push($request);

    return new InstallationConfiguration(test()->directory, $requests);
}
