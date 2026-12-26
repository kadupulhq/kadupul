<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SystemDiagnosticsRoutes;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Port\SystemDiagnostics;
use Kadupul\Platform\Application\Port\UtilityExtensions;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Application\Query\ViewUtilities;
use Kadupul\Platform\Application\ReadModel\DiagnosticPage;
use Kadupul\Platform\Application\ReadModel\TechnicalSupportExtensions;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\Diagnostics\DiagnosticFilters;
use Kadupul\Platform\Domain\Diagnostics\DiagnosticScreen;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->failed = false;
    $this->empty = false;
    $this->reads = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(RrdCheckAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denied ? throw new RrdCheckAccessDenied(false) : $this->actor);
    $container->set(RrdCheckAccess::class, $access);
    $reader = $this->createMock(SystemDiagnostics::class);
    $reader->method('read')->willReturnCallback(function (DiagnosticScreen $screen, DiagnosticFilters $filters, int $actorId): DiagnosticPage {
        $this->reads[] = [$screen, $filters, $actorId];
        if ($this->failed) {
            throw new \RuntimeException('Private database credentials');
        }
        return new DiagnosticPage(['Name', 'Value'], $this->empty ? [] : [['<script>alert(1)</script>', 'Router <b>'], ['zero', 0]], !$this->empty);
    });
    $container->set(SystemDiagnostics::class, $reader);
    $extensions = $this->createMock(UtilityExtensions::class);
    $extensions->method('technicalSupport')->willReturn(new TechnicalSupportExtensions());
    $container->set(ViewUtilities::class, new ViewUtilities($access, $extensions));
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/monitoring/']);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

function screens(): iterable
{
    foreach (DiagnosticScreen::cases() as $screen) {
        yield $screen->value => [$screen, '/utilities/system' . ($screen === DiagnosticScreen::Menu ? '' : '/' . $screen->value)];
    }
}

test('every screen is reachable escaped and read only', function (DiagnosticScreen $screen, string $path): void {
    $response = request($path);
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent())
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    $html = (string) $response->getContent();
    $document = new \DOMDocument();
    @$document->loadHTML($html);
    $xpath = new \DOMXPath($document);
    expect($xpath->query('//main[@id="system-diagnostics"]/h1')->length)->toBe(1)
        ->and($xpath->query('//main/nav[1]//a')->length)->toBe(10)
        ->and($xpath->query('//main/nav[1]//a[@aria-current="page"]')->length)->toBe(1)
        ->and($xpath->query('//main/p/a[@href="/utilities"]')->length)->toBe(1)
        ->and($html)->not->toContain('utilities.php')
        ->and($xpath->query('//main//script | //main//*[@onclick] | //main//form[@method="post"]')->length)->toBe(0);
    if ($screen !== DiagnosticScreen::Menu) {
        expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
            ->not->toContain('<script>alert')
            ->and($xpath->query('//main//thead//th[@scope="col"]')->length)->toBe(2)
            ->and($xpath->query('//main//a[@rel="next"]')->length)->toBe(1);
    }
    expect($this->reads[0][0])->toBe($screen)
        ->and($this->reads[0][2])->toBe(42)
        ->and(request($path, 'HEAD')->getStatusCode())->toBe(200)
        ->and(request($path, 'HEAD')->getContent())->toBe('');
    $before = count($this->reads);
    expect(request($path, 'POST')->getStatusCode())->toBe(405)
        ->and($this->reads)->toHaveCount($before);
})->with(screens(...));

test('authorization precedes malformed input and data reads', function (DiagnosticScreen $screen, string $path): void {
    $this->actor = null;
    expect(request($path . '?filter[]=bad')->getStatusCode())->toBe(401);
    $this->actor = new Actor(42, 'operator');
    $this->denied = true;
    expect(request($path . '?filter[]=bad')->getStatusCode())->toBe(403)
        ->and($this->reads)->toBe([]);
})->with(screens(...));

test('filters carry through paging and keep an explicit zero device', function (): void {
    $response = request('/utilities/system/poller-cache?filter=router&host_id=0&template_id=0&poller_action=0&status=0&rows=10&page=2');
    expect($response->getStatusCode())->toBe(200);
    $html = (string) $response->getContent();
    foreach (['host_id=0', 'template_id=0', 'poller_action=0', 'status=0', 'rows=10', 'filter=router', 'page=3'] as $part) {
        expect($html)->toContain($part);
    }
    expect($this->reads[0][1]->offset())->toBe(10)
        ->and($html)->toContain('name="host_id" value="0"')
        ->not->toContain('name="page"');
});

test('malformed shapes bounds and unexpected fields never reach the reader', function (): void {
    foreach (['filter[]=x', 'rows=0', 'rows=1000000', 'rows=-1', 'page=0', 'page=100000', 'page=1e3', 'page=1.2', 'host_id=-2', 'host_id=16777216', 'host_id[]=1', 'poller_action=3', 'status=2', 'filter=%00', 'filter=' . str_repeat('x', 513), 'purge=1', 'screen=php'] as $query) {
        expect(request('/utilities/system/poller-cache?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect(request('/utilities/system/data-query-cache?with_index=2')->getStatusCode())->toBe(400)
        ->and($this->reads)->toBe([]);
});

test('unicode search uses the same character limit as the browser', function (): void {
    expect(request('/utilities/system/php?filter=' . rawurlencode(str_repeat('é', 512)))->getStatusCode())->toBe(200)
        ->and(request('/utilities/system/php?filter=' . rawurlencode(str_repeat('é', 513)))->getStatusCode())->toBe(400)
        ->and($this->reads)->toHaveCount(1);
});

test('empty and failed reads have distinct outcomes without private errors', function (): void {
    $this->empty = true;
    $empty = request('/utilities/system/php');
    expect($empty->getStatusCode())->toBe(200)
        ->and((string) $empty->getContent())->toContain('No diagnostic records found.')
        ->and((string) $empty->getContent())->not->toContain('rel="next"');
    $this->failed = true;
    $error = request('/utilities/system/php');
    expect($error->getStatusCode())->toBe(502)
        ->and((string) $error->getContent())->not->toContain('Private database');
});

test('links retain the installation and front controller base path', function (): void {
    $request = Request::create('https://localhost/monitoring/app.php/utilities/system/php?rows=10&page=2', server: [
        'SCRIPT_NAME' => '/monitoring/app.php', 'SCRIPT_FILENAME' => '/srv/monitoring/app.php',
        'PHP_SELF' => '/monitoring/app.php/utilities/system/php',
    ]);
    $response = $this->kernel->handle($request);
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getContent())->toContain('href="/monitoring/app.php/utilities/system"')
        ->and((string) $response->getContent())->toContain('href="/monitoring/app.php/utilities"')
        ->and((string) $response->getContent())->toContain('/monitoring/app.php/utilities/system/php?filter=');
});

test('locale is selected through the real preference subscriber', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $pdo->exec("INSERT INTO settings VALUES ('i18n_language_support','1'), ('i18n_auto_detection','0'), ('i18n_default_language','en')");
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $preference = $this->createMock(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn('fr-BE');
    $container->set(LocalePreference::class, $preference);
    foreach (screens() as [$screen, $path]) {
        $response = $this->kernel->handle(Request::create($path, cookies: ['Cacti' => 'test']));
        expect($response->getStatusCode())->toBe(200)
            ->and((string) $response->getContent())->toContain('<html lang="fr">')
            ->and((string) $response->getContent())->toContain('Utilitaires système');
    }
});

test('collector routes refuse offline fallback', function (): void {
    $directory = sys_get_temp_dir() . '/diagnostic-configuration-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    $source = "<?php\n\$poller_id = 2;\n\$database_hostname = 'collector-db';\n\$database_username = 'local';\n\$database_default = 'local';\n\$rdatabase_hostname = 'primary-db';\n\$rdatabase_username = 'primary';\n\$rdatabase_default = 'primary';\n\$rdatabase_password = '';\n";
    try {
        foreach (DiagnosticScreen::cases() as $screen) {
            $request = Request::create('/utilities/system');
            $request->attributes->set('_route', 'platform_diagnostics_' . str_replace('-', '_', $screen->value));
            $requests = new \Symfony\Component\HttpFoundation\RequestStack();
            $requests->push($request);
            file_put_contents($directory . '/include/config.php', $source . "\$conn_mode = 'offline';\n");
            expect(fn() => (new \Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration($directory, $requests))->values())->toThrow(function (\RuntimeException $error): void {
                expect($error->getMessage())->toBe('Online primary configuration is required for collector administration.');
            }, message: 'Offline collector must not fall back to its local database.');
        }
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

function request(string $path, string $method = 'GET'): Response
{
    return test()->kernel->handle(Request::create($path, $method));
}
