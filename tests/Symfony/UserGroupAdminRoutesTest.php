<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\UserGroupAdminRoutes;

use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Domain\UserGroupConflict;
use Kadupul\IdentityAccess\Domain\UserGroupNotFound;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = '2222222222222222222222222222222222222222222222222222222222222222';

beforeEach(function (): void {
    $this->actor = null;
    $this->directRealm1 = true;
    $this->groupOnlyRealm1 = false;
    $this->conflict = false;
    $this->preferredLocale = null;
    $this->savedGeneral = [];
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

    $gateway = $this->createMock(UserGroupGateway::class);
    $gateway->method('find')->willReturnCallback(function (int $actorId, int $id, string $tab, array $filters): array {
        if ($id === 999) {
            throw new UserGroupNotFound('User Group not found.');
        }

        return [
            'id' => $id,
            'current_tab' => $tab,
            'name' => $id === 0 ? '' : 'NOC <Team>',
            'description' => 'Network Operations',
            'enabled' => true,
            'graph_settings' => true,
            'show_tree' => '2',
            'show_list' => '1',
            'show_preview' => '1',
            'login_opts' => 4,
            'revision' => $id === 0 ? '' : REVISION,
            'realm_sections' => [
                ['title' => 'General', 'items' => [['id' => 8, 'label' => 'Console Access', 'checked' => true]]],
            ],
            'permission_items' => [
                ['id' => 19, 'name' => 'alice', 'detail' => 'Alice <Ops>', 'associated' => true, 'effective' => 'Member'],
            ],
            'has_next_items' => ($filters['page'] ?? 1) === 1,
            'policy_column' => $tab === 'permsd' ? 'policy_hosts' : '',
            'policy_value' => 1,
            'setting_sections' => [
                ['key' => 'thumbnail', 'title' => 'Thumbnails', 'fields' => [
                    ['name' => 'thumbnail_sections', 'label' => 'Thumbnail Sections', 'kind' => 'checkbox_group', 'value' => '', 'max_length' => 255, 'choices' => [], 'items' => [
                        ['name' => 'thumbnail_section_preview', 'label' => 'Preview Mode', 'checked' => true],
                    ]],
                ]],
            ],
        ];
    });
    $gateway->method('saveGeneral')->willReturnCallback(function (int $actorId, int $id, array $data, ?string $rev): int {
        if ($this->conflict) {
            throw new UserGroupConflict('Stale group.');
        }
        $this->savedGeneral[] = [$actorId, $id, $data, $rev];

        return $id === 0 ? 9 : $id;
    });
    $gateway->method('changePermissions')->willReturnCallback(function (int $actorId, int $id, string $kind, string $op, array $items, string $rev): void {
        $this->changedPermissions[] = [$actorId, $id, $kind, $op, $items, $rev];
    });
    $gateway->method('select')->willReturn([
        ['id' => 5, 'name' => 'NOC <Team>', 'revision' => REVISION],
    ]);
    $gateway->method('apply')->willReturnCallback(function (int $actorId, string $op, array $revs, string $prefix): void {
        $this->applied[] = [$actorId, $op, $revs, $prefix];
    });
    $container->set(UserGroupGateway::class, $gateway);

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
    expect(request('GET', '/administration/user-groups/new')->getStatusCode())->toBe(401);

    $this->actor = new Actor(1, 'admin');
    $this->directRealm1 = false;
    $this->groupOnlyRealm1 = true;
    expect(request('GET', '/administration/user-groups/new')->getStatusCode())->toBe(403)
        ->and(request('GET', '/administration/user-groups/5/edit')->getStatusCode())->toBe(403)
        ->and(request('GET', '/administration/user-groups/actions/delete?ids[]=5')->getStatusCode())->toBe(403);
});

test('create edit members permissions bulk copy legacy and french locale', function (): void {
    expect(request('GET', '/administration/user-groups/999/edit')->getStatusCode())->toBe(404);

    $edit = request('GET', '/administration/user-groups/5/edit');
    expect($edit->getStatusCode())->toBe(200);
    $html = (string) $edit->getContent();
    expect($html)->toContain('NOC &lt;Team&gt;');
    $token = extractToken($html, '/administration/user-groups/5/edit');

    $saved = request('POST', '/administration/user-groups/5/edit', [
        '_token' => $token,
        'revision' => REVISION,
        'name' => 'NOC_Operators',
        'description' => 'Core NOC Group',
        'enabled' => 'on',
        'graph_settings' => 'on',
        'show_tree' => '2',
        'show_list' => '1',
        'show_preview' => '1',
        'login_opts' => '4',
    ]);
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/administration/user-groups/5/edit?tab=general&saved=1')
        ->and((string) request('GET', '/administration/user-groups/5/edit?tab=general&saved=1')->getContent())->toContain('<div class="messageBox"><output>User Group saved.</output></div>');

    $this->conflict = true;
    expect(request('POST', '/administration/user-groups/5/edit', [
        '_token' => $token,
        'revision' => REVISION,
        'name' => 'NOC_Operators',
        'description' => 'Core NOC Group',
        'show_tree' => '1',
        'show_list' => '1',
        'show_preview' => '1',
        'login_opts' => '1',
    ])->getStatusCode())->toBe(409);
    $this->conflict = false;

    // Members tab.
    expect(request('GET', '/administration/user-groups/5/edit?saved[]=1')->getStatusCode())->toBe(400)
        ->and(request('GET', '/administration/user-groups/5/edit?tab=members&filter=bad%00byte')->getStatusCode())->toBe(400);
    $members = request('GET', '/administration/user-groups/5/edit?tab=members');
    expect($members->getStatusCode())->toBe(200)
        ->and((string) $members->getContent())->toContain('Alice &lt;Ops&gt;')
        ->and((string) $members->getContent())->toContain('page=2');

    $groupSettings = request('GET', '/administration/user-groups/5/edit?tab=settings');
    expect($groupSettings->getStatusCode())->toBe(200)
        ->and((string) $groupSettings->getContent())->toContain('name="settings[thumbnail_section_preview]"');
    $permsToken = extractToken((string) $members->getContent(), '/administration/user-groups/5/permissions');

    $memberAdd = request('POST', '/administration/user-groups/5/permissions', [
        '_token' => $permsToken,
        'revision' => REVISION,
        'section' => 'items',
        'tab' => 'members',
        'perm_kind' => 'members',
        'operation' => 'add',
        'item_ids' => ['19'],
    ]);
    expect($memberAdd->getStatusCode())->toBe(303)
        ->and($this->changedPermissions)->toBe([[1, 5, 'members', 'add', [19], REVISION]]);

    // Bulk Copy validates 20-char limit (including suffix).
    $copyPage = request('GET', '/administration/user-groups/actions/copy?ids[]=5');
    expect($copyPage->getStatusCode())->toBe(200);
    $actionToken = extractToken((string) $copyPage->getContent(), '/administration/user-groups/actions/copy');

    $copied = request('POST', '/administration/user-groups/actions/copy', [
        '_token' => $actionToken,
        'ids' => ['5'],
        'revisions' => ['5' => REVISION],
        'group_prefix' => 'NOC Copy',
    ]);
    expect($copied->getStatusCode())->toBe(303)
        ->and($copied->headers->get('Location'))->toBe('/administration/user-groups');

    // Legacy URL forwarding & refusals.
    expect(request('GET', '/administration/user-groups/legacy')->headers->get('Location'))->toBe('/administration/user-groups')
        ->and(request('GET', '/administration/user-groups/legacy?page=2&rows=50&sort_column=policy_graphs&sort_direction=DESC')->headers->get('Location'))->toBe('/administration/user-groups?rows=50&page=2&sort_column=graph_policy&sort_direction=DESC')
        ->and(request('GET', '/administration/user-groups/legacy?action=edit')->headers->get('Location'))->toBe('/administration/user-groups/new')
        ->and(request('GET', '/administration/user-groups/legacy?action=edit&id=5&tab=members')->headers->get('Location'))->toBe('/administration/user-groups/5/edit?tab=members')
        ->and(request('GET', '/administration/user-groups/legacy?update_policy=1&id=5')->getStatusCode())->toBe(405)
        ->and(request('GET', '/administration/user-groups/legacy?action=perm_remove')->getStatusCode())->toBe(405)
        ->and(request('POST', '/administration/user-groups/legacy', ['action' => 'save', 'save_component_group' => '1'])->getStatusCode())->toBe(409);

    $this->preferredLocale = 'fr-FR';
    $fr = request('GET', '/administration/user-groups/new', [], ['Cacti' => 'test-session-cookie-value-123456']);
    expect($fr->getStatusCode())->toBe(200)
        ->and((string) $fr->getContent())->toContain('Gestion des groupes d’utilisateurs [nouveau]');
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
