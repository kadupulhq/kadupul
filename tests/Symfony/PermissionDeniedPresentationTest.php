<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PermissionDeniedPresentation;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\PermissionDeniedContent;
use Kadupul\Platform\Application\ReadModel\PermissionDenied;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\ConsoleUpgradeRequired;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\ConsoleLoginLocation;
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const POLICY = "default-src 'self'; script-src 'self' 'nonce-nnnnnnnnnnnnnnnnnnnnnnnn'";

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

/** @param \Closure(Actor): PermissionDenied|null $content null means it must never be read */
function handle(?Actor $actor, ?\Closure $content, Request $request, string $locale = 'en-US'): Response
{
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        test()->configurationDirectory = sys_get_temp_dir() . '/permission-denied-' . bin2hex(random_bytes(8));
        mkdir(test()->configurationDirectory . '/include', 0700, true);
        file_put_contents(test()->configurationDirectory . '/include/config.php', '<?php $url_path = "/kadupul/";');
        $container->set(ConsoleLoginLocation::class, new ConsoleLoginLocation(new InstallationConfiguration(test()->configurationDirectory)));
        $configuration = test()->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['url_path' => '/kadupul/', 'forced_locale' => $locale]);
        $container->set(LegacyConfiguration::class, $configuration);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $database = test()->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $access = test()->createStub(AuthenticatedAccess::class);
        $access->method('authenticatedActor')->willReturn($actor);
        $container->set(AuthenticatedAccess::class, $access);
        $port = test()->createMock(PermissionDeniedContent::class);
        if ($content === null) {
            $port->expects(test()->never())->method('forActor');
        } else {
            $port->method('forActor')->willReturnCallback($content);
        }
        $container->set(PermissionDeniedContent::class, $port);

        return $kernel->handle($request);
    } finally {
        $kernel->shutdown();
    }
}

function page(?string $returnTo): \Closure
{
    return static fn(Actor $actor): PermissionDenied => new PermissionDenied($returnTo, false, '<script>1.3.0</script>', '(c) 2004-2026 - The Cacti Group', null, ['Content-Security-Policy' => POLICY]);
}

function xpath(Response $response): \DOMXPath
{
    $document = new \DOMDocument();
    expect($document->loadHTML((string) $response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();

    return new \DOMXPath($document);
}

test('anonymous requests go to the installation login without running extensions', function (): void {
    $response = handle(null, null, Request::create('/permission-denied', 'GET', [], [], [], ['HTTP_REFERER' => 'https://foreign.invalid/']));
    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe('/kadupul/login.php')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('validated referer becomes the return link below the installation', function (): void {
    $response = handle(new Actor(7, 'viewer'), page('/kadupul/host.php?id=3&action=edit'), Request::create('/permission-denied', 'GET', [], ['Cacti' => 'fixture']));
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    // Core page: Symfony's strict policy, not the native one passed for extensions.
    expect($response->headers->get('Content-Security-Policy'))->not->toContain('nonce-');
    $xpath = xpath($response);
    expect($xpath->evaluate('string(//title)'))->toBe('Permission Denied')
        ->and($xpath->query('//body[@class="logoutBody"]//h1[@class="loginHeading" and .="Permission Denied"]')->length)->toBe(1)
        ->and($xpath->query('//a[@href="/kadupul/host.php?id=3&action=edit" and .="Return"]')->length)->toBe(1)
        ->and($xpath->query('//a[contains(@class, "returnTo")]')->length)->toBe(0)
        ->and($xpath->query('//a[@href="/kadupul/logout.php" and .="Login Again"]')->length)->toBe(1);
    $scripts = $xpath->query('//script[@src and not(@nonce)]');
    expect($scripts->length)->toBe(1);
    // The module npm run build emits, or its AssetMapper copy when public/assets is compiled, as CI does.
    expect($scripts->item(0)->getAttribute('src'))->toMatch('~\A/kadupul/(?:include/js/app/permission-denied\.js\?[0-9a-f]{32}|public/assets/include/js/app/permission-denied-[A-Za-z0-9_-]+\.js)\z~')
        ->and($xpath->query('//script[not(@src)]')->length)->toBe(0)
        ->and($xpath->evaluate('string(//div[@class="versionInfo"])'))->toBe('Version <script>1.3.0</script> | (c) 2004-2026 - The Cacti Group')
        ->and((string) $response->getContent())->not->toContain('<script>1.3.0');
    foreach (['You are not permitted to access this section of Kadupul.', 'If you feel that this is an error, please contact your Kadupul Administrator.'] as $text) {
        expect($xpath->query('//div[@class="logoutTitle"]/p[.="' . $text . '"]')->length)->toBe(1);
    }
});

test('refused referer falls back to the console below the installation', function (): void {
    // validate_redirect_url() answers its relative default for a foreign or malformed Referer.
    $xpath = xpath(handle(new Actor(7, 'viewer'), page('index.php'), Request::create('/permission-denied')));
    expect($xpath->query('//a[@href="/kadupul/index.php" and .="Return"]')->length)->toBe(1);
});

test('without a referer return steps back in history', function (): void {
    $xpath = xpath(handle(new Actor(7, 'viewer'), page(null), Request::create('/permission-denied')));
    expect($xpath->query('//a[@class="returnTo" and @href="#" and .="Return"]')->length)->toBe(1)
        ->and($xpath->query('//a[@href="/kadupul/logout.php"]')->length)->toBe(1);
});

test('return location is escaped for the attribute', function (): void {
    $response = handle(new Actor(7, 'viewer'), page('/kadupul/graph_view.php?a=1&b="x" onclick=y'), Request::create('/permission-denied'));
    expect((string) $response->getContent())->toContain('href="/kadupul/graph_view.php?a=1&amp;b=&quot;x&quot; onclick=y"')
        ->and(xpath($response)->query('//a[@onclick]')->length)->toBe(0);
});

test('french uses the existing gettext translations', function (): void {
    $xpath = xpath(handle(new Actor(7, 'viewer'), page(null), Request::create('/permission-denied', 'GET', [], ['Cacti' => 'fixture']), 'fr-FR'));
    expect($xpath->evaluate('string(/html/@lang)'))->toBe('fr')
        ->and($xpath->evaluate('string(//h1)'))->toBe('Permission refusée')
        ->and($xpath->query('//a[.="Retour"]')->length)->toBe(1)
        ->and($xpath->query('//a[.="Se connecter de nouveau"]')->length)->toBe(1)
        ->and($xpath->query('//p[.="Vous n\'êtes pas autorisé à accéder à cette section de Kadupul."]')->length)->toBe(1);
});

test('custom denied reskin replaces the page and keeps its native policy', function (): void {
    $html = '<!DOCTYPE html><title>Custom</title><script nonce="nnnnnnnnnnnnnnnnnnnnnnnn">custom()</script>';
    $content = static fn(Actor $actor): PermissionDenied => new PermissionDenied(null, true, '1.3.0', '(c)', $html, ['Content-Security-Policy' => POLICY]);
    $response = handle(new Actor(7, 'viewer'), $content, Request::create('/permission-denied', 'GET', [], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']));
    // A reskin wins over the AJAX text, as the hook ran first natively.
    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe($html)
        ->and($response->headers->get('Content-Security-Policy'))->toBe(POLICY)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('ajax requests receive the native text and status', function (): void {
    $content = static fn(Actor $actor): PermissionDenied => new PermissionDenied('/kadupul/host.php', true, '1.3.0', '(c)');
    $response = handle(new Actor(7, 'viewer'), $content, Request::create('/permission-denied', 'GET', [], [], [], ['HTTP_X_REQUESTED_WITH' => 'xmlhttprequest']));
    expect($response->getStatusCode())->toBe(401)
        ->and((string) $response)->toContain('401 Permission Denied')
        ->and($response->getContent())->toBe('You are not permitted to access this section of Kadupul.  If you feel that this is an error, please contact your Kadupul Administrator.')
        ->and((string) $response->getContent())->not->toContain('<');
});

test('schema mismatch keeps the native installer redirect', function (): void {
    $content = static fn(Actor $actor): PermissionDenied => throw new ConsoleUpgradeRequired('/kadupul/install/');
    $response = handle(new Actor(7, 'viewer'), $content, Request::create('/permission-denied'));
    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe('/kadupul/install/');
});

test('worker failure is unavailable without diagnostics', function (): void {
    $content = static fn(Actor $actor): PermissionDenied => throw new \RuntimeException('secret worker detail');
    $response = handle(new Actor(7, 'viewer'), $content, Request::create('/permission-denied'));
    expect($response->getStatusCode())->toBe(503)
        ->and((string) $response->getContent())->not->toContain('secret');
});

test('compatibility entry renders in place for a subdirectory install', function (): void {
    $original = Request::create('http://example.test/kadupul/permission_denied.php', 'GET', [], [], [], [
        'SCRIPT_NAME' => '/kadupul/permission_denied.php', 'SCRIPT_FILENAME' => '/srv/kadupul/permission_denied.php',
        'HTTP_REFERER' => 'http://example.test/kadupul/graph_view.php',
    ]);
    $request = LegacyPageForwarder::request($original, '/srv/kadupul', '/permission-denied');
    expect($request->getPathInfo())->toBe('/permission-denied')
        ->and($request->headers->get('Referer'))->toBe('http://example.test/kadupul/graph_view.php');
    $response = handle(new Actor(7, 'viewer'), page('/kadupul/graph_view.php'), $request);
    expect($response->getStatusCode())->toBe(200)
        ->and(xpath($response)->query('//a[@href="/kadupul/graph_view.php"]')->length)->toBe(1);
});
