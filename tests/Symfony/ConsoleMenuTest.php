<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ConsoleMenu;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\RealmGrants;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAuthenticatedSession;
use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Infrastructure\Legacy\LegacyConsoleMenu;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\PluginConsoleMenu;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\IdentityTranslator;

test('definitions match the legacy menus and realms', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/include/global_arrays.php');
    $start = strpos($source, "if (\$config['poller_id'] == 1 || \$config['connection'] == 'online') {");
    expect($start)->not->toBeFalse();
    $else = strpos($source, '} else {', $start);
    $end = strpos($source, "\n}\n", $else);
    expect($else)->not->toBeFalse()
        ->and($end)->not->toBeFalse();
    $realmStart = strpos($source, '$user_auth_realm_filenames = array(');
    expect($realmStart)->not->toBeFalse();
    $realmBlock = substr($source, $realmStart, strpos($source, ');', $realmStart) - $realmStart);
    preg_match_all("/'([^']+)'\\s*=>\\s*(-?\\d+)/", $realmBlock, $pairs, PREG_SET_ORDER);
    $realms = [];
    foreach ($pairs as [, $file, $realm]) {
        $realms[$file] = (int) $realm;
    }

    foreach ([
        'online' => [substr($source, $start, $else - $start), LegacyConsoleMenu::SECTIONS],
        'offline' => [substr($source, $else, $end - $else), LegacyConsoleMenu::OFFLINE_SECTIONS],
    ] as $branch => [$block, $definition]) {
        $legacy = [];
        $section = null;
        foreach (preg_split('/\R/', $block) as $line) {
            if (preg_match("/^\\s*__\\('([^']+)'\\)\\s*=>\\s*array\\(/", $line, $match)) {
                $section = $match[1];
            } elseif ($section !== null && preg_match("/^\\s*'([^']+)'\\s*=>\\s*__\\('([^']+)'\\)/", $line, $match)) {
                $legacy[$section][$match[1]] = $match[2];
            }
        }
        $mirrored = [];
        foreach ($definition as $name => $items) {
            foreach ($items as $path => [$label, $realm]) {
                $mirrored[$name][$path] = $label;
                \PHPUnit\Framework\Assert::assertArrayHasKey($path, $realms, $path . ' has no legacy realm');
                expect($realm)->toBe($realms[$path], $path)
                    ->and(LegacyConsoleMenu::isAppPath($path))->toBeTrue($path);
            }
        }
        expect($legacy)->not->toBe([], $branch)
            ->and($mirrored)->toBe($legacy, $branch);
    }
});

test('migrated lists keep their legacy realms and use their twig paths', function (): void {
    $screens = ListScreen::cases();
    $realms = array_values(array_unique(array_map(static fn(ListScreen $screen): int => $screen->realm(), $screens)));
    $menu = menu(new Actor(7, 'operator'), [8, ...$realms]);
    $paths = array_merge(...array_map(static fn(array $section): array => array_column($section['items'], 'path'), $menu->sections()));
    foreach ($screens as $screen) {
        if ($screen->legacyQuery() === []) {
            expect(LegacyConsoleMenu::listPath($screen->legacyScript()))->toBe($screen->path());
        } else {
            expect(LegacyConsoleMenu::listPath($screen->legacyScript()))->toBe('utilities.php');
        }
        expect(LegacyConsoleMenu::isAppPath($screen->path()))->toBeTrue();
        if (!in_array($screen, [ListScreen::NotificationReceivers, ListScreen::RrdCandidates, ListScreen::SnmpObjects, ListScreen::SnmpNotifications, ListScreen::LoginHistory], true)) {
            expect($paths)->toContain($screen->path())
                ->not->toContain($screen->legacyScript());
        }
    }
});

test('utilities realm opens the native system utilities menu', function (): void {
    $menu = menu(new Actor(7, 'operator'), [8, 15]);
    $paths = array_merge(...array_map(static fn(array $section): array => array_column($section['items'], 'path'), $menu->sections()));
    expect($paths)->toContain('app.php/utilities')
        ->not->toContain('utilities.php');
});

test('management catalog menu destinations follow the feature realms', function (): void {
    foreach (\Kadupul\Navigation\Contract\Management\CatalogScreen::cases() as $screen) {
        if ($screen->scoped() || $screen->metadataView()) {
            continue;
        }
        $menu = menu(new Actor(7, 'operator'), [8, $screen->realm()]);
        $paths = array_merge(...array_map(static fn(array $section): array => array_column($section['items'], 'path'), $menu->sections()));
        expect($paths)->toInclude($screen->path(), $screen->value)
            ->not->toContain($screen->legacyScript());
    }
});

test('metadata registry does not replace the utilities menu', function (): void {
    expect(LegacyConsoleMenu::listPath('utilities.php'))->toBe('utilities.php');
    $menu = menu(new Actor(7, 'operator'), [8, 15]);
    $paths = array_merge(...array_map(static fn(array $section): array => array_column($section['items'], 'path'), $menu->sections()));
    expect($paths)->toContain('app.php/utilities')
        ->not->toContain('app.php/management/snmp-mibs');
});

test('collector without an online primary gets the offline menu', function (): void {
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willThrowException(new \RuntimeException('Collector recovery is pending.'));
    $menu = menu(new Actor(7, 'operator'), [3, 8, 14, 15, 10003], $configuration);

    expect($menu->sections())->toBe([
        ['label' => 'Management', 'items' => [['label' => 'Devices', 'path' => 'app.php/inventory/devices']]],
        ['label' => 'Data Collection', 'items' => [['label' => 'Data Collectors', 'path' => 'pollers.php']]],
        ['label' => 'Configuration', 'items' => [['label' => 'Settings', 'path' => 'settings.php']]],
        ['label' => 'Utilities', 'items' => [['label' => 'System Utilities', 'path' => 'utilities.php']]],
        ['label' => 'Operator <b>tools</b>', 'items' => [['label' => 'Granted "link"', 'path' => 'link.php?id=3']]],
    ]);
});

test('admitted offline and recovering home sessions keep the limited menu', function (): void {
    foreach (['offline', 'recovery'] as $state) {
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 2, 'connection_status' => $state]);
        $menu = menu(new Actor(7, 'operator'), [3, 8, 14, 15], $configuration);
        $paths = array_merge(...array_map(static fn(array $section): array => array_column($section['items'], 'path'), $menu->sections()));
        expect($paths)->toContain('app.php/inventory/devices')
            ->not->toContain('vdef.php')
            ->not->toContain('index.php');
    }
});

test('sections follow the signed in users realms', function (): void {
    $menu = menu(new Actor(7, 'operator'), [8, 14, 10003, 10005, 10006]);

    expect($menu->sections())->toBe([
        ['label' => 'Main Console', 'items' => [['label' => 'Console Page', 'path' => 'index.php']]],
        ['label' => 'Presets', 'items' => [['label' => 'CDEFs', 'path' => 'cdef.php'], ['label' => 'VDEFs', 'path' => 'vdef.php']]],
        ['label' => 'Operator <b>tools</b>', 'items' => [['label' => 'Granted "link"', 'path' => 'link.php?id=3']]],
    ]);
});

test('realm withdrawal hides its items', function (): void {
    $paths = [];
    foreach (menu(new Actor(7, 'operator'), [8])->sections() as $section) {
        foreach ($section['items'] as $item) {
            $paths[] = $item['path'];
        }
    }

    expect($paths)->toBe(['index.php']);
});

test('no console actor or realm source means no menu', function (): void {
    expect(menu(null, [8, 14])->sections())->toBe([]);

    $consoleOnly = new class implements ConsoleAccess {
        public function consoleActor(): ?Actor
        {
            return new Actor(7, 'operator');
        }

        public function canManageDevices(Actor $actor): bool
        {
            return true;
        }
    };
    $menu = new LegacyConsoleMenu($consoleOnly, online(), database(), new IdentityTranslator(), noPlugins(), new NullLogger());
    expect($menu->sections())->toBe([]);
});

test('unavailable grants hide the menu', function (): void {
    $session = new class implements ConsoleAccess, RealmGrants {
        public function consoleActor(): ?Actor
        {
            return new Actor(7, 'operator');
        }

        public function canManageDevices(Actor $actor): bool
        {
            return false;
        }

        public function grantedRealms(Actor $actor, array $realmIds): array
        {
            throw new \PDOException('gone');
        }
    };
    $menu = new LegacyConsoleMenu($session, online(), database(), new IdentityTranslator(), noPlugins(), new NullLogger());

    expect($menu->sections())->toBe([]);
});

test('session adapter reports direct and enabled group grants', function (): void {
    $database = database();
    $pdo = $database->get();
    $pdo->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER)');
    $pdo->exec('CREATE TABLE user_auth_group (id INTEGER, enabled TEXT)');
    $pdo->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
    $pdo->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
    $pdo->exec("INSERT INTO user_auth_realm VALUES (8, 7), (15, 9)");
    $pdo->exec("INSERT INTO user_auth_group VALUES (1, 'on'), (2, '')");
    $pdo->exec('INSERT INTO user_auth_group_members VALUES (1, 7), (2, 7)');
    $pdo->exec('INSERT INTO user_auth_group_realm VALUES (1, 14), (2, 1)');
    $session = new LegacyAuthenticatedSession(
        new SharedSession(new RequestStack(), $this->createStub(LegacyConfiguration::class), new ReadOnlyDatabaseSessionHandler($database), $database),
        $database,
    );

    expect($session->grantedRealms(new Actor(7, 'operator'), [8, 14, 14, 15, 1]))->toBe([8, 14])
        ->and($session->grantedRealms(new Actor(0, 'nobody'), [8]))->toBe([]);
});

test('only relative application paths are accepted', function (string $path, bool $accepted): void {
    expect(LegacyConsoleMenu::isAppPath($path))->toBe($accepted);
})->with('paths');

dataset('paths', function (): iterable {
    yield 'script' => ['host.php', true];
    yield 'route' => ['app.php/inventory/devices/new', true];
    yield 'link' => ['link.php?id=3', true];
    yield 'absolute URL' => ['https://example.com/host.php', false];
    yield 'protocol relative' => ['//example.com/host.php', false];
    yield 'root relative' => ['/host.php', false];
    yield 'javascript' => ['javascript:alert(1)', false];
    yield 'javascript script name' => ['javascript:alert(1)//x.php', false];
    yield 'data' => ['data:text/html,x.php', false];
    yield 'traversal' => ['../host.php', false];
    yield 'route traversal' => ['app.php/../host.php', false];
    yield 'backslash' => ['\\\\example.com\\host.php', false];
    yield 'newline' => ["host.php\n", false];
    yield 'second parameter' => ['link.php?id=3&next=https://example.com', false];
    yield 'fragment' => ['host.php#x', false];
    yield 'empty' => ['', false];
});

/** @param list<int> $granted */
function menu(?Actor $actor, array $granted, ?LegacyConfiguration $configuration = null): LegacyConsoleMenu
{
    $session = new class ($actor, $granted) implements ConsoleAccess, RealmGrants {
        /** @param list<int> $granted */
        public function __construct(private ?Actor $actor, private array $granted) {}

        public function consoleActor(): ?Actor
        {
            return $this->actor;
        }

        public function canManageDevices(Actor $actor): bool
        {
            return false;
        }

        public function grantedRealms(Actor $actor, array $realmIds): array
        {
            return array_values(array_intersect($realmIds, $this->granted));
        }
    };

    return new LegacyConsoleMenu($session, $configuration ?? online(), database(), new IdentityTranslator(), noPlugins(), new NullLogger());
}

test('a missing external link table leaves the rest of the menu', function (): void {
    // Silent mode makes query() return false instead of throwing.
    $pdo = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
    $database = new class ($pdo) implements DatabaseConnection {
        public function __construct(private \PDO $pdo) {}

        public function get(): \PDO
        {
            return $this->pdo;
        }
    };
    $session = new class implements ConsoleAccess, RealmGrants {
        public function consoleActor(): ?Actor
        {
            return new Actor(7, 'operator');
        }

        public function canManageDevices(Actor $actor): bool
        {
            return false;
        }

        public function grantedRealms(Actor $actor, array $realmIds): array
        {
            return $realmIds;
        }
    };

    $sections = (new LegacyConsoleMenu($session, online(), $database, new IdentityTranslator(), noPlugins(), new NullLogger()))->sections();

    expect($sections)->not->toBe([])
        ->and(json_encode($sections, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))->not->toContain('link.php?id=');
});

function noPlugins(): PluginConsoleMenu
{
    return new class implements PluginConsoleMenu {
        public function entries(int $actorId, array $sections): array
        {
            return [];
        }
    };
}

function online(): LegacyConfiguration
{
    return new class implements LegacyConfiguration {
        public function values(): array
        {
            return ['collector_id' => 1];
        }
    };
}

function database(): DatabaseConnection
{
    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE external_links (id INTEGER, sortorder INTEGER, title TEXT, contentfile TEXT, style TEXT, extendedstyle TEXT, enabled TEXT)');
    $insert = $pdo->prepare('INSERT INTO external_links VALUES (?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([3, 1, 'Granted "link"', 'a.html', 'CONSOLE', 'Operator <b>tools</b>', 'on']);
    $insert->execute([4, 2, 'Not granted', 'b.html', 'CONSOLE', 'Operator <b>tools</b>', 'on']);
    $insert->execute([5, 3, 'Disabled', 'c.html', 'CONSOLE', '', '']);
    $insert->execute([6, 4, 'Tab', 'd.html', 'TAB', '', 'on']);

    return new class ($pdo) implements DatabaseConnection {
        public function __construct(private \PDO $pdo) {}

        public function get(): \PDO
        {
            return $this->pdo;
        }
    };
}
