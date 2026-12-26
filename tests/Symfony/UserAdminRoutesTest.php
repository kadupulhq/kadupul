<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\UserAdminRoutes;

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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = '1111111111111111111111111111111111111111111111111111111111111111';

beforeEach(function (): void {
    $this->actor = null;
    $this->directRealm1 = true;
    $this->groupOnlyRealm1 = false;
    $this->conflict = false;
    $this->storedRealm = 0;
    $this->preferredLocale = null;
    $this->savedGeneral = [];
    $this->savedRealms = [];
    $this->updatedPolicies = [];
    $this->changedPermissions = [];
    $this->applied = [];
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
            'revision' => $id === 0 ? '' : REVISION,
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
        'items' => [['id' => 7, 'name' => 'operator_<bob>', 'revision' => REVISION]],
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
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('authentication and direct only realm one enforcement', function (): void {
    $this->actor = null;
    expect(request('GET', '/administration/users/new')->getStatusCode())->toBe(401);

    $this->actor = new Actor(1, 'admin');
    $this->directRealm1 = false;
    $this->groupOnlyRealm1 = true;
    expect(request('GET', '/administration/users/new')->getStatusCode())->toBe(403)
        ->and(request('GET', '/administration/users/7/edit')->getStatusCode())->toBe(403)
        ->and(request('GET', '/administration/users/actions/delete?ids[]=7')->getStatusCode())->toBe(403);
});

test('create edit secret masking permissions and conflict handling', function (): void {
    expect(request('GET', '/administration/users/999/edit')->getStatusCode())->toBe(404)
        ->and(request('GET', '/administration/users/7/edit?saved[]=1')->getStatusCode())->toBe(400)
        ->and(request('GET', '/administration/users/7/edit?tab=permsg&filter=bad%00byte')->getStatusCode())->toBe(400);

    $edit = request('GET', '/administration/users/7/edit');
    expect($edit->getStatusCode())->toBe(200);
    $html = (string) $edit->getContent();
    expect($html)->toContain('operator_&lt;bob&gt;')
        ->toContain('Leave Password blank to keep the stored password.');
    $token = extractToken($html, '/administration/users/7/edit');

    // Mismatched passwords return 422 without leaking password values.
    $mismatch = request('POST', '/administration/users/7/edit', [
        '_token' => $token,
        'revision' => REVISION,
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
    expect($mismatch->getStatusCode())->toBe(422)
        ->and((string) $mismatch->getContent())->not->toContain('SecretPass!123');

    // Valid save redirects 303.
    $saved = request('POST', '/administration/users/7/edit', [
        '_token' => $token,
        'revision' => REVISION,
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
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/administration/users/7/edit?tab=general&saved=1')
        ->and((string) request('GET', '/administration/users/7/edit?tab=general&saved=1')->getContent())->toContain('<div class="messageBox"><output>User saved.</output></div>');

    // A save without the realm field keeps the stored realm.
    $this->storedRealm = 3;
    expect(request('POST', '/administration/users/7/edit', [
        '_token' => $token,
        'revision' => REVISION,
        'username' => 'operator_bob',
        'login_opts' => '1',
    ])->getStatusCode())->toBe(303)
        ->and(array_column(array_column($this->savedGeneral, 2), 'realm'))->toBe([0, 3]);
    $this->storedRealm = 0;

    // Stale revision returns 409.
    $this->conflict = true;
    $stale = request('POST', '/administration/users/7/edit', [
        '_token' => $token,
        'revision' => REVISION,
        'username' => 'operator_bob',
        'realm' => '0',
        'login_opts' => '1',
    ]);
    expect($stale->getStatusCode())->toBe(409);
    $this->conflict = false;

    // Realms and Graph Permissions tabs.
    $realmsPage = request('GET', '/administration/users/7/edit?tab=realms');
    expect($realmsPage->getStatusCode())->toBe(200);
    $permsToken = extractToken((string) $realmsPage->getContent(), '/administration/users/7/permissions');

    $saveRealms = request('POST', '/administration/users/7/permissions', [
        '_token' => $permsToken,
        'revision' => REVISION,
        'section' => 'realms',
        'tab' => 'realms',
        'realms' => ['8', '20'],
    ]);
    expect($saveRealms->getStatusCode())->toBe(303)
        ->and($this->savedRealms)->toBe([[1, 7, [8, 20], REVISION]]);

    $graphPerms = request('GET', '/administration/users/7/edit?tab=permsg');
    expect($graphPerms->getStatusCode())->toBe(200)
        ->and((string) $graphPerms->getContent())->toContain('Core &lt;Router&gt;')
        ->and((string) $graphPerms->getContent())->toContain('page=2');

    $graphPermsPage2 = request('GET', '/administration/users/7/edit?tab=permsg&page=2');
    expect($graphPermsPage2->getStatusCode())->toBe(200)
        ->and((string) $graphPermsPage2->getContent())->toContain('page=1');

    $settingsPage = request('GET', '/administration/users/7/edit?tab=settings');
    expect($settingsPage->getStatusCode())->toBe(200)
        ->and((string) $settingsPage->getContent())->toContain('name="settings[thumbnail_section_preview]"')
        ->and((string) $settingsPage->getContent())->toContain('name="settings[day_shift_start]"');

    $policyRes = request('POST', '/administration/users/7/permissions', [
        '_token' => $permsToken,
        'revision' => REVISION,
        'section' => 'policy',
        'tab' => 'permsg',
        'policy_column' => 'policy_graphs',
        'policy_value' => '2',
    ]);
    expect($policyRes->getStatusCode())->toBe(303)
        ->and($this->updatedPolicies)->toBe([[1, 7, 'policy_graphs', 2, REVISION]]);

    $itemRes = request('POST', '/administration/users/7/permissions', [
        '_token' => $permsToken,
        'revision' => REVISION,
        'section' => 'items',
        'tab' => 'permsg',
        'perm_kind' => 'graphs',
        'operation' => 'add',
        'item_ids' => ['12'],
    ]);
    expect($itemRes->getStatusCode())->toBe(303)
        ->and($this->changedPermissions)->toBe([[1, 7, 'graphs', 'add', [12], REVISION]]);
});

test('bulk actions legacy redirects and french locale', function (): void {
    expect(request('GET', '/administration/users/actions/copy?ids[]=7&ids[]=8')->getStatusCode())->toBe(400);

    $copyConfirm = request('GET', '/administration/users/actions/copy?ids[]=7');
    expect($copyConfirm->getStatusCode())->toBe(200);
    $actionToken = extractToken((string) $copyConfirm->getContent(), '/administration/users/actions/copy');

    $copied = request('POST', '/administration/users/actions/copy', [
        '_token' => $actionToken,
        'ids' => ['7'],
        'revisions' => ['7' => REVISION],
        'new_username' => 'bob_copy',
        'new_fullname' => 'Bob Copy',
        'new_realm' => '0',
    ]);
    expect($copied->getStatusCode())->toBe(303)
        ->and($copied->headers->get('Location'))->toBe('/administration/users');

    // Accounts that the action skipped are named, with the reason, instead of returning to the list.
    $partial = request('POST', '/administration/users/actions/disable', [
        '_token' => $actionToken,
        'ids' => ['7', '8'],
        'revisions' => ['7' => REVISION, '8' => REVISION],
    ]);
    expect($partial->getStatusCode())->toBe(200);
    $html = (string) $partial->getContent();
    expect($html)->toContain('<p><output>The other selected Users were changed. These Users were skipped:</output></p>')
        ->toContain('operator_&lt;bob&gt; (#7): You are not allowed to disable the current login account.')
        ->not->toContain('name="revisions[')
        ->and(array_column($this->applied, 1))->toBe(['copy', 'disable']);

    // Legacy URL forwarding & refusals.
    expect(request('GET', '/administration/users/legacy')->headers->get('Location'))->toBe('/administration/users')
        ->and(request('GET', '/administration/users/legacy?page=2&rows=50&sort_column=username&sort_direction=DESC')->headers->get('Location'))->toBe('/administration/users?rows=50&page=2&sort_column=name&sort_direction=DESC')
        ->and(request('GET', '/administration/users/legacy?filter=bob&group=5&realm=3&login=6&header=false')->headers->get('Location'))->toBe('/administration/users?filter=bob&group=5&login=6&realm=3')
        ->and(request('GET', '/administration/users/legacy?action=user_edit')->headers->get('Location'))->toBe('/administration/users/new')
        ->and(request('GET', '/administration/users/legacy?action=user_edit&id=7&tab=realms')->headers->get('Location'))->toBe('/administration/users/7/edit?tab=realms')
        ->and(request('GET', '/administration/users/legacy?update_policy=1&id=7')->getStatusCode())->toBe(405)
        ->and(request('GET', '/administration/users/legacy?action=perm_remove')->getStatusCode())->toBe(405)
        ->and(request('POST', '/administration/users/legacy', ['action' => 'save', 'save_component_user' => '1'])->getStatusCode())->toBe(409);

    $this->preferredLocale = 'fr-FR';
    $fr = request('GET', '/administration/users/new', [], ['Cacti' => 'test-session-cookie-value-123456']);
    expect($fr->getStatusCode())->toBe(200)
        ->and((string) $fr->getContent())->toContain('Gestion des utilisateurs [nouveau]');
});

/**
 * @param array<string, mixed> $parameters
 * @param array<string, string> $cookies
 */
function request(string $method, string $uri, array $parameters = [], array $cookies = []): Response
{
    $server = ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test'];
    if ($method === 'POST') {
        $server['HTTP_ORIGIN'] = 'https://example.test';
        $server['HTTP_SEC_FETCH_SITE'] = 'same-origin';
    }
    $request = Request::create('https://example.test' . $uri, $method, $parameters, $cookies, [], $server);

    return test()->kernel->handle($request);
}

function extractToken(string $html, string $formAction): string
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
