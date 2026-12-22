<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Renders the user or group Graph Perms tab, or the tree items editor, through
// the real kernel, route and Twig template. Admission and stored rows are
// supplied here. Permission reasons come from the real get_permission_string().

use Kadupul\Graphing\Application\Command\TreeNodeOperation;
use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeNodeEditor;
use Kadupul\Graphing\Application\Port\TreeSaved;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Domain\Tree\GraphTree;
use Kadupul\Graphing\Domain\Tree\TreeBulkOperation;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Contract\Actor;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require $root . '/include/vendor/autoload.php';
require_once $root . '/tests/Helpers/PhpSource.php';
require_once $root . '/bin/worker-graph-access.php';
$page = $argv[1] ?? '';
$names = json_decode($argv[2] ?? '', true, 4, JSON_THROW_ON_ERROR);

function read_config_option(string $name): int { return 4; }
function read_user_setting(mixed ...$arguments): bool { return false; }
function get_request_var(string $name): string { return ''; }
function __(string $message, mixed ...$arguments): string { return $arguments === [] ? $message : vsprintf($message, $arguments); }
function __esc(string $message, mixed ...$arguments): string { return htmlspecialchars(__($message, ...$arguments), ENT_QUOTES); }
eval(test_php_function_source((string) file_get_contents($root . '/lib/auth.php'), 'get_permission_string'));

$permissions = static function (string $tab) use ($names): array {
    if ($tab !== 'permsg') { throw new LogicException('Only the Graph Perms tab is rendered.'); }
    // Each group allows the graph and denies its template, so only "Graph" grants.
    $policies = array_map(static fn(string $name): array => ['id' => 5, 'type' => 'group', 'name' => $name, 'policy_graphs' => 1, 'policy_hosts' => 2, 'policy_graph_templates' => 2], $names);
    $graph = ['disabled' => ''];
    $access = Kadupul\LegacyWorker\graph_access_text(get_permission_string($graph, $policies));

    return [
        'permission_items' => [['id' => 41, 'name' => $names[0], 'detail' => $names[0], 'associated' => false] + $access],
        'current_tab' => $tab, 'has_next_items' => false, 'policy_column' => 'policy_graphs', 'policy_value' => 1,
        'revision' => str_repeat('a', 64), 'realm_sections' => [], 'setting_sections' => [], 'enabled' => true, 'graph_settings' => true,
        'login_opts' => 1,
    ];
};

$kernel = new Kadupul\Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$container->set(Kadupul\IdentityAccess\Contract\ConsoleAccess::class, new class implements Kadupul\IdentityAccess\Application\Port\AuthenticatedSession, Kadupul\IdentityAccess\Contract\ConsoleAccess {
    public function consoleActor(): ?Actor { return new Actor(42, 'fixture'); }
    public function canManageDevices(Actor $actor): bool { return true; }
});
$container->set(RealmAccessChecker::class, new class implements RealmAccessChecker {
    public function hasRealm(int $actorId, int $realmId, bool $includeGroups = true): bool { return $actorId === 42 && in_array($realmId, [1, 4, 8], true); }
});
$container->set(Kadupul\Platform\Contract\LegacyConfiguration::class, new class implements Kadupul\Platform\Contract\LegacyConfiguration {
    public function values(): array { return ['collector_id' => 1, 'url_path' => '/']; }
});
$container->set(Kadupul\Platform\Contract\DatabaseConnection::class, new class implements Kadupul\Platform\Contract\DatabaseConnection {
    private PDO $database;
    public function __construct()
    {
        $this->database = new PDO('sqlite::memory:');
        $this->database->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
        $this->database->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $this->database->exec('CREATE TABLE plugin_config (id INTEGER, directory TEXT)');
    }
    public function get(): PDO { return $this->database; }
});
if ($page === 'user') {
    $container->set(UserAdminGateway::class, new class ($permissions) implements UserAdminGateway {
        public function __construct(private Closure $permissions) {}
        public function find(int $actorId, int $id, string $tab = 'general', array $filters = []): array
        {
            return ($this->permissions)($tab) + [
                'id' => $id, 'username' => 'fixture', 'full_name' => 'Fixture', 'email_address' => '', 'realm' => 0, 'locked' => false,
                'has_password' => true, 'must_change_password' => false, 'password_change' => true, 'show_tree' => true, 'show_list' => true,
                'show_preview' => true, 'is_primary_admin' => false, 'is_template_account' => false, 'auth_realms' => [0 => 'Local'],
            ];
        }
        public function saveGeneral(int $actorId, int $id, array $data, ?string $expectedRevision): int { throw new LogicException('Rendering never saves.'); }
        public function saveRealms(int $actorId, int $id, array $realmIds, string $expectedRevision): void { throw new LogicException('Rendering never saves.'); }
        public function saveSettings(int $actorId, int $id, array $settings, string $expectedRevision): void { throw new LogicException('Rendering never saves.'); }
        public function updatePolicy(int $actorId, int $id, string $policyColumn, int $policyValue, string $expectedRevision): void { throw new LogicException('Rendering never saves.'); }
        public function changePermissions(int $actorId, int $id, string $permKind, string $operation, array $itemIds, string $expectedRevision): void { throw new LogicException('Rendering never saves.'); }
        public function submitPluginForm(int $actorId, int $id, array $query, array $post): void { throw new LogicException('Rendering never saves.'); }
        public function select(int $actorId, string $operation, array $ids): array { throw new LogicException('Not read by the edit page.'); }
        public function apply(int $actorId, string $operation, array $revisions, array $options = []): array { throw new LogicException('Rendering never applies.'); }
    });
} elseif ($page === 'group') {
    $container->set(UserGroupGateway::class, new class ($permissions) implements UserGroupGateway {
        public function __construct(private Closure $permissions) {}
        public function find(int $actorId, int $id, string $tab = 'general', array $filters = []): array
        {
            return ($this->permissions)($tab) + ['id' => $id, 'name' => 'Fixture', 'description' => '', 'show_tree' => '1', 'show_list' => '1', 'show_preview' => '1'];
        }
        public function saveGeneral(int $actorId, int $id, array $data, ?string $expectedRevision): int { throw new LogicException('Rendering never saves.'); }
        public function saveRealms(int $actorId, int $id, array $realmIds, string $expectedRevision): void { throw new LogicException('Rendering never saves.'); }
        public function saveSettings(int $actorId, int $id, array $settings, string $expectedRevision): void { throw new LogicException('Rendering never saves.'); }
        public function updatePolicy(int $actorId, int $id, string $policyColumn, int $policyValue, string $expectedRevision): void { throw new LogicException('Rendering never saves.'); }
        public function changePermissions(int $actorId, int $id, string $permKind, string $operation, array $itemIds, string $expectedRevision): void { throw new LogicException('Rendering never saves.'); }
        public function submitPluginForm(int $actorId, int $id, array $query, array $post): void { throw new LogicException('Rendering never saves.'); }
        public function select(int $actorId, string $operation, array $ids): array { throw new LogicException('Not read by the edit page.'); }
        public function apply(int $actorId, string $operation, array $revisions, string $groupPrefix = 'New Group'): void { throw new LogicException('Rendering never applies.'); }
    });
} elseif ($page === 'tree') {
    $container->set(TreeAccess::class, new class implements TreeAccess {
        public function authorize(): Actor { return new Actor(42, 'fixture'); }
        public function assertCurrent(int $actorId): void {}
        public function allowsTree(int $actorId, int $treeId): bool { return $treeId === 7; }
    });
    $container->set(TreeStore::class, new class implements TreeStore {
        public function find(int $id): ?GraphTree
        {
            return $id === 7 ? new GraphTree(7, 'Fixture', true, true, '2026-03-01 00:00:00', 1, 1, 42, 42, 'fixture', str_repeat('a', 64)) : null;
        }
        public function findMany(array $ids): array { throw new LogicException('Not read by the items page.'); }
        public function canManage(int $actorId, GraphTree $tree): bool { return true; }
        public function save(int $actorId, ?int $id, string $name, int $sortType, bool $published, ?string $revision): TreeSaved { throw new LogicException('Rendering never saves.'); }
        public function lock(int $actorId, int $id): void { throw new LogicException('Rendering never locks.'); }
        public function unlock(int $actorId, int $id): void { throw new LogicException('Rendering never unlocks.'); }
        public function apply(int $actorId, TreeBulkOperation $operation, array $ids, array $revisions): void { throw new LogicException('Rendering never applies.'); }
        public function move(int $actorId, int $id, int $offset, int $sequence): void { throw new LogicException('Rendering never moves.'); }
        public function sortByName(int $actorId, bool $descending): void { throw new LogicException('Rendering never sorts.'); }
    });
    $container->set(TreeNodeEditor::class, new class ($names) implements TreeNodeEditor {
        public function __construct(private array $names) {}
        public function treeOf(int $actorId, string $branch): int { throw new LogicException('Not read by the items page.'); }
        public function canView(int $actorId, int $tree): bool { return $tree === 7; }
        public function holdsEditingLock(int $actorId, int $tree): bool { return $tree === 7; }
        public function nodeIdInTree(int $actorId, int $tree, string $branch): ?string { throw new LogicException('Not read by the items page.'); }
        public function isDescendantInTree(int $actorId, int $tree, string $branch, string $candidate): bool { throw new LogicException('Not read by the items page.'); }
        public function perform(int $actorId, TreeNodeOperation $operation): string { throw new LogicException('Rendering never writes.'); }
        public function items(int $actorId, int $tree): array
        {
            return array_map(static fn(int $key, string $name): array => ['id' => (string) ($key + 20), 'node_id' => 'tbranch:' . ($key + 20), 'parent' => '#', 'position' => $key + 1, 'kind' => 'branch', 'label' => $name, 'sort_type' => 'inherit', 'host_grouping' => 'hsgt', 'depth' => 0], array_keys($this->names), $this->names);
        }
        public function available(int $actorId, string $kind, string $filter, string $siteIds = '', string $hostIds = ''): array
        {
            return ['html' => '', 'items' => array_map(static fn(int $key, string $name): array => ['node_id' => 't' . $kind . ':' . ($key + 1), 'id' => $key + 1, 'label' => $name], array_keys($this->names), $this->names)];
        }
    });
}
$path = match ($page) {
    'user' => '/administration/users/7/edit?tab=permsg',
    'group' => '/administration/user-groups/7/edit?tab=permsg',
    'tree' => '/graphing/trees/7/items',
    default => throw new InvalidArgumentException('Unknown page.'),
};
try {
    $request = Symfony\Component\HttpFoundation\Request::create($path);
    $response = $kernel->handle($request);
    if ($response->getStatusCode() !== 200) { throw new RuntimeException('Failed to render ' . $path . ': HTTP ' . $response->getStatusCode()); }
    echo $response->getContent();
    $kernel->terminate($request, $response);
} finally { $kernel->shutdown(); }
