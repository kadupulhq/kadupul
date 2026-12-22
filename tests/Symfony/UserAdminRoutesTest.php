<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Domain\UserAdminConflict;
use Kadupul\IdentityAccess\Domain\UserAdminNotFound;
use Kadupul\IdentityAccess\Domain\UserAdminRejected;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class UserAdminRoutesTest extends TestCase
{
    private const string REVISION = '1111111111111111111111111111111111111111111111111111111111111111';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $directRealm1 = true;
    private bool $groupOnlyRealm1 = false;
    private bool $conflict = false;
    private int $storedRealm = 0;
    private ?string $preferredLocale = null;
    /** @var list<array{int, int, array<string, mixed>, ?string}> */
    private array $savedGeneral = [];
    /** @var list<array{int, int, list<int>, string}> */
    private array $savedRealms = [];
    /** @var list<array{int, int, string, int, string}> */
    private array $updatedPolicies = [];
    /** @var list<array{int, int, string, string, list<int>, string}> */
    private array $changedPermissions = [];
    /** @var list<array{int, string, array<int, string>, array<string, mixed>}> */
    private array $applied = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(1, 'admin');

        $console = new class (fn(): ?Actor => $this->actor) implements AuthenticatedSession, ConsoleAccess {
            /** @param \Closure(): ?Actor $actor */
            public function __construct(private readonly \Closure $actor) {}

            public function consoleActor(): ?Actor
            {
                return ($this->actor)();
            }

            public function canManageDevices(Actor $actor): bool
            {
                return true;
            }
        };
        $container->set(ConsoleAccess::class, $console);

        $realms = $this->createMock(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturnCallback(function (int $actorId, int $realm, bool $includeGroups = true): bool {
            if ($actorId !== 1) {
                return false;
            }
            if ($realm === 8) {
                return true;
            }
            if ($realm === 1) {
                return $this->directRealm1 || ($includeGroups && $this->groupOnlyRealm1);
            }

            return false;
        });
        $container->set(RealmAccessChecker::class, $realms);

        $gateway = $this->createMock(UserAdminGateway::class);
        $gateway->method('find')->willReturnCallback(function (int $actorId, int $id, string $tab, array $filters): array {
            if ($id === 999) {
                throw new UserAdminNotFound('User not found.');
            }

            return [
                'id' => $id,
                'current_tab' => $tab,
                'username' => $id === 0 ? '' : 'operator_<bob>',
                'full_name' => $id === 0 ? '' : 'Bob <Ops>',
                'email_address' => 'bob@example.test',
                'realm' => $this->storedRealm,
                'enabled' => true,
                'locked' => false,
                'has_password' => $id > 0,
                'must_change_password' => false,
                'password_change' => true,
                'graph_settings' => true,
                'show_tree' => true,
                'show_list' => true,
                'show_preview' => true,
                'login_opts' => 1,
                'is_primary_admin' => false,
                'is_template_account' => false,
                'auth_realms' => [0 => 'Local', 2 => 'Web Basic', 3 => 'LDAP'],
                'revision' => $id === 0 ? '' : self::REVISION,
                'realm_sections' => [
                    ['title' => 'System Administration', 'items' => [['id' => 8, 'label' => 'Console Access', 'checked' => true]]],
                ],
                'permission_items' => [
                    ['id' => 12, 'name' => 'Core <Router>', 'detail' => '10.0.0.1', 'associated' => false, 'effective' => 'Granted'],
                ],
                'has_next_items' => ($filters['page'] ?? 1) === 1,
                'policy_column' => $tab === 'permsg' ? 'policy_graphs' : '',
                'policy_value' => 1,
                'setting_sections' => [
                    ['key' => 'general', 'title' => 'General', 'fields' => [
                        ['name' => 'selected_theme', 'label' => 'Theme', 'kind' => 'select', 'value' => 'modern', 'max_length' => 32, 'choices' => ['modern' => 'Modern'], 'items' => []],
                        ['name' => 'thumbnail_sections', 'label' => 'Thumbnail Sections', 'kind' => 'checkbox_group', 'value' => '', 'max_length' => 255, 'choices' => [], 'items' => [
                            ['name' => 'thumbnail_section_preview', 'label' => 'Preview Mode', 'checked' => true],
                            ['name' => 'thumbnail_section_tree_2', 'label' => 'Tree View', 'checked' => false],
                        ]],
                        ['name' => 'day_shift_start', 'label' => 'Start of Daily Shift', 'kind' => 'text', 'value' => '07:00', 'max_length' => 5, 'choices' => [], 'items' => []],
                    ]],
                ],
            ];
        });
        $gateway->method('saveGeneral')->willReturnCallback(function (int $actorId, int $id, array $data, ?string $rev): int {
            if ($this->conflict) {
                throw new UserAdminConflict('Stale user.');
            }
            if (($data['password'] ?? '') !== ($data['password_confirm'] ?? '')) {
                throw new UserAdminRejected('Your passwords do not match.', 'password_confirm');
            }
            $this->savedGeneral[] = [$actorId, $id, $data, $rev];

            return $id === 0 ? 15 : $id;
        });
        $gateway->method('saveRealms')->willReturnCallback(function (int $actorId, int $id, array $realmIds, string $rev): void {
            $this->savedRealms[] = [$actorId, $id, $realmIds, $rev];
        });
        $gateway->method('updatePolicy')->willReturnCallback(function (int $actorId, int $id, string $col, int $val, string $rev): void {
            $this->updatedPolicies[] = [$actorId, $id, $col, $val, $rev];
        });
        $gateway->method('changePermissions')->willReturnCallback(function (int $actorId, int $id, string $kind, string $op, array $items, string $rev): void {
            $this->changedPermissions[] = [$actorId, $id, $kind, $op, $items, $rev];
        });
        $gateway->method('select')->willReturn([
            'items' => [['id' => 7, 'name' => 'operator_<bob>', 'revision' => self::REVISION]],
            'realms' => [0 => 'Local', 3 => 'LDAP'],
            'template_users' => [4 => 'guest_template'],
        ]);
        $gateway->method('apply')->willReturnCallback(function (int $actorId, string $op, array $revs, array $opts): array {
            if ($op === 'delete' && isset($revs[1])) {
                throw new UserAdminRejected('You are not allowed to delete the current login account.');
            }
            $this->applied[] = [$actorId, $op, $revs, $opts];

            return $op === 'disable' ? [['id' => 7, 'name' => 'operator_<bob>', 'message' => 'You are not allowed to disable the current login account.']] : [];
        });
        $container->set(UserAdminGateway::class, $gateway);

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
        $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/']);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAuthenticationAndDirectOnlyRealmOneEnforcement(): void
    {
        $this->actor = null;
        self::assertSame(401, $this->request('GET', '/administration/users/new')->getStatusCode());

        $this->actor = new Actor(1, 'admin');
        $this->directRealm1 = false;
        $this->groupOnlyRealm1 = true;
        self::assertSame(403, $this->request('GET', '/administration/users/new')->getStatusCode());
        self::assertSame(403, $this->request('GET', '/administration/users/7/edit')->getStatusCode());
        self::assertSame(403, $this->request('GET', '/administration/users/actions/delete?ids[]=7')->getStatusCode());
    }

    public function testCreateEditSecretMaskingPermissionsAndConflictHandling(): void
    {
        self::assertSame(404, $this->request('GET', '/administration/users/999/edit')->getStatusCode());
        self::assertSame(400, $this->request('GET', '/administration/users/7/edit?saved[]=1')->getStatusCode());
        self::assertSame(400, $this->request('GET', '/administration/users/7/edit?tab=permsg&filter=bad%00byte')->getStatusCode());

        $edit = $this->request('GET', '/administration/users/7/edit');
        self::assertSame(200, $edit->getStatusCode());
        $html = (string) $edit->getContent();
        self::assertStringContainsString('operator_&lt;bob&gt;', $html);
        self::assertStringContainsString('Leave Password blank to keep the stored password.', $html);
        $token = $this->extractToken($html, '/administration/users/7/edit');

        // Mismatched passwords return 422 without leaking password values.
        $mismatch = $this->request('POST', '/administration/users/7/edit', [
            '_token' => $token,
            'revision' => self::REVISION,
            'username' => 'operator_bob',
            'full_name' => 'Bob Ops',
            'email_address' => 'bob@example.test',
            'password' => 'SecretPass!123',
            'password_confirm' => 'Different!123',
            'realm' => '0',
            'enabled' => 'on',
            'password_change' => 'on',
            'login_opts' => '1',
        ]);
        self::assertSame(422, $mismatch->getStatusCode());
        self::assertStringNotContainsString('SecretPass!123', (string) $mismatch->getContent());

        // Valid save redirects 303.
        $saved = $this->request('POST', '/administration/users/7/edit', [
            '_token' => $token,
            'revision' => self::REVISION,
            'username' => 'operator_bob',
            'full_name' => 'Bob Ops',
            'email_address' => 'bob@example.test',
            'password' => '',
            'password_confirm' => '',
            'realm' => '0',
            'enabled' => 'on',
            'password_change' => 'on',
            'login_opts' => '2',
        ]);
        self::assertSame(303, $saved->getStatusCode());
        self::assertSame('/administration/users/7/edit?tab=general&saved=1', $saved->headers->get('Location'));
        self::assertStringContainsString('<div class="messageBox"><output>User saved.</output></div>', (string) $this->request('GET', '/administration/users/7/edit?tab=general&saved=1')->getContent());

        // A save without the realm field keeps the stored realm.
        $this->storedRealm = 3;
        self::assertSame(303, $this->request('POST', '/administration/users/7/edit', [
            '_token' => $token,
            'revision' => self::REVISION,
            'username' => 'operator_bob',
            'login_opts' => '1',
        ])->getStatusCode());
        self::assertSame([0, 3], array_column(array_column($this->savedGeneral, 2), 'realm'));
        $this->storedRealm = 0;

        // Stale revision returns 409.
        $this->conflict = true;
        $stale = $this->request('POST', '/administration/users/7/edit', [
            '_token' => $token,
            'revision' => self::REVISION,
            'username' => 'operator_bob',
            'realm' => '0',
            'login_opts' => '1',
        ]);
        self::assertSame(409, $stale->getStatusCode());
        $this->conflict = false;

        // Realms and Graph Permissions tabs.
        $realmsPage = $this->request('GET', '/administration/users/7/edit?tab=realms');
        self::assertSame(200, $realmsPage->getStatusCode());
        $permsToken = $this->extractToken((string) $realmsPage->getContent(), '/administration/users/7/permissions');

        $saveRealms = $this->request('POST', '/administration/users/7/permissions', [
            '_token' => $permsToken,
            'revision' => self::REVISION,
            'section' => 'realms',
            'tab' => 'realms',
            'realms' => ['8', '20'],
        ]);
        self::assertSame(303, $saveRealms->getStatusCode());
        self::assertSame([[1, 7, [8, 20], self::REVISION]], $this->savedRealms);

        $graphPerms = $this->request('GET', '/administration/users/7/edit?tab=permsg');
        self::assertSame(200, $graphPerms->getStatusCode());
        self::assertStringContainsString('Core &lt;Router&gt;', (string) $graphPerms->getContent());
        self::assertStringContainsString('page=2', (string) $graphPerms->getContent());

        $graphPermsPage2 = $this->request('GET', '/administration/users/7/edit?tab=permsg&page=2');
        self::assertSame(200, $graphPermsPage2->getStatusCode());
        self::assertStringContainsString('page=1', (string) $graphPermsPage2->getContent());

        $settingsPage = $this->request('GET', '/administration/users/7/edit?tab=settings');
        self::assertSame(200, $settingsPage->getStatusCode());
        self::assertStringContainsString('name="settings[thumbnail_section_preview]"', (string) $settingsPage->getContent());
        self::assertStringContainsString('name="settings[day_shift_start]"', (string) $settingsPage->getContent());

        $policyRes = $this->request('POST', '/administration/users/7/permissions', [
            '_token' => $permsToken,
            'revision' => self::REVISION,
            'section' => 'policy',
            'tab' => 'permsg',
            'policy_column' => 'policy_graphs',
            'policy_value' => '2',
        ]);
        self::assertSame(303, $policyRes->getStatusCode());
        self::assertSame([[1, 7, 'policy_graphs', 2, self::REVISION]], $this->updatedPolicies);

        $itemRes = $this->request('POST', '/administration/users/7/permissions', [
            '_token' => $permsToken,
            'revision' => self::REVISION,
            'section' => 'items',
            'tab' => 'permsg',
            'perm_kind' => 'graphs',
            'operation' => 'add',
            'item_ids' => ['12'],
        ]);
        self::assertSame(303, $itemRes->getStatusCode());
        self::assertSame([[1, 7, 'graphs', 'add', [12], self::REVISION]], $this->changedPermissions);
    }

    public function testBulkActionsLegacyRedirectsAndFrenchLocale(): void
    {
        self::assertSame(400, $this->request('GET', '/administration/users/actions/copy?ids[]=7&ids[]=8')->getStatusCode());

        $copyConfirm = $this->request('GET', '/administration/users/actions/copy?ids[]=7');
        self::assertSame(200, $copyConfirm->getStatusCode());
        $actionToken = $this->extractToken((string) $copyConfirm->getContent(), '/administration/users/actions/copy');

        $copied = $this->request('POST', '/administration/users/actions/copy', [
            '_token' => $actionToken,
            'ids' => ['7'],
            'revisions' => ['7' => self::REVISION],
            'new_username' => 'bob_copy',
            'new_fullname' => 'Bob Copy',
            'new_realm' => '0',
        ]);
        self::assertSame(303, $copied->getStatusCode());
        self::assertSame('/administration/users', $copied->headers->get('Location'));

        // Accounts that the action skipped are named, with the reason, instead of returning to the list.
        $partial = $this->request('POST', '/administration/users/actions/disable', [
            '_token' => $actionToken,
            'ids' => ['7', '8'],
            'revisions' => ['7' => self::REVISION, '8' => self::REVISION],
        ]);
        self::assertSame(200, $partial->getStatusCode());
        $html = (string) $partial->getContent();
        self::assertStringContainsString('<p><output>The other selected Users were changed. These Users were skipped:</output></p>', $html);
        self::assertStringContainsString('operator_&lt;bob&gt; (#7): You are not allowed to disable the current login account.', $html);
        self::assertStringNotContainsString('name="revisions[', $html);
        self::assertSame(['copy', 'disable'], array_column($this->applied, 1));

        // Legacy URL forwarding & refusals.
        self::assertSame('/administration/users', $this->request('GET', '/administration/users/legacy')->headers->get('Location'));
        self::assertSame('/administration/users?rows=50&page=2&sort_column=name&sort_direction=DESC', $this->request('GET', '/administration/users/legacy?page=2&rows=50&sort_column=username&sort_direction=DESC')->headers->get('Location'));
        self::assertSame('/administration/users?filter=bob&group=5&login=6&realm=3', $this->request('GET', '/administration/users/legacy?filter=bob&group=5&realm=3&login=6&header=false')->headers->get('Location'));
        self::assertSame('/administration/users/new', $this->request('GET', '/administration/users/legacy?action=user_edit')->headers->get('Location'));
        self::assertSame('/administration/users/7/edit?tab=realms', $this->request('GET', '/administration/users/legacy?action=user_edit&id=7&tab=realms')->headers->get('Location'));
        self::assertSame(405, $this->request('GET', '/administration/users/legacy?update_policy=1&id=7')->getStatusCode());
        self::assertSame(405, $this->request('GET', '/administration/users/legacy?action=perm_remove')->getStatusCode());
        self::assertSame(409, $this->request('POST', '/administration/users/legacy', ['action' => 'save', 'save_component_user' => '1'])->getStatusCode());

        $this->preferredLocale = 'fr-FR';
        $fr = $this->request('GET', '/administration/users/new', [], ['Cacti' => 'test-session-cookie-value-123456']);
        self::assertSame(200, $fr->getStatusCode());
        self::assertStringContainsString('Gestion des utilisateurs [nouveau]', (string) $fr->getContent());
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, string> $cookies
     */
    private function request(string $method, string $uri, array $parameters = [], array $cookies = []): Response
    {
        $server = ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test'];
        if ($method === 'POST') {
            $server['HTTP_ORIGIN'] = 'https://example.test';
            $server['HTTP_SEC_FETCH_SITE'] = 'same-origin';
        }
        $request = Request::create('https://example.test' . $uri, $method, $parameters, $cookies, [], $server);

        return $this->kernel->handle($request);
    }

    private function extractToken(string $html, string $formAction): string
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
