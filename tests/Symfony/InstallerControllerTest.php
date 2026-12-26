<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallerController;

use Kadupul\Platform\Application\Installer\InstallerBackend;
use Kadupul\Platform\Application\Installer\InstallerWorkflow;
use Kadupul\Platform\Infrastructure\Symfony\Controller\InstallerController;
use Kadupul\Platform\Infrastructure\Symfony\InstallerWebContext;
use Kadupul\Platform\Infrastructure\Symfony\LocaleDirection;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

use function Kadupul\Tests\isolated;

test('runtime comparison requires csrf and explicit consent before dispatch', function (): void {
    foreach ([false, true] as $csrf) {
        $backend = $this->createMock(InstallerBackend::class);
        $backend->expects($this->never())->method('compareRuntime');
        $request = Request::create('/installer', 'POST', ['action' => 'compare_runtime'], server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $response = (controller($backend, $csrf))($request);
        expect($response->getStatusCode())->toBe($csrf ? 422 : 403);
    }
});

test('runtime comparison authorizes before reading or launching', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize')->willThrowException(new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException());
    $backend->expects($this->never())->method('compareRuntime');
    $request = Request::create('/installer', 'POST', ['action' => 'compare_runtime', 'runtime_confirmed' => '1'], server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    expect((controller($backend))($request)->getStatusCode())->toBe(403);
});

test('explicit runtime comparison has no installer mutation or reservation', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $checks = [['name' => 'Shared application secret', 'ok' => true, 'status' => 'verified', 'observed' => 'Matched', 'remedy' => '', 'value' => '']];
    $backend->expects($this->once())->method('compareRuntime')->willReturn($checks);
    foreach (['inspect', 'configure', 'start', 'status', 'recover'] as $method) {
        $backend->expects($this->never())->method($method);
    }
    $request = Request::create('/installer', 'POST', ['action' => 'compare_runtime', 'runtime_confirmed' => '1'], server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    $response = (controller($backend))($request);
    expect($response->getStatusCode())->toBe(200)
        ->and(json_decode($response->getContent(), true))->toBe(['status' => 'compared', 'checks' => $checks]);
});

test('diagnostics are authorized read only and exclude deployment data', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->expects($this->once())->method('inspect')->willReturn([
        'mode' => 'upgrade', 'schema' => '1.2.38', 'target' => '1.3.0',
        'revision' => 'private-review', 'snmp' => ['private-credential'],
        'checks' => [['name' => '/private/path', 'ok' => false, 'observed' => 'private-host', 'remedy' => 'private-diagnostic']],
        'job' => ['state' => 'failed', 'progress' => 41, 'phase' => 'private-phase', 'attempt' => 3,
            'pending_collectors' => 2, 'error' => 'private-error', 'actor' => 'private-user', 'token' => 'private-token'],
    ]);
    foreach (['configure', 'start', 'recover', 'status'] as $method) {
        $backend->expects($this->never())->method($method);
    }
    $response = (controller($backend))(Request::create('/installer?view=diagnostics'));
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="installer-diagnostics.json"')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getContent())->not->toContain('private-');
    $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($data['schema'])->toBe('1.2.38')
        ->and($data['execution']['phase'])->toBe('Importing templates')
        ->and($data['execution']['error_code'])->toBe('installation_requires_attention')
        ->and($data['requirements'])->toBe([['number' => 1, 'passed' => false]]);
});

test('diagnostics deny before inspection', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize')->willThrowException(
        new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException()
    );
    $backend->expects($this->never())->method('inspect');
    $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
    (controller($backend))(Request::create('/installer?view=diagnostics'));
});

test('diagnostics failure does not expose exception text', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->method('inspect')->willThrowException(new \RuntimeException('private-database-error'));
    $response = (controller($backend))(Request::create('/installer?view=diagnostics'));
    expect($response->getStatusCode())->toBe(503)
        ->and($response->getContent())->toBe('{"error":"diagnostics_unavailable"}');
});

test('native view reauthorizes before reading configuration or locale', function (): void {
    isolated(function (): void {
        define('KADUPUL_INSTALLER_WEB', true);
        $backend = $this->createMock(InstallerBackend::class);
        $backend->expects($this->once())->method('authorize')
            ->willThrowException(new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('fixture authorization denied'));
        $context = new \Kadupul\Platform\Infrastructure\Legacy\NativeInstallerWebContext(
            new \Kadupul\Platform\Infrastructure\Legacy\NativeInstallerFunctions(),
            $backend,
        );
        $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
        $this->expectExceptionMessage('fixture authorization denied');
        $context->view();
    });
});

test('native view carries the page token that a post must return', function (): void {
    isolated(function (): void {
        define('KADUPUL_INSTALLER_WEB', true);
        $directory = sys_get_temp_dir() . '/installer-csrf-' . bin2hex(random_bytes(8));
        expect(mkdir($directory, 0700))->toBeTrue();
        try {
            session_save_path($directory);
            expect(session_start())->toBeTrue();
            $_SESSION = ['sess_user_id' => 1, 'sess_user_language' => 'de_DE'];
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $GLOBALS['config'] = ['url_path' => '/monitor/'];
            require_once dirname(__DIR__, 2) . '/include/csrf.php';
            $backend = $this->createMock(InstallerBackend::class);
            $backend->expects($this->once())->method('authorize');
            $context = new \Kadupul\Platform\Infrastructure\Legacy\NativeInstallerWebContext(
                new \Kadupul\Platform\Infrastructure\Legacy\NativeInstallerFunctions(),
                $backend,
            );

            $view = $context->view();

            expect(array_diff_key($view, ['csrf' => true]))->toBe(['action' => '/monitor/install/install.php', 'root' => '/monitor', 'locale' => 'de-DE']);
            $_POST = ['_csrf_token' => 'forged'];
            expect($context->validPost())->toBeFalse();
            $_POST = ['_csrf_token' => $view['csrf']];
            expect($context->validPost())->toBeTrue();
        } finally {
            session_destroy();
            array_map('unlink', glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    });
});

function controller(InstallerBackend $backend, bool $validPost = true): InstallerController
{
    $context = test()->createMock(InstallerWebContext::class);
    $context->method('view')->willReturn(['action' => '/monitor/install/install.php', 'root' => '/monitor',
        'csrf' => 'fixture-token', 'locale' => 'en']);
    $context->method('validPost')->willReturn($validPost);
    $translator = new Translator('en');
    $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2) . '/templates'), ['strict_variables' => true]);
    $twig->addExtension(new TranslationExtension($translator));
    $twig->addFunction(new TwigFunction('locale_direction', (new LocaleDirection())->direction(...)));
    return new InstallerController(new InstallerWorkflow($backend), $context, $twig, $translator);
}

test('status uses only the read operation and preserves failure', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->expects($this->once())->method('status')->willReturn(['state' => 'failed', 'progress' => 41]);
    $backend->expects($this->never())->method('configure');
    $backend->expects($this->never())->method('start');
    $backend->expects($this->never())->method('inspect');
    $backend->expects($this->never())->method('compareRuntime');
    $response = (controller($backend))(Request::create('/installer?view=status'));
    expect($response->getStatusCode())->toBe(200)
        ->and(json_decode($response->getContent(), true))->toBe(['state' => 'failed', 'progress' => 41])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('response subscriber preserves the installer script and base restrictions', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->method('status')->willReturn(['state' => 'not_started']);
    $request = Request::create('/installer?view=status');
    $request->attributes->set('_route', 'platform_installer');
    $response = (controller($backend))($request);
    $kernel = $this->createMock(\Symfony\Component\HttpKernel\HttpKernelInterface::class);
    $event = new \Symfony\Component\HttpKernel\Event\ResponseEvent(
        $kernel,
        $request,
        \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST,
        $response
    );
    (new \Kadupul\Platform\Infrastructure\Symfony\SecurityHeaders())->onResponse($event);
    $policy = $response->headers->get('Content-Security-Policy');
    expect($policy)->toContain("script-src 'self'")
        ->toContain("base-uri 'none'")
        ->not->toContain('unsafe-inline');
});

test('rejected csrf does not dispatch or read protected plan', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    foreach (['authorize', 'inspect', 'configure', 'start', 'status'] as $method) {
        $backend->expects($this->never())->method($method);
    }
    $request = Request::create('/installer', 'POST', ['action' => 'configure'], server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    $response = (controller($backend, false))($request);
    expect($response->getStatusCode())->toBe(403)
        ->and(json_decode($response->getContent(), true))->toBe(['error' => 'csrf_expired', 'token' => 'fixture-token']);
});

test('unavailable status returns retry guidance without publishing diagnostics', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->method('status')->willThrowException(new \RuntimeException('private database diagnostic'));
    $backend->expects($this->never())->method('start');
    $backend->expects($this->never())->method('configure');
    $response = (controller($backend))(Request::create('/installer?view=status'));
    expect($response->getStatusCode())->toBe(503)
        ->and($response->getContent())->not->toContain('private database diagnostic')
        ->and($response->getContent())->toContain('do not submit another installation');
});

dataset('malformed forms', function (): iterable {
    yield 'empty form' => [[]];
    yield 'array action' => [['action' => ['start']]];
    yield 'scalar options' => [['action' => 'configure', 'options' => 'bad', 'form_complete' => '1']];
    yield 'truncated form' => [['action' => 'configure', 'options' => ['Eula' => true]]];
    yield 'no retry acknowledgement' => [['action' => 'retry', 'revision' => str_repeat('a', 64), 'confirmed' => '1']];
});

test('malformed transport never mutates', function (array $post): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->never())->method('configure');
    $backend->expects($this->never())->method('start');
    $backend->expects($this->never())->method('inspect');
    $request = Request::create('/installer', 'POST', $post, server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    expect((controller($backend))($request)->getStatusCode())->toBe(422);
})->with('malformed forms');

test('successful save uses post redirect get and installation subdirectory', function (): void {
    $backend = $this->createMock(InstallerBackend::class);
    $backend->expects($this->once())->method('authorize');
    $backend->expects($this->once())->method('configure')->with($this->callback(
        static fn($options): bool => $options->values['AutomationMode'] === '0',
    ))->willReturn([]);
    $request = Request::create('/installer', 'POST', ['action' => 'configure', 'form_complete' => '1',
        'options' => ['Eula' => '1', 'AutomationMode' => '0']]);
    $response = (controller($backend))($request);
    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/monitor/install/install.php');
});

test('direct symfony route does not load native database configuration', function (): void {
    $kernel = new \Kadupul\Kernel('test', false);
    $response = $kernel->handle(Request::create('/installer'));
    expect($response->getStatusCode())->toBe(403);
    $kernel->shutdown();
});

test('rendered installer preserves local links and selected controls', function (): void {
    $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2) . '/templates'), ['strict_variables' => true]);
    $twig->addExtension(new TranslationExtension(new Translator('en')));
    $twig->addFunction(new TwigFunction('locale_direction', (new LocaleDirection())->direction(...)));
    $plan = [
        'mode' => 'install', 'target' => '1.2.38', 'schema' => 'new_install', 'collector' => 1,
        'job' => ['state' => 'not_started', 'phase' => 'ready', 'progress' => 0, 'error' => ''],
        'checks' => [], 'reviewed' => false, 'ready' => true,
        'profiles' => [['id' => 1, 'name' => 'First'], ['id' => 2, 'name' => 'Second']], 'profile' => 2,
        'discovery' => true, 'override' => true, 'range' => '127.0.0.1/32',
        'languages' => ['en' => 'English', 'fr' => 'French'], 'language' => 'fr',
        'themes' => ['classic', 'modern'], 'theme' => 'modern',
        'snmp' => [['name' => 'version', 'label' => 'Version', 'choices' => [1 => '1', 2 => '2'], 'value' => 2]],
        'tables' => [], 'cron' => 300, 'paths' => [],
        'templates' => [['key' => 'first', 'name' => 'First', 'selected' => true],
            ['key' => 'second', 'name' => 'Second', 'selected' => false]],
    ];
    foreach (['', '/monitor'] as $root) {
        $html = $twig->render('platform/installer.html.twig', ['plan' => $plan, 'error' => '',
            'view' => ['action' => $root . '/install/install.php', 'root' => $root, 'locale' => 'en', 'csrf' => 'fixture-token']]);
        $document = new \DOMDocument();
        expect($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();
        $xpath = new \DOMXPath($document);
        expect($xpath->evaluate('string(//a[normalize-space(.)="Check again"]/@href)'))->toBe($root . '/install/install.php');
        foreach (['profile' => '2', 'language' => 'fr', 'theme' => 'modern', 'snmp-version' => '2'] as $id => $value) {
            expect($xpath->evaluate('string(//select[@id="' . $id . '"]/option[@selected]/@value)'))->toBe($value)
                ->and($xpath->query('//select[@id="' . $id . '"]/option[@selected]')->length)->toBe(1);
        }
        expect($xpath->query('//input[@type="checkbox"][@checked]')->length)->toBe(3)
            ->and($xpath->query('//input[@name="options[Templates][second]"][@checked]')->length)->toBe(0);
    }
});
