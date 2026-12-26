<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ConsoleHomePresentation;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\ConsoleHomeContent;
use Kadupul\Platform\Application\Port\ProductVersion;
use Kadupul\Platform\Application\ReadModel\ConsoleCollectorStatus;
use Kadupul\Platform\Application\ReadModel\ConsoleCompatibilityContent;
use Kadupul\Platform\Application\ReadModel\ConsoleHomeContent as Content;
use Kadupul\Platform\Application\ReadModel\ProductRelease;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\ConsoleLoginLocation;
use Symfony\Component\HttpFoundation\Request;

beforeEach(function (): void {
    $this->configurationDirectory = null;
});

afterEach(function (): void {
    if ($this->configurationDirectory !== null) {
        unlink($this->configurationDirectory . '/include/config.php');
        rmdir($this->configurationDirectory . '/include');
        rmdir($this->configurationDirectory);
    }
});

function loginLocation(): ConsoleLoginLocation
{
    test()->configurationDirectory = sys_get_temp_dir() . '/console-login-' . bin2hex(random_bytes(8));
    mkdir(test()->configurationDirectory . '/include', 0700, true);
    file_put_contents(test()->configurationDirectory . '/include/config.php', '<?php $url_path = "/kadupul/";');

    return new ConsoleLoginLocation(new InstallationConfiguration(test()->configurationDirectory));
}

test('anonymous and old login posts only reach the fixed login entry', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->set(ConsoleLoginLocation::class, loginLocation());
        $authenticated = $this->createMock(AuthenticatedAccess::class);
        $authenticated->method('authenticatedActor')->willReturn(null);
        $container->set(AuthenticatedAccess::class, $authenticated);
        $content = $this->createMock(ConsoleHomeContent::class);
        $content->expects($this->never())->method('forActor');
        $container->set(ConsoleHomeContent::class, $content);
        $version = $this->createMock(ProductVersion::class);
        $version->expects($this->never())->method('release');
        $container->set(ProductVersion::class, $version);
        foreach (['GET' => 302, 'POST' => 307] as $method => $status) {
            $response = $kernel->handle(Request::create('/console?return=https://foreign.invalid', $method));
            expect($response->getStatusCode())->toBe($status)
                ->and($response->headers->get('Location'))->toBe('/kadupul/login.php')
                ->and($response->headers->get('Cache-Control'))->toContain('no-store');
        }
    } finally {
        $kernel->shutdown();
    }
});

dataset('locales', function (): iterable {
    yield 'French' => ['fr-FR', 'fr', 'Vous êtes maintenant connecté', 'Récupération'];
    yield 'German' => ['de-DE', 'de-DE', 'Geräte erstellen', 'Status des entfernten Datensammlers:'];
});

test('twig escapes core values and renders the selected language while keeping approved extension html', function (string $locale, string $htmlLocale, string $introduction, string $status): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->set(ConsoleLoginLocation::class, loginLocation());
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['url_path' => '/kadupul/', 'forced_locale' => $locale]);
        $container->set(LegacyConfiguration::class, $configuration);
        $database = $this->createMock(DatabaseConnection::class);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $actor = new Actor(7, 'private-account');
        $authenticated = $this->createMock(AuthenticatedAccess::class);
        $authenticated->method('authenticatedActor')->willReturn($actor);
        $container->set(AuthenticatedAccess::class, $authenticated);
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn($actor);
        $container->set(ConsoleAccess::class, $console);
        $nonce = str_repeat('n', 24);
        $policy = "default-src 'self'; script-src 'self' 'nonce-$nonce'";
        $compatibility = new ConsoleCompatibilityContent('<meta name="fixture" content="approved">', '<aside id="before">Before</aside>', '<aside id="after">After</aside>', '<footer>Footer</footer>', ['Content-Security-Policy' => $policy], $nonce);
        $content = $this->createMock(ConsoleHomeContent::class);
        $content->expects(test()->atLeastOnce())->method('forActor')->with($actor)->willReturn(new Content(true, new ConsoleCollectorStatus('recovery', 17), $compatibility));
        $container->set(ConsoleHomeContent::class, $content);
        $version = $this->createMock(ProductVersion::class);
        $version->method('release')->willReturn(new ProductRelease('<script>bad-version</script>', '<beta>'));
        $container->set(ProductVersion::class, $version);
        $response = $kernel->handle(Request::create('/console?_locale=en', 'GET', [], ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->headers->get('Content-Security-Policy'))->toBe($policy);
        $body = $response->getContent();
        foreach (['<html lang="' . $htmlLocale . '">', $introduction, $status, '&lt;script&gt;bad-version&lt;/script&gt;', '&lt;beta&gt;', 'id="before"', 'id="after"', 'Footer'] as $text) {
            expect($body)->toContain($text);
        }
        $document = new \DOMDocument();
        @$document->loadHTML($body, LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        expect($xpath->query("//a[@href='/kadupul/host.php']")->length)->toBe(1)
            ->and($xpath->query("//table[@id='console-welcome' and @role='presentation' and not(@aria-label) and not(@aria-labelledby)]")->length)->toBe(1)
            ->and($xpath->query("//*[@id='navigation']/table[@role='presentation']")->length)->toBe(1)
            ->and($body)->not->toContain('<script>bad-version</script>')
            ->not->toContain('private-account')
            ->and(strpos($body, 'id="before"'))->toBeLessThan(strpos($body, 'console-welcome'))
            ->and(strpos($body, 'id="after"'))->toBeGreaterThan(strpos($body, 'console-welcome'));
    } finally {
        $kernel->shutdown();
    }
})->with('locales');
