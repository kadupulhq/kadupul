<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AboutPresentation;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\ProductVersion;
use Kadupul\Platform\Application\ReadModel\ProductRelease;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

test('anonymous requests never read version', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $access = $this->createMock(AuthenticatedAccess::class);
        $access->method('authenticatedActor')->willReturn(null);
        $container->set(AuthenticatedAccess::class, $access);
        $version = $this->createMock(ProductVersion::class);
        $version->expects($this->never())->method('release');
        $container->set(ProductVersion::class, $version);
        foreach (['/about', '/about/legacy'] as $path) {
            $response = $kernel->handle(Request::create($path . '?_locale[]=fr&version[]=x'));
            expect($response->getStatusCode())->toBe(401)
                ->and($response->headers->get('Cache-Control'))->toContain('no-store')
                ->and($response->getContent())->not->toContain('Version');
        }
    } finally {
        $kernel->shutdown();
    }
});

test('escaped version full license and french locale without actor disclosure', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['forced_locale' => 'fr-FR']);
        $container->set(LegacyConfiguration::class, $configuration);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $access = $this->createMock(AuthenticatedAccess::class);
        $access->method('authenticatedActor')->willReturn(new Actor(7, 'private-username'));
        $container->set(AuthenticatedAccess::class, $access);
        $version = $this->createMock(ProductVersion::class);
        $version->method('release')->willReturn(new ProductRelease('<script>version</script>', '<beta>'));
        $container->set(ProductVersion::class, $version);
        $response = $kernel->handle(Request::create('/about?_locale=en', 'GET', [], ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'")
            ->and($response->headers->has('Content-Security-Policy-Report-Only'))->toBeFalse();
        $body = $response->getContent();
        foreach (['<html lang="fr">', 'À propos de Kadupul', 'Version &lt;script&gt;version&lt;/script&gt;', '- Bêta &lt;beta&gt;', 'version 2', 'toute version ultérieure', 'SANS AUCUNE GARANTIE', 'QUALITÉ MARCHANDE', 'ADÉQUATION À UN USAGE PARTICULIER', 'https://github.com/kadupulhq/kadupul'] as $text) {
            expect($body)->toContain($text);
        }
        expect($body)->not->toContain('private-username')
            ->not->toContain('<script>');
        $response = $kernel->handle(Request::create('/about'));
        expect($response->getContent())->toContain('WITHOUT ANY WARRANTY')
            ->and($response->getContent())->toContain('either version 2 of the License, or (at your option) any later version.');
        $response = $kernel->handle(Request::create('/about/legacy'));
        expect($response->getStatusCode())->toBe(302)
            ->and($response->headers->get('Location'))->toBe('/about')
            ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'")
            ->and($response->headers->has('Content-Security-Policy-Report-Only'))->toBeFalse()
            ->and($kernel->handle(Request::create('/about/legacy', 'POST'))->getStatusCode())->toBe(405)
            ->and($kernel->handle(Request::create('/about', 'POST'))->getStatusCode())->toBe(405);
    } finally {
        $kernel->shutdown();
    }
});
