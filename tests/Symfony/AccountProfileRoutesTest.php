<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class AccountProfileRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    private bool $hasRealm20 = true;
    private bool $logoutResult = true;
    private ?string $preferredLocale = null;
    private string $urlPath = '/';
    /** @var list<array{int, string, string, string, array<string, string>}> */
    private array $saves = [];
    /** @var list<array{int, string, string}> */
    private array $resets = [];
    /** @var list<array{int, string}> */
    private array $resetAlls = [];
    /** @var list<array{int, string, string, string}> */
    private array $updates = [];
    private int $logouts = 0;
    private ?\Throwable $readFailure = null;
    /** What the gateway answers a write with instead of doing it. */
    private ?\Throwable $refusal = null;

    protected function setUp(): void
    {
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
            $this->refuse();
            if ($email === 'bad-email') {
                throw new AccountProfileRejected('Enter a valid Email Address.', 'email_address');
            }
            $this->saves[] = [$actorId, $tab, $fullName, $email, $settings];
        });
        $gateway->method('resetSetting')->willReturnCallback(function (int $actorId, string $tab, string $name): void {
            $this->refuse();
            $this->resets[] = [$actorId, $tab, $name];
        });
        $gateway->method('resetAll')->willReturnCallback(function (int $actorId, string $tab): void {
            $this->refuse();
            $this->resetAlls[] = [$actorId, $tab];
        });
        $gateway->method('updateSetting')->willReturnCallback(function (int $actorId, string $tab, string $name, string $value): void {
            $this->refuse();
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
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testRequiresNonGuestAccountAndRealmTwentyWithoutRequiringConsoleRealmEight(): void
    {
        $this->actor = null;
        self::assertSame(401, $this->request('GET', '/account/profile')->getStatusCode());

        $this->actor = new Actor(19, 'viewer_alice');
        $this->hasRealm20 = false;
        self::assertSame(403, $this->request('GET', '/account/profile')->getStatusCode());

        $this->hasRealm20 = true;
        self::assertSame(400, $this->request('GET', '/account/profile?saved[]=1')->getStatusCode());
        self::assertSame(400, $this->request('GET', '/account/profile?reset[]=1')->getStatusCode());
        $ok = $this->request('GET', '/account/profile');
        self::assertSame(200, $ok->getStatusCode());
        self::assertStringContainsString('Alice &lt;Operator&gt;', (string) $ok->getContent());
        self::assertStringContainsString('/account/two-factor', (string) $ok->getContent());
    }

    public function testSaveValidationPerSettingResetClearAllAndLogoutEverywhere(): void
    {
        $get = $this->request('GET', '/account/profile');
        self::assertSame(200, $get->getStatusCode());
        $html = (string) $get->getContent();
        $editToken = $this->extractHiddenToken($html, '/account/profile?tab=general');
        self::assertStringContainsString('<p id="private-data-cleared" class="messageBox" hidden><output>Your Private Data has been cleared.</output></p>', $html);
        foreach (['saved=1' => 'Profile settings saved.', 'reset=1' => 'User settings reset to default values.'] as $done => $message) {
            self::assertStringContainsString('<div class="messageBox"><output>' . $message . '</output></div>', (string) $this->request('GET', '/account/profile?' . $done)->getContent());
        }

        // Missing/invalid CSRF token is rejected with 422.
        $badCsrf = $this->request('POST', '/account/profile', [
            '_token' => 'bad',
            'full_name' => 'Alice Updated',
            'email_address' => 'alice@example.test',
        ]);
        self::assertSame(422, $badCsrf->getStatusCode());

        // Validation failure returns 422.
        $badEmail = $this->request('POST', '/account/profile', [
            '_token' => $editToken,
            'full_name' => 'Alice Updated',
            'email_address' => 'bad-email',
        ]);
        self::assertSame(422, $badEmail->getStatusCode());
        self::assertStringContainsString('Enter a valid Email Address.', (string) $badEmail->getContent());

        // Valid save redirects 303 and strips auth_credential_generation if injected.
        $saved = $this->request('POST', '/account/profile', [
            '_token' => $editToken,
            'full_name' => 'Alice Updated',
            'email_address' => 'alice.new@example.test',
            'settings' => [
                'selected_theme' => 'classic',
                'auth_credential_generation' => 'forged',
            ],
        ]);
        self::assertSame(303, $saved->getStatusCode());
        self::assertSame('/account/profile?tab=general&saved=1', $saved->headers->get('Location'));
        self::assertSame([[19, 'general', 'Alice Updated', 'alice.new@example.test', ['selected_theme' => 'classic']]], $this->saves);

        // Per-setting reset and full tab reset.
        $resetToken = $this->extractHiddenToken($html, '/account/profile/reset');
        self::assertSame(403, $this->request('POST', '/account/profile/reset', ['_token' => 'bad', 'tab' => 'general'])->getStatusCode());

        $singleReset = $this->request('POST', '/account/profile/reset', [
            '_token' => $resetToken,
            'tab' => 'general',
            'setting_name' => 'selected_theme',
        ]);
        self::assertSame(303, $singleReset->getStatusCode());
        self::assertSame([[19, 'general', 'selected_theme']], $this->resets);

        $allReset = $this->request('POST', '/account/profile/reset', [
            '_token' => $resetToken,
            'tab' => 'general',
        ]);
        self::assertSame(303, $allReset->getStatusCode());
        self::assertSame([[19, 'general']], $this->resetAlls);

        // Logout everywhere: 503 when revocation fails, 303 to /login when it succeeds.
        $logoutToken = $this->extractHiddenToken($html, '/account/profile/logout-everywhere');
        self::assertSame(403, $this->request('POST', '/account/profile/logout-everywhere', ['_token' => 'bad'])->getStatusCode());

        $this->logoutResult = false;
        self::assertSame(503, $this->request('POST', '/account/profile/logout-everywhere', ['_token' => $logoutToken])->getStatusCode());

        $this->logoutResult = true;
        $loggedOut = $this->request('POST', '/account/profile/logout-everywhere', ['_token' => $logoutToken]);
        self::assertSame(303, $loggedOut->getStatusCode());
        self::assertSame('/login', $loggedOut->headers->get('Location'));
    }

    public function testLegacyRedirectsAjaxUpdateDataCompatibilityPluginTabsAndFrenchLocale(): void
    {
        $redirect = $this->request('GET', '/account/profile/legacy?action=edit&tab=notify');
        self::assertSame(302, $redirect->getStatusCode());
        self::assertSame('/account/profile?tab=notify', $redirect->headers->get('Location'));

        // Legacy layout.js AJAX update_data validates the session-bound page CSRF token without starting a native PHP session in the kernel.
        self::assertSame(PHP_SESSION_NONE, session_status());
        $pluginTab = $this->request('GET', '/account/profile?tab=notify');
        self::assertSame(200, $pluginTab->getStatusCode());
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame([], $pluginTab->headers->getCookies());
        $pluginHtml = (string) $pluginTab->getContent();
        $page = new \DOMDocument();
        @$page->loadHTML($pluginHtml);
        $frame = $page->getElementById('profile-plugin-tab');
        self::assertInstanceOf(\DOMElement::class, $frame);
        self::assertSame('Notifications <b> &amp;', $frame->getAttribute('title'));
        self::assertSame(0, (new \DOMXPath($page))->query('//div[@class="plugin-tab"]')->length, 'The markup belongs to the frame only.');
        self::assertStringContainsString('<body><div class="plugin-tab">Plugin Settings</div></body>', $frame->getAttribute('srcdoc'));
        $tab = new \DOMDocument();
        @$tab->loadHTML($frame->getAttribute('srcdoc'));
        $inTab = new \DOMXPath($tab);
        self::assertSame('Notifications <b> &amp;', $inTab->evaluate('string(//head/title)'));
        self::assertSame('/', $inTab->evaluate('string(//head/base/@href)'));
        self::assertSame('_top', $inTab->evaluate('string(//head/base/@target)'));
        // Compiled assets carry a digest in the file name.
        self::assertMatchesRegularExpression('~/include/csrf(?:-[\w-]+)?\.js(?:\?|\z)~', $inTab->evaluate('string(//head/script/@src)'));
        self::assertMatchesRegularExpression('~/include/themes/[a-z-]+/main(?:-[\w-]+)?\.css(?:\?|\z)~', $inTab->evaluate('string(//head/link[@rel="stylesheet"]/@href)'));
        $pageToken = $inTab->evaluate('string(//head/meta[@name="csrf-token"]/@content)');
        self::assertSame('worker-minted-page-csrf-token', $pageToken);

        self::assertSame(403, $this->request('POST', '/account/profile/legacy?tab=general&action=update_data', [
            'name' => 'enable_hscroll',
            'value' => 'on',
        ])->getStatusCode());
        self::assertSame(PHP_SESSION_NONE, session_status());

        $ajaxOk = $this->request(
            'POST',
            '/account/profile/legacy?tab=general&action=update_data',
            ['name' => 'enable_hscroll', 'value' => 'on'],
            [],
            ['HTTP_X_CSRF_TOKEN' => $pageToken],
        );
        self::assertSame(204, $ajaxOk->getStatusCode());
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame([], $ajaxOk->headers->getCookies());
        self::assertSame([[19, 'general', 'enable_hscroll', 'on']], $this->updates);

        $this->preferredLocale = 'fr-FR';
        $fr = $this->request('GET', '/account/profile', [], ['Cacti' => 'test-session-cookie-value-123456']);
        self::assertSame(200, $fr->getStatusCode());
        self::assertStringContainsString('Modifier le profil', (string) $fr->getContent());
    }

    public function testWithoutTheSessionFirewallOnlyRegisteredPagesAreLinked(): void
    {
        $this->urlPath = '/monitoring/';
        $this->kernel->getContainer()->get('test.service_container')->set(AccountProfileController::class, new AccountProfileController(false));

        $html = (string) $this->request('GET', '/account/profile')->getContent();
        self::assertStringNotContainsString('two-factor', $html);
        $loggedOut = $this->request('POST', '/account/profile/logout-everywhere', [
            '_token' => $this->extractHiddenToken($html, '/account/profile/logout-everywhere'),
        ]);
        self::assertSame(303, $loggedOut->getStatusCode());
        self::assertSame('/monitoring/login.php', $loggedOut->headers->get('Location'));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, int, string}> method, address, fields, status of a refused token, address of the form */
    public static function changes(): iterable
    {
        yield 'save' => ['POST', '/account/profile', ['full_name' => 'Alice', 'email_address' => '', 'settings' => ['selected_theme' => 'classic']], 422, '/account/profile?tab=general'];
        yield 'reset one' => ['POST', '/account/profile/reset', ['tab' => 'general', 'setting_name' => 'selected_theme'], 403, '/account/profile/reset'];
        yield 'reset all' => ['POST', '/account/profile/reset', ['tab' => 'general'], 403, '/account/profile/reset'];
        yield 'logout everywhere' => ['POST', '/account/profile/logout-everywhere', [], 403, '/account/profile/logout-everywhere'];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('changes')]
    public function testAChangeNeedsTheAccountItsRealmAndAFormOfThisSite(string $method, string $uri, array $fields, int $refused, string $form): void
    {
        $token = $this->extractHiddenToken((string) $this->request('GET', '/account/profile')->getContent(), $form);
        self::assertSame($refused, $this->request($method, $uri, $fields)->getStatusCode(), 'missing token');
        self::assertSame($refused, $this->request($method, $uri, ['_token' => [$token]] + $fields)->getStatusCode(), 'array token');
        $foreign = ['HTTP_ORIGIN' => 'https://other.example.test', 'HTTP_SEC_FETCH_SITE' => 'cross-site'];
        self::assertSame($refused, $this->request($method, $uri, ['_token' => $token] + $fields, [], $foreign)->getStatusCode(), 'form of another site');

        $this->hasRealm20 = false;
        self::assertSame(403, $this->request($method, $uri, ['_token' => $token] + $fields)->getStatusCode(), 'realm revoked');
        $this->hasRealm20 = true;
        $this->actor = null;
        self::assertSame(401, $this->request($method, $uri, ['_token' => $token] + $fields)->getStatusCode(), 'signed out');
        $this->assertNothingWritten();
    }

    /** The old address is refused in the same way, before its action or its page token is read. */
    public function testTheOldAddressNeedsTheAccountAndItsRealm(): void
    {
        $change = ['/account/profile/legacy?tab=general&action=update_data', ['name' => 'enable_hscroll', 'value' => 'on'], [], ['HTTP_X_CSRF_TOKEN' => 'worker-minted-page-csrf-token']];
        $this->hasRealm20 = false;
        self::assertSame(403, $this->request('GET', '/account/profile/legacy')->getStatusCode());
        self::assertSame(403, $this->request('POST', ...$change)->getStatusCode());
        $this->hasRealm20 = true;
        $this->actor = null;
        self::assertSame(401, $this->request('GET', '/account/profile/legacy')->getStatusCode());
        self::assertSame(401, $this->request('POST', ...$change)->getStatusCode());
        $this->assertNothingWritten();
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, int, string}> method, address, fields, status, message */
    public static function malformedRequests(): iterable
    {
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
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('malformedRequests')]
    public function testAMalformedRequestIsRefusedBeforeAnythingIsWritten(string $method, string $uri, array $fields, int $status, string $message): void
    {
        $answer = $this->request($method, $uri, $fields);
        self::assertSame([$status, $message], [$answer->getStatusCode(), $answer->getContent()]);
        self::assertSame($status === 405 ? 'GET, HEAD' : null, $answer->headers->get('Allow'));
        self::assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $this->assertNothingWritten();
    }

    public function testAProfileThatCannotBeReadIsUnavailableAndNotSaved(): void
    {
        $token = $this->extractHiddenToken((string) $this->request('GET', '/account/profile')->getContent(), '/account/profile?tab=general');
        $this->readFailure = new \RuntimeException('private detail');
        foreach ([['GET', []], ['POST', ['_token' => $token, 'full_name' => 'Alice']]] as [$method, $fields]) {
            $answer = $this->request($method, '/account/profile', $fields);
            self::assertSame([503, '30'], [$answer->getStatusCode(), $answer->headers->get('Retry-After')]);
            self::assertSame('Account profile is temporarily unavailable. Reload before retrying.', $answer->getContent());
        }
        $this->assertNothingWritten();
    }

    /** A refusal names its reason; an unexpected error leaves the outcome open and keeps its detail to itself. */
    public function testARefusedChangeIsToldApartFromAnUncertainOne(): void
    {
        $html = (string) $this->request('GET', '/account/profile')->getContent();
        $reset = ['_token' => $this->extractHiddenToken($html, '/account/profile/reset'), 'tab' => 'general'];
        $update = ['action' => 'update_data', '_csrf_token' => 'worker-minted-page-csrf-token', 'name' => 'enable_hscroll', 'value' => 'on'];
        $save = 'Save outcome is uncertain. Reload before retrying.';
        foreach ([
            '/account/profile' => [['_token' => $this->extractHiddenToken($html, '/account/profile?tab=general'), 'full_name' => 'Alice <Changed>'], $save],
            '/account/profile/reset' => [$reset, 'Reset outcome is uncertain. Reload before retrying.'],
            '/account/profile/legacy' => [$update, $save],
        ] as $uri => [$fields, $uncertain]) {
            $this->refusal = new AccountProfileRejected('Invalid user setting.');
            $answer = $this->request('POST', $uri, $fields);
            self::assertSame(422, $answer->getStatusCode(), $uri);
            self::assertStringContainsString('Invalid user setting.', (string) $answer->getContent());

            $this->refusal = new \RuntimeException('private detail');
            $answer = $this->request('POST', $uri, $fields);
            self::assertSame(502, $answer->getStatusCode(), $uri);
            self::assertStringContainsString($uncertain, (string) $answer->getContent());
            self::assertStringNotContainsString('private detail', (string) $answer->getContent());
        }
        $this->assertNothingWritten();

        // The form keeps what was typed.
        $kept = (string) $this->request('POST', '/account/profile', ['full_name' => 'Alice <Changed>'])->getContent();
        self::assertStringContainsString('value="Alice &lt;Changed&gt;"', $kept);
    }

    private function refuse(): void
    {
        if ($this->refusal !== null) {
            throw $this->refusal;
        }
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([[], [], [], [], 0], [$this->saves, $this->resets, $this->resetAlls, $this->updates, $this->logouts]);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, string> $cookies
     * @param array<string, string> $extraServer
     */
    private function request(string $method, string $uri, array $parameters = [], array $cookies = [], array $extraServer = []): Response
    {
        $server = $extraServer + ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test'];
        if ($method === 'POST') {
            $server += ['HTTP_ORIGIN' => 'https://example.test', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        }
        $request = Request::create('https://example.test' . $uri, $method, $parameters, $cookies, [], $server);

        return $this->kernel->handle($request);
    }

    private function extractHiddenToken(string $html, string $formAction): string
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
        self::fail('Missing _token input for form action ' . $formAction);
    }
}
