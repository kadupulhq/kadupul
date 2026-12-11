<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Symfony\IdentityAccess;

use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Event\LoginFormEvent;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Security\LoginPage;
use Kadupul\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class LoginPageTest extends TestCase
{
    private Kernel $kernel;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    /**
     * Plugin markup is printed as given, in the legacy hook positions; what
     * the page itself prints from the request stays escaped.
     */
    public function testPluginMarkupSitsAroundTheCredentialsAndRequestValuesAreEscaped(): void
    {
        $events = new EventDispatcher();
        $events->addListener(LoginFormEvent::class, static function (LoginFormEvent $event): void {
            $event->addBefore('<p id="plugin-before">before</p>');
            $event->addBefore('<p id="plugin-before-2">second</p>');
            $event->addAfter('<p id="plugin-after">after</p>');
            $event->title = 'Sign <in>';
        });

        $html = (string) $this->page($events)->render(Request::create('/login', 'POST'), new BadCredentialsException(), '"><script>x</script>')->getContent();

        self::assertStringStartsWith('<!DOCTYPE html>', ltrim($html));
        self::assertStringContainsString('<title>Sign &lt;in&gt;</title>', $html);
        self::assertStringContainsString('value="&quot;&gt;&lt;script&gt;x&lt;/script&gt;"', $html);
        self::assertStringNotContainsString('<script>x', $html);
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
            self::assertNotFalse($position, $needle);
            $offset = $position + strlen($needle);
        }
        self::assertSame(1, substr_count($html, '<p id="plugin-after">'));
    }

    public function testWithoutPluginsNothingIsAddedAroundTheCredentials(): void
    {
        $html = (string) $this->page(new EventDispatcher())->render(Request::create('/login'), null, '')->getContent();

        self::assertMatchesRegularExpression('~action="[^"]*"\>\s*<div class="loginTitle">~', $html);
        self::assertMatchesRegularExpression('~name="_csrf_token" value="[^"]+">\s*</form>~', $html);
        self::assertStringContainsString(' autofocus', $html);
    }

    public function testMultipleDomainsWithoutAnEnabledDomainOfferNoRealmChoice(): void
    {
        $activity = $this->createStub(LoginActivity::class);
        $activity->method('authMethod')->willReturn(4);
        $activity->method('loginDomains')->willReturn([]);

        $html = (string) $this->page(new EventDispatcher(), $activity)->render(Request::create('/login'), null, '')->getContent();

        self::assertStringContainsString('id="login_username"', $html);
        self::assertStringNotContainsString('name="realm"', $html);
    }

    private function page(EventDispatcher $events, ?LoginActivity $activity = null): LoginPage
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $twig = $container->get('twig');
        $translator = $container->get('translator');
        self::assertInstanceOf(Environment::class, $twig);
        self::assertInstanceOf(TranslatorInterface::class, $translator);

        return new LoginPage($twig, $translator, $activity ?? $this->createStub(LoginActivity::class), $events);
    }
}
