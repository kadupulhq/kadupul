<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\LoginPage;

use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Event\LoginFormEvent;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LoginPage;
use Kadupul\Kernel;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

beforeEach(function (): void {
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

// Plugin markup is printed as given, in the legacy hook positions; what
// the page itself prints from the request stays escaped.
test('plugin markup sits around the credentials and request values are escaped', function (): void {
    $events = new EventDispatcher();
    $events->addListener(LoginFormEvent::class, static function (LoginFormEvent $event): void {
        $event->addBefore('<p id="plugin-before">before</p>');
        $event->addBefore('<p id="plugin-before-2">second</p>');
        $event->addAfter('<p id="plugin-after">after</p>');
        $event->title = 'Sign <in>';
    });

    $html = (string) page($events)->render(Request::create('/login', 'POST'), new BadCredentialsException(), '"><script>x</script>')->getContent();

    expect(ltrim($html))->toStartWith('<!DOCTYPE html>')
        ->and($html)->toContain('<title>Sign &lt;in&gt;</title>')
        ->toContain('value="&quot;&gt;&lt;script&gt;x&lt;/script&gt;"')
        ->not->toContain('<script>x');
    $order = [
        '<form id="login"',
        '<p id="plugin-before">before</p><p id="plugin-before-2">second</p>',
        'id="login_username"',
        'name="_csrf_token"',
        '<p id="plugin-after">after</p>',
        '</form>',
        'class="loginErrors"',
        '</html>',
    ];
    $offset = 0;
    foreach ($order as $needle) {
        $position = strpos($html, $needle, $offset);
        expect($position)->not->toBeFalse($needle);
        $offset = $position + strlen($needle);
    }
    expect(substr_count($html, '<p id="plugin-after">'))->toBe(1);
});

test('without plugins nothing is added around the credentials', function (): void {
    $html = (string) page(new EventDispatcher())->render(Request::create('/login'), null, '')->getContent();

    expect($html)->toMatch('~action="[^"]*"\>\s*<div class="loginTitle">~')
        ->toMatch('~name="_csrf_token" value="[^"]+">\s*</form>~')
        ->toContain(' autofocus');
});

test('multiple domains without an enabled domain offer no realm choice', function (): void {
    $activity = $this->createStub(LoginActivity::class);
    $activity->method('authMethod')->willReturn(4);
    $activity->method('loginDomains')->willReturn([]);

    $html = (string) page(new EventDispatcher(), $activity)->render(Request::create('/login'), null, '')->getContent();

    expect($html)->toContain('id="login_username"')
        ->not->toContain('name="realm"');
});

function page(EventDispatcher $events, ?LoginActivity $activity = null): LoginPage
{
    $container = test()->kernel->getContainer()->get('test.service_container');
    $twig = $container->get('twig');
    $translator = $container->get('translator');
    expect($twig)->toBeInstanceOf(Environment::class)
        ->and($translator)->toBeInstanceOf(TranslatorInterface::class);

    return new LoginPage($twig, $translator, $activity ?? test()->createStub(LoginActivity::class), $events);
}
