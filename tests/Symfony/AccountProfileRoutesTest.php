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
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Domain\AccountProfileRejected;
use Kadupul\IdentityAccess\Domain\AccountProfileState;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAccountProfileGateway;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyIdentityWorker;
use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Controller\AccountProfileController;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenGenerator\UriSafeTokenGenerator;
use Symfony\Component\Security\Csrf\TokenStorage\NativeSessionTokenStorage;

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
            if ($email === 'bad-email') {
                throw new AccountProfileRejected('Enter a valid Email Address.', 'email_address');
            }
            $this->saves[] = [$actorId, $tab, $fullName, $email, $settings];
        });
        $gateway->method('resetSetting')->willReturnCallback(function (int $actorId, string $tab, string $name): void {
            $this->resets[] = [$actorId, $tab, $name];
        });
        $gateway->method('resetAll')->willReturnCallback(function (int $actorId, string $tab): void {
            $this->resetAlls[] = [$actorId, $tab];
        });
        $gateway->method('updateSetting')->willReturnCallback(function (int $actorId, string $tab, string $name, string $value): void {
            $this->updates[] = [$actorId, $tab, $name, $value];
        });
        $gateway->method('logoutEverywhere')->willReturnCallback(fn(): bool => $this->logoutResult);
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

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testGatewayVerifiesRandomizedPageTokensFromSharedSessionWithoutLeavingSessionActive(): void
    {
        $saveDir = (string) realpath(sys_get_temp_dir()) . '/acct-prof-sess-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($saveDir, 0700));
        try {
            session_save_path($saveDir);
            session_name('Cacti');
            session_start(['use_cookies' => false]);
            $sid = session_id();
            $_SESSION = ['cacti_cwd' => '/srv/kadupul', 'sess_user_id' => 19];
            $mintManager = new CsrfTokenManager(new UriSafeTokenGenerator(), new NativeSessionTokenStorage(), 'https-');
            $randomizedHttpsToken = $mintManager->getToken('kadupul_page')->getValue();
            session_write_close();

            self::assertSame(PHP_SESSION_NONE, session_status());

            $_COOKIE = ['Cacti' => $sid];
            $requests = new RequestStack();
            $requests->push(Request::create('https://example.test/account/profile/legacy', 'POST', [], $_COOKIE, [], ['HTTPS' => 'on']));

            $pdo = new \PDO('sqlite::memory:');
            $pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
            $pdo->exec("INSERT INTO settings VALUES ('force_https', 'on')");
            $db = $this->createStub(DatabaseConnection::class);
            $db->method('get')->willReturn($pdo);

            $cfg = $this->createStub(LegacyConfiguration::class);
            $cfg->method('values')->willReturn([
                'session_name' => 'Cacti',
                'database_sessions' => false,
                'url_path' => '/',
                'cookie_domain' => '',
                'root' => '/srv/kadupul',
            ]);

            $shared = new SharedSession($requests, $cfg, new ReadOnlyDatabaseSessionHandler($db), $db);
            $realGateway = new LegacyAccountProfileGateway(new LegacyIdentityWorker(
                $this->createStub(LegacyWorkerRunner::class),
                $this->createStub(AuditTrail::class),
                $shared,
                $requests,
            ), $shared);

            self::assertTrue($realGateway->verifyPageToken($randomizedHttpsToken, true));
            self::assertSame(PHP_SESSION_NONE, session_status());
            self::assertFalse($realGateway->verifyPageToken($randomizedHttpsToken, false));
            self::assertFalse($realGateway->verifyPageToken('wrong-token', true));
            self::assertSame(PHP_SESSION_NONE, session_status());
        } finally {
            $_COOKIE = [];
            foreach (glob($saveDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($saveDir);
        }
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, string> $cookies
     * @param array<string, string> $extraServer
     */
    private function request(string $method, string $uri, array $parameters = [], array $cookies = [], array $extraServer = []): Response
    {
        $server = ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test'] + $extraServer;
        if ($method === 'POST') {
            $server['HTTP_ORIGIN'] = 'https://example.test';
            $server['HTTP_SEC_FETCH_SITE'] = 'same-origin';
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
