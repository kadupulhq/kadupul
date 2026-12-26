<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LoginPagePresentation;

use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Infrastructure\Symfony\LoginPageRenderer;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Twig\Markup;

test('injected renderer needs no account or database access', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $services = $kernel->getContainer()->get('test.service_container');
        $database = $this->createMock(DatabaseConnection::class);
        $database->expects($this->never())->method('get');
        $services->set(DatabaseConnection::class, $database);
        $identity = $this->createMock(AuthenticatedAccess::class);
        $identity->expects($this->never())->method('authenticatedActor');
        $services->set(AuthenticatedAccess::class, $identity);
        $renderer = $kernel->getContainer()->get(LoginPageRenderer::class);
        expect($renderer)->toBeInstanceOf(LoginPageRenderer::class);
        $page = $renderer->begin(new Markup('fr-FR', 'UTF-8'))
            . $renderer->formStart('Connexion', 'login.php', 'csrf-token')
            . $renderer->credentials('Connectez-vous', 'Utilisateur', 'Mot de passe', new Markup('alice &amp; bob', 'UTF-8'))
            . $renderer->realms('Domaine', [['value' => '2', 'name' => new Markup('LDAP &amp; Local', 'UTF-8'), 'selected' => true]])
            . $renderer->remember('Rester connecté', true)
            . $renderer->submit('Connexion')
            . $renderer->result(new Markup('Refus &lt;reason&gt;', 'UTF-8'), 'Version <1>', 'fixture" onload="alert(1)', false)
            . $renderer->end();
        $xpath = document($page);
        expect($xpath->evaluate('string(//input[@name="login_username"]/@value)'))->toBe('alice & bob')
            ->and($xpath->evaluate('string(//form//input[@type="hidden" and @name="_csrf_token"]/@value)'))->toBe('csrf-token')
            ->and($xpath->evaluate('string(//option[@selected])'))->toBe('LDAP & Local')
            ->and($xpath->evaluate('string(//div[@class="loginErrors"])'))->toBe('Refus <reason>')
            ->and($xpath->evaluate('string(//div[@class="versionInfo"])'))->toBe('Version <1>')
            ->and($xpath->evaluate('string(//script/@nonce)'))->toBe('fixture" onload="alert(1)')
            ->and($xpath->query('//script/@onload')->length)->toBe(0)
            ->and($xpath->query('//input[@name="remember_me" and @checked]')->length)->toBe(1);
        // The checkbox sits inside the label that names it.
        expect(trim($xpath->evaluate('string(//label[@for="remember_me"][.//input[@id="remember_me"]])')))->toBe('Rester connecté')
            ->and($page)->toContain("$('#login_password').focus();");
    } finally {
        $kernel->shutdown();
    }
});

/** @return array<string, mixed> */
function render(array $scenario): array
{
    $process = proc_open(
        [PHP_BINARY, '-d', 'memory_limit=2G', '-d', 'auto_prepend_file=', dirname(__DIR__) . '/Fixtures/login-page-presentation.php', json_encode($scenario, JSON_THROW_ON_ERROR)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    expect($process)->toBeResource();
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $errors)
        ->and($errors)->toBe('');
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function document(string $html): \DOMXPath
{
    $document = new \DOMDocument();
    expect(@$document->loadHTML('<?xml encoding="UTF-8">' . $html))->toBeTrue();
    return new \DOMXPath($document);
}

dataset('pages', function (): iterable {
    yield 'local' => [[], 0, 0];
    yield 'LDAP' => [['method' => 3], 2, 0];
    yield 'LDAP remembered realm' => [['method' => 3, 'realm' => 1], 2, 0];
    yield 'domains absent' => [['method' => 4], 0, 0];
    yield 'domains' => [['method' => 4, 'domains' => [1 => ['name' => 'Local', 'selected' => false], 9 => ['name' => 'Directory', 'selected' => true]]], 2, 0];
    yield 'remember offered' => [['remember' => true], 0, 1];
    yield 'remember checked' => [['remember' => true, 'remember_checked' => true], 0, 1];
    yield 'translated native labels' => [['locale' => 'fr-FR'], 0, 0];
    yield 'native entity semantics' => [['username' => '<tag> &amp; ` &quot;'], 0, 0];
});

test('native entry retains form and csrf contract', function (array $scenario, int $realms, int $remember): void {
    $result = render($scenario);
    $xpath = document($result['page']);
    expect($xpath->query('//form[@id="login" and @name="login" and @method="post" and @action="login.php"]')->length)->toBe(1)
        ->and($xpath->evaluate('string(//input[@name="action"]/@value)'))->toBe('login')
        ->and($xpath->query('//form[@id="login"]//input[@name="_csrf_token" and @value="csrf-token"]')->length)->toBe(1)
        ->and($result['token_valid'])->toBeTrue()
        ->and($result['session']['fixture_state'])->toBe('retained')
        ->and($xpath->evaluate('string(//input[@name="login_password"]/@value)'))->toBe('')
        ->and($xpath->evaluate('string(//input[@name="login_password"]/@autocomplete)'))->toBe('current-password')
        ->and($xpath->evaluate('string(//input[@name="plugin_value"]/@value)'))->toBe('retained');
    expect($result['page'])->not->toContain('IGNORED_HOOK_RETURN')
        ->and($xpath->query('//select[@name="realm"]/option')->length)->toBe($realms)
        ->and($xpath->query('//input[@name="remember_me"]')->length)->toBe($remember)
        ->and($xpath->query('//input[@name="remember_me" and @checked]')->length)->toBe(($scenario['remember_checked'] ?? false) ? 1 : 0)
        ->and($xpath->evaluate('string(//h1)'))->toBe(($scenario['locale'] ?? '') === 'fr-FR' ? 'Connexion' : 'User Login')
        ->and($xpath->evaluate('string(//html/@lang)'))->toBe($scenario['locale'] ?? 'en-US');
    if (isset($scenario['username'])) {
        expect($xpath->evaluate('string(//input[@name="login_username"]/@value)'))->toBe('<tag> & ` "')
            ->and($xpath->query('//tag')->length)->toBe(0);
    }
    if (isset($scenario['realm'])) {
        expect($xpath->evaluate('string(//option[@selected]/@value)'))->toBe('1');
    }
    expect($result['observations']['form_open_before_hook'])->toBeTrue()
        ->and($result['observations']['bootstrap_globals_retained'])->toBeTrue()
        ->and($result['observations']['submit_before_after_hook'])->toBeTrue()
        ->and($result['page'])->toContain('var refreshIsLogout=false;')
        ->and($xpath->query('//script[@nonce and not(@src)]')->length)->toBe(2);
})->with('pages');

test('hooks observe and change the same rendering stages', function (): void {
    $result = render(['method' => 3, 'mutate' => true]);
    $xpath = document($result['page']);
    expect($result['hooks'])->toBe(['custom_login', 'login_title', 'login_before', 'login_realms', 'login_after'])
        ->and($result['observations']['credentials_before_realms'])->toBeTrue()
        ->and($xpath->evaluate('string(//input[@name="login_username"]/@value)'))->toBe('before <tag> & `')
        ->and($xpath->evaluate('string(//div[@class="loginErrors"])'))->toBe('after <script>not markup</script> & `')
        ->and($xpath->query('//div[@class="loginErrors"]/script')->length)->toBe(0)
        ->and($xpath->evaluate('string(//div[@class="versionInfo"])'))->toBe('Version hook-version | 2004-2026')
        ->and($xpath->evaluate('string(//option[@value="7"])'))->toBe('Same & <label>')
        ->and($xpath->evaluate('string(//option[@selected]/@value)'))->toBe('7');
    expect($result['page'])->toContain("$('#login_username').focus();")
        ->not->toContain("$('#login_password').focus();");
});

test('reskin owns the response', function (): void {
    $result = render(['reskin' => true]);
    expect($result['hooks'])->toBe(['custom_login'])
        ->and($result['page'])->toBe('<div id="custom-login">Plugin login</div>')
        ->and($result['token_valid'])->toBeFalse();
});

dataset('stopped hooks', function (): iterable {
    yield ['login_before', false];
    yield ['login_after', true];
});

test('a plugin can stop after previously rendered output', function (string $hook, bool $credentialsRendered): void {
    $result = render(['stop' => $hook]);
    expect($result['page'])->toContain("<form id='login'")
        ->and(str_contains($result['page'], "id='login_username'"))->toBe($credentialsRendered)
        ->and($result['page'])->not->toContain('var refreshIsLogout=')
        ->and($result['hooks'][array_key_last($result['hooks'])])->toBe($hook);
})->with('stopped hooks');
