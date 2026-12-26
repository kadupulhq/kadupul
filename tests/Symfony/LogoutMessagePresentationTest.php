<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Tests\LogoutMessagePresentation;

use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Infrastructure\Symfony\LegacyLogoutPage;
use Kadupul\Platform\Infrastructure\Symfony\NativeLogoutPage;
use Symfony\Component\HttpFoundation\Request;

test('nested native buffers are collected without flushing the caller', function (): void {
    $level = ob_get_level();
    ob_start();
    echo 'head';
    ob_start(static fn(string $text): string => strtoupper($text));
    echo 'plugin';
    expect(LegacyLogoutPage::finishCapture($level))->toBe('headPLUGIN')
        ->and(ob_get_level())->toBe($level);
});

test('closed native capture is rejected', function (): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Logout extension closed its output boundary.');
    LegacyLogoutPage::finishCapture(ob_get_level());
});

test('logout confirmation target uses configured application path', function (): void {
    $request = Request::create('/monitoring/logout.php', 'GET', [], [], [], ['HTTP_HOST' => 'attacker.example']);

    expect(LegacyLogoutPage::confirmationTarget('/monitoring/'))->toBe('/monitoring/logout.php')
        ->and($request->getHost())->toBe('attacker.example');
});

dataset('methods', function (): iterable {
    yield ['GET'];
    yield ['HEAD'];
    yield ['POST'];
});

test('native handoff retains output and policy without restoring identity', function (string $method): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $database = $this->createMock(DatabaseConnection::class);
        $database->expects($this->never())->method('get');
        $container->set(DatabaseConnection::class, $database);
        $access = $this->createMock(AuthenticatedAccess::class);
        $access->expects($this->never())->method('authenticatedActor');
        $container->set(AuthenticatedAccess::class, $access);
        $page = new NativeLogoutPage(
            '<title>Déconnexion</title><link rel="stylesheet" href="/monitoring/include/themes/modern/main.css">',
            '<script nonce="fixture-nonce">window.nativeFooter=true;</script>',
            'Session terminée <script>not markup</script>',
            'Fermez le navigateur ou <a href="index.php">Connexion</a>',
            'Déconnexion automatique',
            'Version <not-markup>',
            '2004-2026',
            'fixture-nonce" onload="alert(1)',
            ['Content-Security-Policy' => "default-src 'self'; script-src 'nonce-fixture-nonce'"],
        );
        $original = Request::create('/monitoring/logout.php?action=timeout', $method, [], ['Cacti' => str_repeat('a', 26), 'cacti_remembers' => 'untrusted'], [], [
            'SCRIPT_NAME' => '/monitoring/logout.php', 'PHP_SELF' => '/monitoring/logout.php',
            'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/logout.php',
        ]);
        $request = LegacyLogoutPage::request($original, dirname(__DIR__, 2), $page);
        expect($request->getBaseUrl())->toBe('/monitoring/app.php')
            ->and($request->getPathInfo())->toBe('/logout/message');
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe(200)
            ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($response->headers->get('Content-Security-Policy'))->toBe($page->policies['Content-Security-Policy'])
            ->and($request->hasSession())->toBeFalse()
            ->and($response->headers->getCookies())->toBe([]);
        if ($method === 'HEAD') {
            expect($response->getContent())->toBe('');
            return;
        }
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>' . $response->getContent());
        $xpath = new \DOMXPath($document);
        expect($document->documentElement->getAttribute('lang'))->toBe('en-US')
            ->and($document->documentElement->hasAttribute('dir'))->toBeFalse()
            ->and($xpath->evaluate('string(//h1)'))->toBe('Déconnexion automatique')
            ->and($xpath->evaluate('string(//div[@class="logoutTitle"]/p[1])'))->toBe($page->message)
            ->and($xpath->evaluate('string(//div[@class="versionInfo"])'))->toBe('Version <not-markup> | 2004-2026')
            ->and($xpath->query('//a[@href="index.php" and .="Connexion"]')->length)->toBe(1)
            ->and($xpath->query('//link[@href="/monitoring/include/themes/modern/main.css"]')->length)->toBe(1)
            ->and($xpath->query('//script[@nonce="fixture-nonce"]')->length)->toBe(1);
        expect($xpath->evaluate('string(//script[@type="text/javascript"]/@nonce)'))->toBe('fixture-nonce" onload="alert(1)')
            ->and($xpath->query('//script[@type="text/javascript"]/@onload')->length)->toBe(0)
            ->and($xpath->query('//div[@class="logoutTitle"]//script')->length)->toBe(0);
    } finally {
        $kernel->shutdown();
    }
})->with('methods');

test('page language and direction follow the native locale', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $twig = $kernel->getContainer()->get('test.service_container')->get('twig');
        foreach (['he-IL' => 'rtl', 'fr-FR' => null, 'x" onload="alert(1)' => null] as $locale => $direction) {
            $page = new NativeLogoutPage('', '', '', '', '', '', '', 'nonce', [], null, $locale);
            $document = new \DOMDocument();
            @$document->loadHTML($twig->render('platform/logout_message.html.twig', ['page' => $page]));
            $root = $document->documentElement;
            expect($root->getAttribute('lang'))->toBe($locale)
                ->and($root->getAttribute('dir'))->toBe($direction ?? '')
                ->and($root->hasAttribute('onload'))->toBeFalse();
        }
    } finally {
        $kernel->shutdown();
    }
});

test('direct requests cannot supply the native handoff', function (): void {
    $kernel = new Kernel('test', true);
    try {
        foreach (['GET', 'HEAD', 'POST'] as $method) {
            $request = Request::create('/logout/message', $method, [NativeLogoutPage::class => ['message' => 'forged']], [], [], ['HTTP_X_NATIVE_LOGOUT_PAGE' => 'forged']);
            $response = $kernel->handle($request);
            expect($response->getStatusCode())->toBe($method === 'POST' ? 405 : 404);
            if ($method !== 'POST') {
                expect($response->getContent())->toBe('');
            }
        }
    } finally {
        $kernel->shutdown();
    }
});
