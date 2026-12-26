<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AccountProfileRoutes;

use Kadupul\IdentityAccess\Application\Port\AccountProfileGateway;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Domain\AccountProfileRejected;
use Kadupul\IdentityAccess\Domain\AccountProfileState;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Controller\AccountProfileController;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->actor = null;
    $this->hasRealm20 = true;
    $this->logoutResult = true;
    $this->preferredLocale = null;
    $this->urlPath = '/';
    $this->saves = [];
    $this->resets = [];
    $this->resetAlls = [];
    $this->updates = [];
    $this->logouts = 0;
    $this->readFailure = null;
    $this->refusal = null;
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    // Non-console viewer user (no Realm 8!) with Realm 20 UpdateProfile.
    $this->actor = new Actor(19, 'viewer_alice');

    $auth = $this->createStub(AuthenticatedAccess::class);
    $auth->method('authenticatedActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(AuthenticatedAccess::class, $auth);

    $console = new class implements AuthenticatedSession, ConsoleAccess {
        public function consoleActor(): ?Actor
        {
            return null;
        }

        public function canManageDevices(Actor $actor): bool
        {
            return false;
        }
    };
    $container->set(ConsoleAccess::class, $console);

    $realms = $this->createMock(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturnCallback(fn(int $actorId, int $realm): bool => $actorId === 19 && $realm === 20 && $this->hasRealm20);
    $container->set(RealmAccessChecker::class, $realms);

    $gateway = $this->createMock(AccountProfileGateway::class);
    $gateway->method('find')->willReturnCallback(function (int $actorId, string $tab): AccountProfileState {
        if ($this->readFailure !== null) {
            throw $this->readFailure;
        }

        return AccountProfileState::fromArray([
            'user_id' => $actorId,
            'username' => 'viewer_alice',
            'full_name' => 'Alice <Operator>',
            'email_address' => 'alice@example.test',
            'current_tab' => $tab,
            'tabs' => ['general' => 'General', 'notify' => 'Notifications <b> &amp;'],
            'can_edit_graph_settings' => true,
            'can_logout_everywhere' => true,
            'is_local_account' => true,
            'sections' => [
                [
                    'key' => 'general',
                    'title' => 'General',
                    'fields' => [
                        [
                            'name' => 'selected_theme',
                            'label' => 'Theme',
                            'description' => 'Select visual theme.',
                            'kind' => 'select',
                            'value' => 'modern',
                            'default' => 'modern',
                            'user_set' => true,
                            'max_length' => 32,
                            'choices' => ['modern' => 'Modern', 'classic' => 'Classic'],
                            'items' => [],
                        ],
                        [
                            'name' => 'enable_hscroll',
                            'label' => 'Horizontal Scroll',
                            'description' => '',
                            'kind' => 'checkbox',
                            'value' => 'on',
                            'default' => '',
                            'user_set' => false,
                            'max_length' => 10,
                            'choices' => [],
                            'items' => [],
                        ],
                    ],
                ],
            ],
            'plugin_html' => $tab === 'notify' ? '<div class="plugin-tab">Plugin Settings</div>' : null,
            'plugin_csrf_token' => $tab === 'notify' ? 'worker-minted-page-csrf-token' : null,
        ]);
    });
    $gateway->method('verifyPageToken')->willReturnCallback(static fn(string $token, bool $https): bool => $https && hash_equals('worker-minted-page-csrf-token', $token));
    $gateway->method('save')->willReturnCallback(function (int $actorId, string $tab, string $fullName, string $email, array $settings): void {
        refuse();
        if ($email === 'bad-email') {
            throw new AccountProfileRejected('Enter a valid Email Address.', 'email_address');
        }
        $this->saves[] = [$actorId, $tab, $fullName, $email, $settings];
    });
    $gateway->method('resetSetting')->willReturnCallback(function (int $actorId, string $tab, string $name): void {
        refuse();
        $this->resets[] = [$actorId, $tab, $name];
    });
    $gateway->method('resetAll')->willReturnCallback(function (int $actorId, string $tab): void {
        refuse();
        $this->resetAlls[] = [$actorId, $tab];
    });
    $gateway->method('updateSetting')->willReturnCallback(function (int $actorId, string $tab, string $name, string $value): void {
        refuse();
        $this->updates[] = [$actorId, $tab, $name, $value];
    });
    $gateway->method('logoutEverywhere')->willReturnCallback(function (): bool {
        ++$this->logouts;

        return $this->logoutResult;
    });
    $container->set(AccountProfileGateway::class, $gateway);

    $localePdo = new \PDO('sqlite::memory:');
    $localePdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $localePdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
    $localePdo->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT)');
    $localePdo->exec("INSERT INTO settings VALUES ('i18n_language_support', '1'), ('i18n_default_language', 'en-US')");
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($localePdo);
    $container->set(DatabaseConnection::class, $database);

    $localePref = $this->createStub(LocalePreference::class);
    $localePref->method('preferredLocale')->willReturnCallback(fn(): ?string => $this->preferredLocale);
    $container->set(LocalePreference::class, $localePref);

    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => 1, 'url_path' => $this->urlPath]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('requires non guest account and realm twenty without requiring console realm eight', function (): void {
    $this->actor = null;
    expect(request('GET', '/account/profile')->getStatusCode())->toBe(401);

    $this->actor = new Actor(19, 'viewer_alice');
    $this->hasRealm20 = false;
    expect(request('GET', '/account/profile')->getStatusCode())->toBe(403);

    $this->hasRealm20 = true;
    expect(request('GET', '/account/profile?saved[]=1')->getStatusCode())->toBe(400)
        ->and(request('GET', '/account/profile?reset[]=1')->getStatusCode())->toBe(400);
    $ok = request('GET', '/account/profile');
    expect($ok->getStatusCode())->toBe(200)
        ->and((string) $ok->getContent())->toContain('Alice &lt;Operator&gt;')
        ->and((string) $ok->getContent())->toContain('/account/two-factor');
});

test('save validation per setting reset clear all and logout everywhere', function (): void {
    $get = request('GET', '/account/profile');
    expect($get->getStatusCode())->toBe(200);
    $html = (string) $get->getContent();
    $editToken = extractHiddenToken($html, '/account/profile?tab=general');
    expect($html)->toContain('<p id="private-data-cleared" class="messageBox" hidden><output>Your Private Data has been cleared.</output></p>');
    foreach (['saved=1' => 'Profile settings saved.', 'reset=1' => 'User settings reset to default values.'] as $done => $message) {
        expect((string) request('GET', '/account/profile?' . $done)->getContent())->toContain('<div class="messageBox"><output>' . $message . '</output></div>');
    }

    // Missing/invalid CSRF token is rejected with 422.
    $badCsrf = request('POST', '/account/profile', [
        '_token' => 'bad',
        'full_name' => 'Alice Updated',
        'email_address' => 'alice@example.test',
    ]);
    expect($badCsrf->getStatusCode())->toBe(422);

    // Validation failure returns 422.
    $badEmail = request('POST', '/account/profile', [
        '_token' => $editToken,
        'full_name' => 'Alice Updated',
        'email_address' => 'bad-email',
    ]);
    expect($badEmail->getStatusCode())->toBe(422)
        ->and((string) $badEmail->getContent())->toContain('Enter a valid Email Address.');

    // Valid save redirects 303 and strips auth_credential_generation if injected.
    $saved = request('POST', '/account/profile', [
        '_token' => $editToken,
        'full_name' => 'Alice Updated',
        'email_address' => 'alice.new@example.test',
        'settings' => [
            'selected_theme' => 'classic',
            'auth_credential_generation' => 'forged',
        ],
    ]);
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/account/profile?tab=general&saved=1')
        ->and($this->saves)->toBe([[19, 'general', 'Alice Updated', 'alice.new@example.test', ['selected_theme' => 'classic']]]);

    // Per-setting reset and full tab reset.
    $resetToken = extractHiddenToken($html, '/account/profile/reset');
    expect(request('POST', '/account/profile/reset', ['_token' => 'bad', 'tab' => 'general'])->getStatusCode())->toBe(403);

    $singleReset = request('POST', '/account/profile/reset', [
        '_token' => $resetToken,
        'tab' => 'general',
        'setting_name' => 'selected_theme',
    ]);
    expect($singleReset->getStatusCode())->toBe(303)
        ->and($this->resets)->toBe([[19, 'general', 'selected_theme']]);

    $allReset = request('POST', '/account/profile/reset', [
        '_token' => $resetToken,
        'tab' => 'general',
    ]);
    expect($allReset->getStatusCode())->toBe(303)
        ->and($this->resetAlls)->toBe([[19, 'general']]);

    // Logout everywhere: 503 when revocation fails, 303 to /login when it succeeds.
    $logoutToken = extractHiddenToken($html, '/account/profile/logout-everywhere');
    expect(request('POST', '/account/profile/logout-everywhere', ['_token' => 'bad'])->getStatusCode())->toBe(403);

    $this->logoutResult = false;
    expect(request('POST', '/account/profile/logout-everywhere', ['_token' => $logoutToken])->getStatusCode())->toBe(503);

    $this->logoutResult = true;
    $loggedOut = request('POST', '/account/profile/logout-everywhere', ['_token' => $logoutToken]);
    expect($loggedOut->getStatusCode())->toBe(303)
        ->and($loggedOut->headers->get('Location'))->toBe('/login');
});

test('legacy redirects ajax update data compatibility plugin tabs and french locale', function (): void {
    $redirect = request('GET', '/account/profile/legacy?action=edit&tab=notify');
    expect($redirect->getStatusCode())->toBe(302)
        ->and($redirect->headers->get('Location'))->toBe('/account/profile?tab=notify');

    // Legacy layout.js AJAX update_data validates the session-bound page CSRF token without starting a native PHP session in the kernel.
    expect(session_status())->toBe(PHP_SESSION_NONE);
    $pluginTab = request('GET', '/account/profile?tab=notify');
    expect($pluginTab->getStatusCode())->toBe(200)
        ->and(session_status())->toBe(PHP_SESSION_NONE)
        ->and($pluginTab->headers->getCookies())->toBe([]);
    $pluginHtml = (string) $pluginTab->getContent();
    $page = new \DOMDocument();
    @$page->loadHTML($pluginHtml);
    $frame = $page->getElementById('profile-plugin-tab');
    expect($frame)->toBeInstanceOf(\DOMElement::class)
        ->and($frame->getAttribute('title'))->toBe('Notifications <b> &amp;')
        ->and((new \DOMXPath($page))->query('//div[@class="plugin-tab"]')->length)->toBe(0, 'The markup belongs to the frame only.')
        ->and($frame->getAttribute('srcdoc'))->toContain('<body><div class="plugin-tab">Plugin Settings</div></body>');
    $tab = new \DOMDocument();
    @$tab->loadHTML($frame->getAttribute('srcdoc'));
    $inTab = new \DOMXPath($tab);
    expect($inTab->evaluate('string(//head/title)'))->toBe('Notifications <b> &amp;')
        ->and($inTab->evaluate('string(//head/base/@href)'))->toBe('/')
        ->and($inTab->evaluate('string(//head/base/@target)'))->toBe('_top');
    // Compiled assets carry a digest in the file name.
    expect($inTab->evaluate('string(//head/script/@src)'))->toMatch('~/include/csrf(?:-[\w-]+)?\.js(?:\?|\z)~')
        ->and($inTab->evaluate('string(//head/link[@rel="stylesheet"]/@href)'))->toMatch('~/include/themes/[a-z-]+/main(?:-[\w-]+)?\.css(?:\?|\z)~');
    $pageToken = $inTab->evaluate('string(//head/meta[@name="csrf-token"]/@content)');
    expect($pageToken)->toBe('worker-minted-page-csrf-token');

    expect(request('POST', '/account/profile/legacy?tab=general&action=update_data', [
        'name' => 'enable_hscroll',
        'value' => 'on',
    ])->getStatusCode())->toBe(403)
        ->and(session_status())->toBe(PHP_SESSION_NONE);

    $ajaxOk = request(
        'POST',
        '/account/profile/legacy?tab=general&action=update_data',
        ['name' => 'enable_hscroll', 'value' => 'on'],
        [],
        ['HTTP_X_CSRF_TOKEN' => $pageToken],
    );
    expect($ajaxOk->getStatusCode())->toBe(204)
        ->and(session_status())->toBe(PHP_SESSION_NONE)
        ->and($ajaxOk->headers->getCookies())->toBe([])
        ->and($this->updates)->toBe([[19, 'general', 'enable_hscroll', 'on']]);

    $this->preferredLocale = 'fr-FR';
    $fr = request('GET', '/account/profile', [], ['Cacti' => 'test-session-cookie-value-123456']);
    expect($fr->getStatusCode())->toBe(200)
        ->and((string) $fr->getContent())->toContain('Modifier le profil');
});

test('without the session firewall only registered pages are linked', function (): void {
    $this->urlPath = '/monitoring/';
    $this->kernel->getContainer()->get('test.service_container')->set(AccountProfileController::class, new AccountProfileController(false));

    $html = (string) request('GET', '/account/profile')->getContent();
    expect($html)->not->toContain('two-factor');
    $loggedOut = request('POST', '/account/profile/logout-everywhere', [
        '_token' => extractHiddenToken($html, '/account/profile/logout-everywhere'),
    ]);
    expect($loggedOut->getStatusCode())->toBe(303)
        ->and($loggedOut->headers->get('Location'))->toBe('/monitoring/login.php');
});

dataset('changes', function (): iterable {
    yield 'save' => ['POST', '/account/profile', ['full_name' => 'Alice', 'email_address' => '', 'settings' => ['selected_theme' => 'classic']], 422, '/account/profile?tab=general'];
    yield 'reset one' => ['POST', '/account/profile/reset', ['tab' => 'general', 'setting_name' => 'selected_theme'], 403, '/account/profile/reset'];
    yield 'reset all' => ['POST', '/account/profile/reset', ['tab' => 'general'], 403, '/account/profile/reset'];
    yield 'logout everywhere' => ['POST', '/account/profile/logout-everywhere', [], 403, '/account/profile/logout-everywhere'];
});

test('a change needs the account its realm and a form of this site', function (string $method, string $uri, array $fields, int $refused, string $form): void {
    $token = extractHiddenToken((string) request('GET', '/account/profile')->getContent(), $form);
    expect(request($method, $uri, $fields)->getStatusCode())->toBe($refused, 'missing token')
        ->and(request($method, $uri, ['_token' => [$token]] + $fields)->getStatusCode())->toBe($refused, 'array token');
    $foreign = ['HTTP_ORIGIN' => 'https://other.example.test', 'HTTP_SEC_FETCH_SITE' => 'cross-site'];
    expect(request($method, $uri, ['_token' => $token] + $fields, [], $foreign)->getStatusCode())->toBe($refused, 'form of another site');

    $this->hasRealm20 = false;
    expect(request($method, $uri, ['_token' => $token] + $fields)->getStatusCode())->toBe(403, 'realm revoked');
    $this->hasRealm20 = true;
    $this->actor = null;
    expect(request($method, $uri, ['_token' => $token] + $fields)->getStatusCode())->toBe(401, 'signed out');
    assertNothingWritten();
})->with('changes');

// The old address is refused in the same way, before its action or its page token is read.
test('the old address needs the account and its realm', function (): void {
    $change = ['/account/profile/legacy?tab=general&action=update_data', ['name' => 'enable_hscroll', 'value' => 'on'], [], ['HTTP_X_CSRF_TOKEN' => 'worker-minted-page-csrf-token']];
    $this->hasRealm20 = false;
    expect(request('GET', '/account/profile/legacy')->getStatusCode())->toBe(403)
        ->and(request('POST', ...$change)->getStatusCode())->toBe(403);
    $this->hasRealm20 = true;
    $this->actor = null;
    expect(request('GET', '/account/profile/legacy')->getStatusCode())->toBe(401)
        ->and(request('POST', ...$change)->getStatusCode())->toBe(401);
    assertNothingWritten();
});

dataset('malformed requests', function (): iterable {
    foreach (['array' => 'tab[]=general', 'character' => 'tab=a-b', 'length' => 'tab=' . str_repeat('a', 41)] as $case => $tab) {
        yield 'page tab ' . $case => ['GET', '/account/profile?' . $tab, [], 400, 'Invalid profile tab.'];
        yield 'old page tab ' . $case => ['GET', '/account/profile/legacy?' . $tab, [], 400, 'Invalid profile tab.'];
    }
    foreach ([
        'name' => ['full_name' => ['Alice']], 'address' => ['email_address' => ['a']], 'settings' => ['settings' => 'x'], 'unnamed setting' => ['settings' => ['x']],
        'setting value' => ['settings' => ['selected_theme' => ['classic']]], 'setting name' => ['settings' => ['a-b' => 'x']],
    ] as $case => $fields) {
        yield 'save ' . $case => ['POST', '/account/profile', $fields, 400, 'Invalid account profile submission.'];
    }
    foreach (['tab' => ['tab' => ['general']], 'tab character' => ['tab' => 'a-b'], 'empty tab' => ['tab' => ''], 'setting' => ['tab' => 'general', 'setting_name' => ['x']]] as $case => $fields) {
        yield 'reset ' . $case => ['POST', '/account/profile/reset', $fields, 400, 'Invalid user setting reset request.'];
    }
    yield 'old page action' => ['GET', '/account/profile/legacy?action[]=edit', [], 400, 'Invalid profile request.'];
    yield 'old page change by link' => ['GET', '/account/profile/legacy?action=clear_user_settings', [], 405, 'State-changing actions require POST.'];
    yield 'old form' => ['POST', '/account/profile/legacy', ['action' => 'save'], 409, 'This legacy form has expired. Reload the page and submit the updated form.'];
    foreach (['no name' => ['value' => 'on'], 'name' => ['name' => ['x']], 'value' => ['name' => 'enable_hscroll', 'value' => ['on']], 'tab' => ['name' => 'enable_hscroll', 'tab' => 'a-b']] as $case => $fields) {
        yield 'old update ' . $case => ['POST', '/account/profile/legacy', ['action' => 'update_data', '_csrf_token' => 'worker-minted-page-csrf-token'] + $fields, 400, 'Invalid profile request.'];
    }
});

test('a malformed request is refused before anything is written', function (string $method, string $uri, array $fields, int $status, string $message): void {
    $answer = request($method, $uri, $fields);
    expect([$answer->getStatusCode(), $answer->getContent()])->toBe([$status, $message])
        ->and($answer->headers->get('Allow'))->toBe($status === 405 ? 'GET, HEAD' : null)
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
    assertNothingWritten();
})->with('malformed requests');

test('a profile that cannot be read is unavailable and not saved', function (): void {
    $token = extractHiddenToken((string) request('GET', '/account/profile')->getContent(), '/account/profile?tab=general');
    $this->readFailure = new \RuntimeException('private detail');
    foreach ([['GET', []], ['POST', ['_token' => $token, 'full_name' => 'Alice']]] as [$method, $fields]) {
        $answer = request($method, '/account/profile', $fields);
        expect([$answer->getStatusCode(), $answer->headers->get('Retry-After')])->toBe([503, '30'])
            ->and($answer->getContent())->toBe('Account profile is temporarily unavailable. Reload before retrying.');
    }
    assertNothingWritten();
});

// A refusal names its reason; an unexpected error leaves the outcome open and keeps its detail to itself.
test('a refused change is told apart from an uncertain one', function (): void {
    $html = (string) request('GET', '/account/profile')->getContent();
    $reset = ['_token' => extractHiddenToken($html, '/account/profile/reset'), 'tab' => 'general'];
    $update = ['action' => 'update_data', '_csrf_token' => 'worker-minted-page-csrf-token', 'name' => 'enable_hscroll', 'value' => 'on'];
    $save = 'Save outcome is uncertain. Reload before retrying.';
    foreach ([
        '/account/profile' => [['_token' => extractHiddenToken($html, '/account/profile?tab=general'), 'full_name' => 'Alice <Changed>'], $save],
        '/account/profile/reset' => [$reset, 'Reset outcome is uncertain. Reload before retrying.'],
        '/account/profile/legacy' => [$update, $save],
    ] as $uri => [$fields, $uncertain]) {
        $this->refusal = new AccountProfileRejected('Invalid user setting.');
        $answer = request('POST', $uri, $fields);
        expect($answer->getStatusCode())->toBe(422, $uri)
            ->and((string) $answer->getContent())->toContain('Invalid user setting.');

        $this->refusal = new \RuntimeException('private detail');
        $answer = request('POST', $uri, $fields);
        expect($answer->getStatusCode())->toBe(502, $uri)
            ->and((string) $answer->getContent())->toContain($uncertain)
            ->and((string) $answer->getContent())->not->toContain('private detail');
    }
    assertNothingWritten();

    // The form keeps what was typed.
    $kept = (string) request('POST', '/account/profile', ['full_name' => 'Alice <Changed>'])->getContent();
    expect($kept)->toContain('value="Alice &lt;Changed&gt;"');
});

function refuse(): void
{
    if (test()->refusal !== null) {
        throw test()->refusal;
    }
}

function assertNothingWritten(): void
{
    expect([test()->saves, test()->resets, test()->resetAlls, test()->updates, test()->logouts])->toBe([[], [], [], [], 0]);
}

/**
 * @param array<string, mixed> $parameters
 * @param array<string, string> $cookies
 * @param array<string, string> $extraServer
 */
function request(string $method, string $uri, array $parameters = [], array $cookies = [], array $extraServer = []): Response
{
    $server = $extraServer + ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test'];
    if ($method === 'POST') {
        $server += ['HTTP_ORIGIN' => 'https://example.test', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
    }
    $request = Request::create('https://example.test' . $uri, $method, $parameters, $cookies, [], $server);

    return test()->kernel->handle($request);
}

function extractHiddenToken(string $html, string $formAction): string
{
    $dom = new \DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new \DOMXPath($dom);
    foreach ($xpath->query('//form') as $form) {
        if ($form instanceof \DOMElement && $form->getAttribute('action') === $formAction) {
            $input = $xpath->query('.//input[@name="_token"]', $form)->item(0);
            if ($input instanceof \DOMElement) {
                return $input->getAttribute('value');
            }
        }
    }
    test()->fail('Missing _token input for form action ' . $formAction);
}
