<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Application\Port\SettingsAccess;
use Kadupul\Platform\Application\Port\SettingsCatalog;
use Kadupul\Platform\Application\Port\SettingsEditor;
use Kadupul\Platform\Application\Query\SettingsAccessDenied;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\Settings\SettingsField;
use Kadupul\Platform\Domain\Settings\SettingsPage;
use Kadupul\Platform\Domain\Settings\SettingsSaveResult;
use Kadupul\Platform\Domain\Settings\SettingsTestEmail;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacySettings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

final class SettingsRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private ?InstallationConfiguration $collector = null;
    private ?string $locale = null;
    /** @var list<array{int, ?string}> */
    private array $reads = [];
    /** @var list<array{int, string, array<string, string|list<string>>}> */
    private array $saves = [];
    private int $mails = 0;
    private ?\Throwable $mailFailure = null;
    private ?SettingsSaveResult $result = null;
    private ?\Throwable $saveFailure = null;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(SettingsAccess::class);
        $access->method('authorize')->willReturnCallback(function (): Actor {
            // The real access check opens the database through the installation configuration.
            $this->collector?->values();

            return $this->denied || $this->actor === null ? throw new SettingsAccessDenied($this->actor === null) : $this->actor;
        });
        $container->set(SettingsAccess::class, $access);
        // One adapter serves both ports, so a single double replaces it.
        $container->set(LegacySettings::class, new class ($this) implements SettingsCatalog, SettingsEditor {
            public function __construct(private SettingsRoutesTest $test) {}

            public function page(int $actorId, ?string $tab): SettingsPage
            {
                return $this->test->readPage($actorId, $tab);
            }

            public function save(int $actorId, string $tab, array $fields): SettingsSaveResult
            {
                return $this->test->savePage($actorId, $tab, $fields);
            }

            public function sendTestEmail(int $actorId): SettingsTestEmail
            {
                return $this->test->sendMail();
            }
        });
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => 1] + ($this->locale === null ? [] : ['forced_locale' => $this->locale]));
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheWorker(): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            self::assertSame($status, $this->get('/settings')->getStatusCode());
            self::assertSame($status, $this->get('/settings/mail')->getStatusCode());
            self::assertSame($status, $this->post('/settings/general', ['site_name' => 'x', '_token' => 'csrf-token'])->getStatusCode());
            self::assertSame($status, $this->post('/settings/mail/test-email', ['_token' => 'csrf-token'])->getStatusCode());
            self::assertSame($status, $this->get('/legacy/settings?tab=mail')->getStatusCode());
        }
        self::assertSame([], $this->reads);
        self::assertSame([], $this->saves);
        self::assertSame(0, $this->mails);
    }

    public function testThePageEscapesDeclarationsAndNeverRendersSecrets(): void
    {
        $response = $this->get('/settings/general');
        $page = (string) $response->getContent();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame([[42, 'general']], $this->reads);
        self::assertStringContainsString('Site &lt;b&gt;name&lt;/b&gt;', $page);
        self::assertStringNotContainsString('Site <b>name</b>', $page);
        self::assertStringContainsString('value="Kadupul &quot;NOC&quot;"', $page);
        // Every secret renders as an empty password box with a blank-keeps note.
        foreach (['settings_smtp_password', 'oauth_client_secret'] as $secret) {
            self::assertMatchesRegularExpression('/<input type="password" id="setting-' . $secret . '" name="' . $secret . '" value=""/', $page);
        }
        self::assertStringContainsString('name="settings_smtp_password_confirm" value=""', $page);
        self::assertStringNotContainsString('oauth_client_secret_confirm', $page);
        // Only a text secret offers a clear box; a blank password already keeps its stored value.
        self::assertStringContainsString('<input type="checkbox" id="setting-oauth_client_secret-clear" name="oauth_client_secret_clear" value="on">', $page);
        self::assertStringNotContainsString('settings_smtp_password_clear', $page);
        self::assertStringContainsString('Leave blank to keep the stored value.', $page);
        // A plugin tab is listed and its field renders like core ones.
        self::assertStringContainsString('href="/settings/fixture"', $page);
        self::assertStringContainsString('<option value="b" selected>B</option>', $page);
        self::assertStringContainsString('<option value="x" selected>X</option>', $page);
        self::assertStringContainsString('<input type="checkbox" id="setting-boost_redirect" name="boost_redirect" value="on" checked disabled>', $page);
        // Only rows without any value to save, such as a file upload, are read-only.
        self::assertStringContainsString('<output id="setting-upload_row">kept</output>', $page);
        self::assertStringNotContainsString('name="upload_row"', $page);
        self::assertStringContainsString('name="_token"', $page);
        // The test email form appears only on the Mail tab.
        self::assertStringNotContainsString('/settings/mail/test-email', $page);
        self::assertStringContainsString('action="/settings/mail/test-email"', (string) $this->get('/settings/mail')->getContent());
        // A HEAD request carries no body.
        self::assertSame('', (string) $this->kernel->handle(Request::create('/settings/general', 'HEAD'))->getContent());
    }

    public function testTheDefaultTabIsTheOneTheWorkerChose(): void
    {
        self::assertSame(200, $this->get('/settings')->getStatusCode());
        self::assertSame([[42, null]], $this->reads);
        // The worker falls back to the first tab for an unknown one; the route reports it as missing.
        self::assertSame(404, $this->get('/settings/missing')->getStatusCode());
        self::assertSame(404, $this->get('/settings/' . str_repeat('a', 65))->getStatusCode());
    }

    public function testASaveNeedsTheTokenAndWellFormedFields(): void
    {
        self::assertSame(403, $this->post('/settings/general', ['site_name' => 'x'])->getStatusCode());
        self::assertSame(403, $this->post('/settings/general', ['site_name' => 'x', '_token' => 'csrf-token'], 'https://evil.example')->getStatusCode());
        foreach ([
            'nested list' => ['list' => [['x']]],
            'keyed list' => ['list' => ['a' => 'x']],
            'bad name' => ['bad name' => 'x'],
            'invalid UTF-8' => ['site_name' => "\xff"],
        ] as $case => $fields) {
            self::assertSame(400, $this->post('/settings/general', $fields + ['_token' => 'csrf-token'])->getStatusCode(), $case);
        }
        self::assertSame(400, $this->post('/settings/general', array_fill_keys(array_map(static fn(int $i): string => 'f' . $i, range(1, 2001)), '') + ['_token' => 'csrf-token'])->getStatusCode());
        self::assertSame(405, $this->post('/settings', ['_token' => 'csrf-token'])->getStatusCode());
        self::assertSame([], $this->saves);
        self::assertSame([], $this->reads);
    }

    public function testTheClearBoxReachesTheWorkerWithTheBlankSecret(): void
    {
        $this->result = new SettingsSaveResult('saved', [['level' => 'info', 'text' => 'Save Successful.']], [], false);
        $response = $this->post('/settings/mail', ['oauth_client_secret' => '', 'oauth_client_secret_clear' => 'on', '_token' => 'csrf-token']);

        self::assertSame(200, $response->getStatusCode());
        // The worker applies the clear rule (SettingsWorkerTest); the route passes the box through unchanged.
        self::assertSame([[42, 'mail', ['oauth_client_secret' => '', 'oauth_client_secret_clear' => 'on']]], $this->saves);
    }

    public function testASavedTabShowsTheWorkerMessages(): void
    {
        $this->result = new SettingsSaveResult('saved', [['level' => 'warning', 'text' => 'Settings save to Data Collector 3 skipped due to heartbeat.'],
            ['level' => 'info', 'text' => 'Save Successful. <b>']], [], true);
        $response = $this->post('/settings/general', ['site_name' => 'NOC', 'list' => ['a', 'b'], '_token' => 'csrf-token']);
        $page = (string) $response->getContent();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([[42, 'general', ['site_name' => 'NOC', 'list' => ['a', 'b']]]], $this->saves);
        self::assertStringContainsString('skipped due to heartbeat.', $page);
        self::assertStringContainsString('Save Successful. &lt;b&gt;', $page);
        self::assertStringContainsString('a follow-up step did not complete', $page);
        // Saved values come from the worker's new page, not the request.
        self::assertStringContainsString('value="Kadupul &quot;NOC&quot;"', $page);
    }

    public function testARefusedSaveRedisplaysInputButNotSecrets(): void
    {
        $this->result = new SettingsSaveResult('invalid', [['level' => 'error', 'text' => 'Passwords do not match, please retype.']], ['settings_smtp_password', 'site_name'], false);
        $response = $this->post('/settings/general', ['site_name' => 'typed', 'settings_smtp_password' => 'typed-secret', 'settings_smtp_password_confirm' => 'other',
            'oauth_client_secret' => 'typed-oauth', '_token' => 'csrf-token']);
        $page = (string) $response->getContent();

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('value="typed"', $page);
        self::assertStringNotContainsString('typed-secret', $page);
        self::assertStringNotContainsString('typed-oauth', $page);
        self::assertMatchesRegularExpression('/name="site_name" value="typed"[^>]*aria-invalid="true"/', $page);
        // An unchecked box stays unchecked on redisplay instead of reverting to the stored value.
        self::assertStringContainsString('<input type="checkbox" id="setting-enable_feature" name="enable_feature" value="on">', $page);
    }

    public function testARefusedSaveRedisplaysGroupBoxesAndMarksTheRadioGroup(): void
    {
        $this->result = new SettingsSaveResult('invalid', [['level' => 'error', 'text' => 'Save Failed due to field input errors (Check red fields).']], ['fixture_mode'], false);
        // Up was stored on; the refused submission cleared it and checked Down.
        $response = $this->post('/settings/fixture', ['fixture_event_down' => 'on', 'fixture_mode' => 'c', '_token' => 'csrf-token']);
        $page = (string) $response->getContent();

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('<input type="checkbox" id="setting-fixture_event_up" name="fixture_event_up" value="on">', $page);
        self::assertStringContainsString('<input type="checkbox" id="setting-fixture_event_down" name="fixture_event_down" value="on" checked>', $page);
        // The radio role has no invalid state; the group carries it instead.
        self::assertStringContainsString('<fieldset role="radiogroup" aria-invalid="true">', $page);
        self::assertSame(0, preg_match('/type="radio"[^>]*aria-invalid/', $page));

        $this->result = null;
        $saved = (string) $this->post('/settings/fixture', ['fixture_mode' => 'b', '_token' => 'csrf-token'])->getContent();
        // After a save the boxes show the stored values the worker read back.
        self::assertStringContainsString('<input type="checkbox" id="setting-fixture_event_up" name="fixture_event_up" value="on" checked>', $saved);
        self::assertStringContainsString('<fieldset role="radiogroup">', $saved);
    }

    public function testAFailedTestEmailIsNotReportedAsSent(): void
    {
        $this->mailFailure = new \RuntimeException('worker failed');
        $response = $this->post('/settings/mail/test-email', ['_token' => 'csrf-token']);

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('Test email outcome is uncertain. Check the log before retrying.', $response->getContent());
        self::assertSame(1, $this->mails);
    }

    public function testWorkerFailuresAreNotReportedAsSaved(): void
    {
        $this->saveFailure = new \RuntimeException('worker failed');
        $response = $this->post('/settings/general', ['site_name' => 'NOC', '_token' => 'csrf-token']);
        self::assertSame(502, $response->getStatusCode());
        self::assertSame('Save outcome is uncertain. Reload before retrying.', $response->getContent());

        $this->saveFailure = null;
        $this->result = new SettingsSaveResult('not_found', [], [], false);
        self::assertSame(404, $this->post('/settings/gone', ['_token' => 'csrf-token'])->getStatusCode());
    }

    public function testTheTestEmailRunsOnlyFromAPostWithItsToken(): void
    {
        self::assertSame(405, $this->get('/settings/mail/test-email')->getStatusCode());
        self::assertSame(403, $this->post('/settings/mail/test-email', [])->getStatusCode());
        self::assertSame(403, $this->post('/settings/mail/test-email', ['_token' => 'csrf-token'], 'https://evil.example')->getStatusCode());
        self::assertSame(0, $this->mails);

        $response = $this->post('/settings/mail/test-email', ['_token' => 'csrf-token']);
        $page = (string) $response->getContent();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->mails);
        self::assertStringContainsString('<output>Checking Configuration...<br>Sending &lt;b&gt;Message&lt;/b&gt;</output>', $page);
        self::assertStringContainsString('Test Email Results', $page);
        self::assertStringNotContainsString('role="status"', $page);
    }

    public function testLegacyLinksOpenTheSymfonyPageAndOldFormsChangeNothing(): void
    {
        self::assertSame('/settings', $this->get('/legacy/settings')->headers->get('Location'));
        self::assertSame('/settings/mail', $this->get('/legacy/settings?tab=mail')->headers->get('Location'));
        self::assertSame(400, $this->get('/legacy/settings?tab=../x')->getStatusCode());
        self::assertSame(400, $this->get('/legacy/settings?tab[]=mail')->getStatusCode());
        self::assertSame(400, $this->get('/legacy/settings?action=edit')->getStatusCode());
        self::assertSame(405, $this->get('/legacy/settings?action=send_test')->getStatusCode());
        self::assertSame(409, $this->post('/legacy/settings', ['action' => 'save', 'tab' => 'general', 'site_name' => 'x'])->getStatusCode());
        self::assertSame([], $this->saves);
        self::assertSame(0, $this->mails);
    }

    public function testTheInstallationLocaleTranslatesRefusals(): void
    {
        $this->locale = 'fr';
        $this->denied = true;
        $container = $this->kernel->getContainer()->get('test.service_container');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $container->set(LocalePreference::class, $this->createMock(LocalePreference::class));

        self::assertSame('Accès refusé.', $this->kernel->handle(Request::create('/settings', 'GET', [], ['Cacti' => 'fixture']))->getContent());
        $this->denied = false;
        $response = $this->kernel->handle(Request::create('/settings/general', 'POST', ['_token' => 'csrf-token'], ['Cacti' => 'fixture'], server: ['HTTP_ORIGIN' => 'http://localhost']));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Laissez vide pour conserver la valeur enregistrée.', (string) $response->getContent());
    }

    public function testAnOfflineCollectorGetsAControlledRefusal(): void
    {
        $directory = sys_get_temp_dir() . '/kadupul-settings-configuration-' . bin2hex(random_bytes(8));
        mkdir($directory . '/include', 0700, true);
        file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n\$database_hostname = 'collector-db';\n\$database_default = 'cacti';\n\$database_username = 'local';\n\$database_password = 'local';\n");
        try {
            $this->collector = new InstallationConfiguration($directory, $this->kernel->getContainer()->get('test.service_container')->get(RequestStack::class));
            foreach (['/settings', '/settings/path', '/legacy/settings'] as $path) {
                $response = $this->get($path);
                self::assertSame(503, $response->getStatusCode(), $path);
                self::assertSame('Settings are unavailable until this Data Collector can reach the main database.', $response->getContent());
            }
            $response = $this->post('/settings/mail/test-email', ['_token' => 'csrf-token']);
            self::assertSame(503, $response->getStatusCode());
            $response = $this->post('/settings/path', ['_token' => 'csrf-token']);
            self::assertSame(503, $response->getStatusCode());
            self::assertSame([], $this->saves);
            self::assertSame(0, $this->mails);
        } finally {
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }

    public function readPage(int $actor, ?string $tab): SettingsPage
    {
        // LegacyBrowserWorkerRunner refuses a read worker during a POST, so a
        // POST must take its page from the save or test-mail worker instead.
        if ($this->kernel->getContainer()->get('test.service_container')->get(RequestStack::class)->getCurrentRequest()?->getMethod() !== 'GET') {
            throw new \RuntimeException('Console compatibility requires the admitted native session.');
        }
        $this->reads[] = [$actor, $tab];

        return self::page($tab ?? 'general');
    }

    /** @param array<string, string|list<string>> $fields */
    public function savePage(int $actor, string $tab, array $fields): SettingsSaveResult
    {
        if ($this->saveFailure !== null) {
            throw $this->saveFailure;
        }
        $this->saves[] = [$actor, $tab, $fields];

        $result = $this->result ?? new SettingsSaveResult('saved', [['level' => 'info', 'text' => 'Save Successful.']], [], false);

        return $result->status === 'not_found' ? $result : $result->withPage(self::page($tab));
    }

    public function sendMail(): SettingsTestEmail
    {
        ++$this->mails;
        if ($this->mailFailure !== null) {
            throw $this->mailFailure;
        }

        return new SettingsTestEmail(['Checking Configuration...', 'Sending <b>Message</b>'], self::page('mail'));
    }

    private static function page(string $tab): SettingsPage
    {
        $tabs = ['general' => 'General', 'mail' => 'Mail/Reporting/DNS', 'fixture' => 'Fixture <Plugin>'];
        if (!isset($tabs[$tab])) {
            $tab = 'general';
        }

        return new SettingsPage($tabs, $tab, [
            new SettingsField('general_header', 'spacer', 'Site <b>name</b>', '', null, ''),
            new SettingsField('site_name', 'textbox', 'Site name', 'The <i>name</i>', 'Kadupul "NOC"', 'Kadupul "NOC"', maxLength: 100),
            new SettingsField('enable_feature', 'checkbox', 'Feature', '', 'on', 'on'),
            new SettingsField('settings_smtp_password', 'textbox_password', 'SMTP Password', '', null, '', secret: true),
            new SettingsField('oauth_client_secret', 'textbox', 'Client Secret', '', null, '', secret: true),
            new SettingsField('fixture_choice', 'drop_array', 'Plugin choice', '', 'b', 'b', [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]),
            new SettingsField('fixture_list', 'drop_multi', 'Plugin list', '', ['x'], 'x', [['value' => 'x', 'label' => 'X'], ['value' => 'y', 'label' => 'Y']]),
            new SettingsField('boost_redirect', 'checkbox', 'Boost redirect', '', 'on', '', locked: true),
            new SettingsField('upload_row', 'file', 'Upload', '', 'kept', 'kept'),
            new SettingsField('fixture_events', 'checkbox_group', 'Events', '', null, '', items: [
                ['name' => 'fixture_event_up', 'label' => 'Up', 'value' => 'on'], ['name' => 'fixture_event_down', 'label' => 'Down', 'value' => ''],
            ]),
            new SettingsField('fixture_mode', 'radio', 'Mode', '', 'a', 'a', [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]),
        ], ['title' => 'Kadupul Settings (General)', 'save' => 'Save', 'test_email' => 'Send a Test Email', 'test_email_results' => 'Test Email Results',
            'local_paths' => 'NOTE: local'], false);
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, array $fields, string $origin = 'http://localhost'): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
    }
}
