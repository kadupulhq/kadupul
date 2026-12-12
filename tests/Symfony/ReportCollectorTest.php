<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Every report route runs on a remote collector only against an online
 * primary, through the real InstallationConfiguration, and an offline
 * collector answers 503 without diagnostics.
 */
final class ReportCollectorTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/report-collector-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory . '/include', 0700, true));
    }

    protected function tearDown(): void
    {
        if (is_file($this->directory . '/include/config.php')) {
            unlink($this->directory . '/include/config.php');
        }
        rmdir($this->directory . '/include');
        rmdir($this->directory);
    }

    /** @return list<string> */
    private static function routes(): array
    {
        $kernel = new Kernel('test', true);
        $kernel->boot();
        $names = array_values(array_filter(array_keys($kernel->getContainer()->get('router')->getRouteCollection()->all()), static fn(string $name): bool => str_starts_with($name, 'reporting_')));
        $kernel->shutdown();

        return $names;
    }

    public function testEveryReportRouteNeedsAnOnlinePrimaryOnACollector(): void
    {
        $routes = self::routes();
        self::assertCount(12, $routes);
        foreach (["\$poller_id = 2;\n\$conn_mode = 'offline';\n" => 'Online primary configuration is required for collector administration.',
            "\$poller_id = 2;\n" => 'Online primary configuration is required for collector administration.'] as $config => $refusal) {
            $this->config($config);
            foreach ([...$routes, 'not_a_report_route'] as $route) {
                try {
                    $this->configuration($route)->values();
                    self::fail($route . ' used the collector database.');
                } catch (\RuntimeException $error) {
                    // A route outside the allowlist is refused before the primary is considered.
                    self::assertSame($route === 'not_a_report_route' ? 'The Symfony application requires the primary MySQL installation outside supported online collector administration routes.' : $refusal, $error->getMessage(), $route);
                }
            }
        }
        $this->config("\$poller_id = 1;\n\$database_default = 'cacti';\n");
        self::assertSame(['cacti', 1], [($values = $this->configuration('reporting_reports_admin')->values())['database'], $values['collector_id']]);
    }

    public function testAnOfflineCollectorAnswers503WithoutDiagnostics(): void
    {
        $this->config("\$poller_id = 2;\n\$conn_mode = 'offline';\n");
        $kernel = new Kernel('test', true);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->set(LegacyConfiguration::class, new InstallationConfiguration($this->directory, $container->get('request_stack')));
        $origin = ['HTTP_ORIGIN' => 'http://localhost'];
        foreach ([['GET', '/reports/user'], ['GET', '/reports/admin/1?tab=items'], ['GET', '/reports/user/1/preview'], ['GET', '/reports/user/options/hosts'],
            ['POST', '/reports/user/1/send'], ['POST', '/reports/admin/action/delete'], ['POST', '/reports/user/1/items/2/up'], ['GET', '/reports/user/legacy?action=edit&id=1']] as [$method, $path]) {
            $response = $kernel->handle(Request::create($path, $method, cookies: ['Cacti' => 'session'], server: $origin));
            self::assertSame(503, $response->getStatusCode(), $path);
            self::assertSame('Reports are unavailable. Reload before retrying.', $response->getContent(), $path);
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
        // Other routes keep their own handling.
        self::assertNotSame(503, $kernel->handle(Request::create('/graph-definitions/vdefs', cookies: ['Cacti' => 'session']))->getStatusCode());
        $kernel->shutdown();
    }

    private function config(string $body): void
    {
        self::assertNotFalse(file_put_contents($this->directory . '/include/config.php', "<?php\n" . $body));
    }

    private function configuration(string $route): InstallationConfiguration
    {
        $requests = new RequestStack();
        $request = Request::create('/');
        $request->attributes->set('_route', $route);
        $requests->push($request);

        return new InstallationConfiguration($this->directory, $requests);
    }
}
