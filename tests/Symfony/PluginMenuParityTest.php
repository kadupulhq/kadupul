<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PluginMenuParity;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\BrowserSession;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Contract\RealmGrants;
use Kadupul\Navigation\Infrastructure\Legacy\LegacyConsoleMenu;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\ConsoleMenuRuntime;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyBrowserWorker;
use Kadupul\Platform\Infrastructure\Legacy\LegacyBrowserWorkerRunner;
use Kadupul\Platform\Infrastructure\Legacy\LegacyPluginConsoleMenu;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\IdentityTranslator;

// Plugin console entries reach Symfony pages through the real worker launcher.
// The stand-in worker replaces only the legacy bootstrap: it runs the fixture
// plugin's config_arrays hook against a $menu and realm map shaped like the
// ones include/global_arrays.php builds, then answers through ConsoleMenuRuntime.

const PLUGIN_REALMS = ['parity.php' => 150, 'parity_tools.php' => 151];

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/plugin-menu-worker-' . bin2hex(random_bytes(8));
    mkdir($this->root . '/include', 0700, true);
    mkdir($this->root . '/bin', 0700);
    file_put_contents($this->root . '/include/config.php', '<?php $url_path = "/kadupul/";');
    file_put_contents($this->root . '/include/cacti_version', '1.3.0');
    $worker = <<<'PHP'
            <?php
            $root = dirname(__DIR__);
            $raw = stream_get_contents(STDIN);
            file_put_contents($root . '/handoff.jsonl', $raw . "\n", FILE_APPEND);
            if (is_file($root . '/slow')) {
                sleep(5);
            }
            if (is_file($root . '/fail')) {
                fwrite(STDERR, '{"phase":"bootstrap","class":"RuntimeException","file":"auth.php","line":1}');
                echo '{"status":"failed"}';
                exit(1);
            }
            if (is_file($root . '/result.json')) {
                echo file_get_contents($root . '/result.json');
                exit(0);
            }
            require AUTOLOAD;
            require FIXTURE;
            function __($text) { return $text; }
            $command = json_decode($raw, true);
            $menu = ['Main Console' => ['index.php' => 'Console Page'], 'Management' => ['host.php' => 'Devices']];
            $user_auth_realm_filenames = ['index.php' => 8, 'host.php' => 3] + REALMS;
            menu_parity_config_arrays();
            $result = (new \Kadupul\Platform\Infrastructure\Legacy\ConsoleMenuRuntime())->capture($menu, $user_auth_realm_filenames, $command['sections'], __(...));
            echo json_encode(['status' => 'ok', 'actor' => $command['actor']] + $result);
            PHP;
    file_put_contents($this->root . '/bin/legacy-console-menu.php', strtr($worker, [
        'AUTOLOAD' => var_export(dirname(__DIR__, 2) . '/include/vendor/autoload.php', true),
        'FIXTURE' => var_export(dirname(__DIR__) . '/Fixtures/plugins/menu_parity/setup.php', true),
        'REALMS' => var_export(PLUGIN_REALMS, true),
    ]));

    $this->pdo = new \PDO('sqlite::memory:');
    $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $this->pdo->exec("CREATE TABLE version (cacti TEXT); INSERT INTO version VALUES ('1.3.0')");
    $this->pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $this->pdo->prepare("INSERT INTO settings VALUES ('path_php_binary', ?)")->execute([PHP_BINARY]);
    $this->pdo->exec('CREATE TABLE external_links (id INTEGER, sortorder INTEGER, title TEXT, contentfile TEXT, style TEXT, extendedstyle TEXT, enabled TEXT)');
    $this->pdo->exec('CREATE TABLE plugin_hooks (id INTEGER, name TEXT, hook TEXT, file TEXT, function TEXT, status INTEGER)');
    $this->pdo->exec("INSERT INTO plugin_hooks VALUES (1, 'internal', 'config_arrays', '', 'plugin_config_arrays', 1)");
    $this->pdo->exec("INSERT INTO plugin_hooks VALUES (2, 'menu_parity', 'config_arrays', 'setup.php', 'menu_parity_config_arrays', 1)");
    $this->pdo->exec('CREATE TABLE plugin_config (id INTEGER, directory TEXT, name TEXT, status INTEGER, version TEXT)');
    $this->pdo->exec("INSERT INTO plugin_config VALUES (1, 'menu_parity', 'Console Menu Parity Fixture', 1, '1.0.0')");
    $this->pdo->exec('CREATE TABLE plugin_realms (id INTEGER, plugin TEXT, file TEXT, display TEXT)');
    $this->pdo->exec("INSERT INTO plugin_realms VALUES (50, 'menu_parity', 'parity.php,parity_tools.php', 'Menu Parity')");
    $this->pdo->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER)');
    $this->pdo->exec('INSERT INTO user_auth_realm VALUES (8, 7), (150, 7)');
    $this->pdo->exec('CREATE TABLE user_auth_group (id INTEGER, enabled TEXT)');
    $this->pdo->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
    $this->pdo->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
    $this->clock = new MockClock();
    $this->cache = new ArrayAdapter(clock: $this->clock);
});

afterEach(function (): void {
    foreach (['include/config.php', 'include/cacti_version', 'bin/legacy-console-menu.php', 'handoff.jsonl', 'result.json', 'fail', 'slow'] as $file) {
        if (is_file($this->root . '/' . $file)) {
            unlink($this->root . '/' . $file);
        }
    }
    rmdir($this->root . '/include');
    rmdir($this->root . '/bin');
    rmdir($this->root);
});

test('plugin entry appears for a user with its realm', function (): void {
    $sections = menu([8, 150, 151])->sections();

    expect($sections)->toBe([
        ['label' => 'Main Console', 'items' => [['label' => 'Console Page', 'path' => 'index.php']]],
        ['label' => 'Management', 'items' => [['label' => 'Parity <Checks>', 'path' => 'plugins/menu_parity/parity.php']]],
        ['label' => 'Parity Tools', 'items' => [['label' => 'Parity Tools', 'path' => 'plugins/menu_parity/parity_tools.php?action=list']]],
    ]);
});

test('plugin entry is absent without its realm', function (): void {
    $paths = paths(menu([8])->sections());

    expect($paths)->toBe(['index.php']);
});

test('absolute and external plugin urls are dropped', function (): void {
    $paths = paths(menu([8, 150, 151])->sections());

    foreach ($paths as $path) {
        expect($path)->not->toContain('://')
            ->not->toContain('EXTERNAL');
    }
    expect($paths)->not->toContain('plugins/menu_parity/unregistered.php');
});

test('failing worker yields the static menu and a warning', function (): void {
    touch($this->root . '/fail');
    $logger = new BufferingLogger();

    $sections = menu([8, 150, 151], $logger)->sections();

    expect(paths($sections))->toBe(['index.php']);
    $levels = array_column($logger->cleanLogs(), 0);
    expect($levels)->toContain('warning');
});

test('one page view starts at most one worker', function (): void {
    $menu = menu([8, 150, 151]);
    $menu->sections();
    $menu->sections();

    expect(workerRuns())->toBe(1);
});

test('later page views reuse the cached entries', function (): void {
    $first = menu([8, 150, 151])->sections();
    $second = menu([8, 150, 151])->sections();
    $posted = menu([8, 150, 151], null, request('POST'))->sections();

    expect(workerRuns())->toBe(1)
        ->and($second)->toBe($first)
        ->and($posted)->toBe($first);
});

test('plugin realm or locale changes miss the cache', function (): void {
    menu([8])->sections();
    $this->pdo->exec("UPDATE plugin_config SET version = '1.0.1'");
    menu([8])->sections();
    $this->pdo->exec("UPDATE plugin_config SET status = 4");
    menu([8])->sections();
    $this->pdo->exec("INSERT INTO plugin_realms VALUES (52, 'menu_parity', 'parity_admin.php', 'Admin')");
    menu([8])->sections();
    expect(workerRuns())->toBe(4);

    $this->pdo->exec('INSERT INTO user_auth_realm VALUES (151, 7)');
    menu([8])->sections();
    $this->pdo->exec("INSERT INTO user_auth_group VALUES (1, 'on')");
    $this->pdo->exec('INSERT INTO user_auth_group_members VALUES (1, 7)');
    $this->pdo->exec('INSERT INTO user_auth_group_realm VALUES (1, 15)');
    menu([8])->sections();
    expect(workerRuns())->toBe(6);

    $french = request();
    $french->setLocale('fr');
    menu([8], null, $french)->sections();
    menu([8], null, null, 'de_DE')->sections();
    expect(workerRuns())->toBe(8);

    menu([8], null, null, 'de_DE')->sections();
    expect(workerRuns())->toBe(8);
});

test('users with identical realms do not share entries', function (): void {
    $this->pdo->exec('INSERT INTO user_auth_realm VALUES (8, 8), (150, 8)');

    menu([8, 150], null, null, null, 3.0, 7)->sections();
    menu([8, 150], null, null, null, 3.0, 8)->sections();
    menu([8, 150], null, null, null, 3.0, 7)->sections();

    $actors = array_map(static fn(string $line): int => json_decode($line, true, 16, JSON_THROW_ON_ERROR)['actor'], file($this->root . '/handoff.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    expect($actors)->toBe([7, 8]);
});

test('menu handoff carries no client chosen request input', function (): void {
    $request = Request::create('https://example.test/kadupul/app.php/x?tab=other&plugin=switch', 'GET', [], [
        'Cacti' => 'abcdefghijklmnopqrstuvwxyz012345', 'plugin_preference' => 'other', 'cacti_remembers' => 'token',
    ], [], [
        'HTTP_REFERER' => 'https://example.test/kadupul/host.php', 'HTTP_ORIGIN' => 'https://example.test',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT_LANGUAGE' => 'fr',
    ]);

    menu([8], null, $request)->sections();

    $handoff = json_decode((string) file_get_contents($this->root . '/handoff.jsonl'), true, 16, JSON_THROW_ON_ERROR);
    expect($handoff['query'])->toBe([])
        ->and($handoff['cookies'])->toBe(['Cacti' => 'abcdefghijklmnopqrstuvwxyz012345']);
    foreach (['QUERY_STRING', 'HTTP_REFERER', 'HTTP_ORIGIN', 'HTTP_X_REQUESTED_WITH'] as $header) {
        \PHPUnit\Framework\Assert::assertArrayNotHasKey($header, $handoff['server']);
    }
    expect($handoff['server']['HTTP_ACCEPT_LANGUAGE'])->toBe('fr');
});

test('disabled then reenabled plugin runs the worker again', function (): void {
    menu([8])->sections();
    $this->pdo->exec("UPDATE plugin_hooks SET status = 0 WHERE name = 'menu_parity'");
    menu([8])->sections();
    expect(workerRuns())->toBe(1);

    $this->pdo->exec("UPDATE plugin_hooks SET status = 1, function = 'menu_parity_config_arrays_v2' WHERE name = 'menu_parity'");
    menu([8])->sections();
    expect(workerRuns())->toBe(2);
});

dataset('invalid session names', function (): iterable {
    yield 'array' => [[]];
    yield 'empty' => [''];
    yield 'integer' => [17];
});

test('an invalid session cookie name does not start the worker', function (mixed $name): void {
    file_put_contents($this->root . '/include/config.php', '<?php $url_path = "/kadupul/"; $cacti_session_name = ' . var_export($name, true) . ';');
    expect(fn() => plugins(request())->entries(7, ['Management']))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('The console session cookie name is unavailable.');
    }, message: 'An invalid session cookie name was accepted.');
    expect($this->root . '/handoff.jsonl')->not->toBeFile();
})->with('invalid session names');

test('an invalid cached value produces a controlled failure', function (): void {
    $plugins = plugins(request());
    expect($plugins->entries(7, ['Management']))->not->toBeEmpty();
    $keys = array_keys($this->cache->getValues());
    expect($keys)->toHaveCount(1);
    $item = $this->cache->getItem($keys[0]);
    $item->set(true);
    $this->cache->save($item);

    expect(fn() => $plugins->entries(7, ['Management']))->toThrow(function (\RuntimeException $error): void {
        expect($error->getMessage())->toBe('Invalid plugin console menu.');
    }, message: 'An invalid cached menu was accepted.');
    expect(workerRuns())->toBe(1);
});

test('a failure is remembered for a minute then retried', function (): void {
    touch($this->root . '/fail');
    $logger = new BufferingLogger();
    menu([8], $logger)->sections();
    unlink($this->root . '/fail');
    $paths = paths(menu([8, 150, 151], $logger)->sections());

    expect(workerRuns())->toBe(1)
        ->and($paths)->toBe(['index.php'])
        ->and(array_column($logger->cleanLogs(), 0))->toBe(['warning', 'warning']);

    $this->clock->sleep(61);
    $paths = paths(menu([8, 150, 151])->sections());

    expect(workerRuns())->toBe(2)
        ->and($paths)->toContain('plugins/menu_parity/parity.php');
});

test('a timed out worker is also remembered', function (): void {
    touch($this->root . '/slow');
    menu([8], null, null, null, 0.5)->sections();
    $started = microtime(true);
    menu([8], null, null, null, 0.5)->sections();

    expect(microtime(true) - $started)->toBeLessThan(0.4)
        ->and(workerRuns())->toBe(1);
});

test('invalid worker output is also remembered', function (): void {
    file_put_contents($this->root . '/result.json', '{"status":"ok","actor":7,"entries":{"a":1}}');
    foreach ([1, 2] as $attempt) {
        expect(fn() => plugins(request())->entries(7, ['Management']))->toThrow(\RuntimeException::class, message: 'A malformed result must be refused.');
    }

    expect(workerRuns())->toBe(1);
});

test('accept language spellings of one locale share an entry', function (): void {
    foreach (['fr', 'fr-BE,fr;q=0.9', 'xx-YY, fr-FR;q=0.8, en;q=0.1'] as $header) {
        menu([8], null, Request::create('https://example.test/kadupul/app.php/x', server: ['HTTP_ACCEPT_LANGUAGE' => $header]))->sections();
    }
    expect(workerRuns())->toBe(1);

    menu([8], null, Request::create('https://example.test/kadupul/app.php/x', server: ['HTTP_ACCEPT_LANGUAGE' => 'en-GB']))->sections();
    expect(workerRuns())->toBe(2);
});

test('unsupported accept languages share one entry', function (): void {
    foreach (['xx-YY', 'zz;q=0.9, qq'] as $header) {
        menu([8], null, Request::create('https://example.test/kadupul/app.php/x', server: ['HTTP_ACCEPT_LANGUAGE' => $header]))->sections();
    }

    expect(workerRuns())->toBe(1);
});

test('slow worker is stopped and the static menu shown', function (): void {
    touch($this->root . '/slow');
    $logger = new BufferingLogger();
    $started = microtime(true);

    $sections = menu([8, 150, 151], $logger, null, null, 0.5)->sections();

    expect(microtime(true) - $started)->toBeLessThan(4.0)
        ->and(paths($sections))->toBe(['index.php'])
        ->and(array_column($logger->cleanLogs(), 0))->toContain('warning');
});

test('handoff names a realm free page and the known sections', function (): void {
    menu([8])->sections();

    $handoff = json_decode((string) file_get_contents($this->root . '/handoff.jsonl'), true, 16, JSON_THROW_ON_ERROR);
    expect($handoff['page_path'])->toBe('/kadupul/about.php')
        ->and($handoff['actor'])->toBe(7)
        ->and($handoff['sections'])->toContain('Management')
        ->toContain('External Links');
});

test('no enabled plugin hook skips the worker', function (): void {
    $this->pdo->exec("UPDATE plugin_hooks SET status = 0 WHERE name = 'menu_parity'");

    $paths = paths(menu([8, 150, 151])->sections());

    expect($this->root . '/handoff.jsonl')->not->toBeFile()
        ->and($paths)->toBe(['index.php']);
});

test('missing plugin tables skip the worker', function (): void {
    $this->pdo->exec('DROP TABLE plugin_realms');

    expect(plugins(request())->entries(7, ['Management']))->toBe([])
        ->and($this->root . '/handoff.jsonl')->not->toBeFile();
});

test('requests that cannot hand off the session keep the static menu quietly', function (): void {
    $logger = new BufferingLogger();

    $paths = paths(menu([8, 150, 151], $logger, Request::create('https://example.test/kadupul/app.php/x', 'POST'))->sections());

    expect($this->root . '/handoff.jsonl')->not->toBeFile()
        ->and($paths)->toBe(['index.php'])
        ->and($logger->cleanLogs())->toBe([]);
});

dataset('malformed', function (): iterable {
    $entry = ['section' => 'Management', 'label' => 'Parity', 'path' => 'plugins/menu_parity/parity.php', 'realm' => 150];
    yield 'failed status' => [['status' => 'failed', 'actor' => 7, 'entries' => []]];
    yield 'other actor' => [['status' => 'ok', 'actor' => 8, 'entries' => []]];
    yield 'missing entries' => [['status' => 'ok', 'actor' => 7]];
    yield 'keyed entries' => [['status' => 'ok', 'actor' => 7, 'entries' => ['a' => $entry]]];
    yield 'extra field' => [['status' => 'ok', 'actor' => 7, 'entries' => [$entry + ['href' => 'x']]]];
    // array_replace() keeps the key order, so each case reaches its own check.
    yield 'label type' => [['status' => 'ok', 'actor' => 7, 'entries' => [array_replace($entry, ['label' => ['x']])]]];
    yield 'section type' => [['status' => 'ok', 'actor' => 7, 'entries' => [array_replace($entry, ['section' => 5])]]];
    yield 'realm type' => [['status' => 'ok', 'actor' => 7, 'entries' => [array_replace($entry, ['realm' => '150'])]]];
    yield 'oversized label' => [['status' => 'ok', 'actor' => 7, 'entries' => [array_replace($entry, ['label' => str_repeat('x', 1025)])]]];
    yield 'oversized path' => [['status' => 'ok', 'actor' => 7, 'entries' => [array_replace($entry, ['path' => str_repeat('x', 1025)])]]];
    yield 'too many entries' => [['status' => 'ok', 'actor' => 7, 'entries' => array_fill(0, 1001, $entry)]];
});

test('malformed worker results are refused', function (array $result): void {
    file_put_contents($this->root . '/result.json', json_encode($result, JSON_THROW_ON_ERROR));

    $this->expectException(\RuntimeException::class);
    plugins(request())->entries(7, ['Management']);
})->with('malformed');

test('the longest accepted field is kept', function (): void {
    $entry = ['section' => 'Management', 'label' => str_repeat('x', 1024), 'path' => 'plugins/menu_parity/parity.php', 'realm' => 150];
    file_put_contents($this->root . '/result.json', json_encode(['status' => 'ok', 'actor' => 7, 'entries' => [$entry]], JSON_THROW_ON_ERROR));

    expect(plugins(request())->entries(7, ['Management']))->toBe([$entry]);
});

test('unreadable configuration still asks the worker under its own cache entry', function (): void {
    $unreadable = $this->createStub(LegacyConfiguration::class);
    $unreadable->method('values')->willThrowException(new \RuntimeException('include/config.php is unreadable'));

    $entries = plugins(request(), configuration: $unreadable)->entries(7, ['Management']);
    expect(array_column($entries, 'path'))->toContain('plugins/menu_parity/parity.php')
        ->and(workerRuns())->toBe(1);

    // An online collector does not reuse the answer given while it was unknown.
    plugins(request())->entries(7, ['Management']);
    expect(workerRuns())->toBe(2);
});

test('runtime reports every menu item with its realm and section name', function (): void {
    $translate = static fn(string $text): string => ['Management' => 'Gestion', 'Presets' => 'Préréglages'][$text] ?? $text;
    $menu = [
        'Gestion' => ['host.php' => 'Appareils', 'plugins/p/p.php?x=1' => 'P'],
        'Outils' => [
            'plugins/p/sub.php' => ['plugins/p/sub.php' => 'Sub parent', 'plugins/p/child.php' => 'Child'],
            'plugins/p/empty.php' => [],
            'plugins/p/numeric.php' => 5,
        ],
        'Broken' => 'not an array',
        42 => ['plugins/p/n.php' => 'Numbered'],
    ];
    $realms = ['host.php' => 3, 'p.php' => 150, 'sub.php' => '151', 'child.php' => 152, 'n.php' => 'x'];

    $result = new ConsoleMenuRuntime()->capture($menu, $realms, ['Management', 'Presets'], $translate);

    expect($result)->toBe(['entries' => [
        ['section' => 'Management', 'label' => 'Appareils', 'path' => 'host.php', 'realm' => 3],
        ['section' => 'Management', 'label' => 'P', 'path' => 'plugins/p/p.php?x=1', 'realm' => 150],
        ['section' => 'Outils', 'label' => 'Sub parent', 'path' => 'plugins/p/sub.php', 'realm' => 151],
        ['section' => '42', 'label' => 'Numbered', 'path' => 'plugins/p/n.php', 'realm' => null],
    ]]);
});

test('only relative plugin script paths are accepted', function (string $path, bool $accepted): void {
    expect(LegacyConsoleMenu::isPluginPath($path))->toBe($accepted);
})->with('plugin paths');

dataset('plugin paths', function (): iterable {
    yield 'script' => ['plugins/thold/thold.php', true];
    yield 'nested script' => ['plugins/thold/ui/list.php', true];
    yield 'query' => ['plugins/thold/thold.php?action=list&tab=2', true];
    yield 'absolute URL' => ['https://example.com/plugins/x/x.php', false];
    yield 'external marker' => ['EXTERNAL::https://example.com/', false];
    yield 'protocol relative' => ['//example.com/plugins/x/x.php', false];
    yield 'root relative' => ['/plugins/x/x.php', false];
    yield 'traversal' => ['plugins/x/../../etc/x.php', false];
    yield 'dot segment' => ['plugins/./x/x.php', false];
    yield 'not a plugin' => ['vendor/x/x.php', false];
    yield 'not php' => ['plugins/x/x.html', false];
    yield 'fragment' => ['plugins/x/x.php#y', false];
    yield 'query URL' => ['plugins/x/x.php?next=https://example.com', false];
    yield 'newline' => ["plugins/x/x.php\n", false];
    yield 'backslash' => ['plugins\\x\\x.php', false];
});

function request(string $method = 'GET'): Request
{
    return Request::create('https://example.test/kadupul/app.php/x', $method);
}

function workerRuns(): int
{
    return is_file(test()->root . '/handoff.jsonl') ? count(file(test()->root . '/handoff.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0;
}

function plugins(Request $request, ?string $preferred = null, float $timeout = 3.0, int $actor = 7, ?LegacyConfiguration $configuration = null): LegacyPluginConsoleMenu
{
    $database = new readonly class (test()->pdo) implements DatabaseConnection {
        public function __construct(private \PDO $pdo) {}

        public function get(): \PDO
        {
            return $this->pdo;
        }
    };
    $session = test()->createStub(BrowserSession::class);
    $session->method('read')->willReturn(['sess_user_id' => $actor, 'sess_user_credential' => str_repeat('a', 64)]);
    $requests = new RequestStack();
    $requests->push($request);

    $worker = new LegacyBrowserWorker(new LegacyBrowserWorkerRunner(test()->root, $requests, $session, $database, new InstallationConfiguration(test()->root), new NullLogger()), $requests, new InstallationConfiguration(test()->root), $timeout);
    $locale = test()->createStub(LocalePreference::class);
    $locale->method('preferredLocale')->willReturn($preferred);
    if ($configuration === null) {
        $configuration = test()->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
    }

    return new LegacyPluginConsoleMenu(static fn(): LegacyBrowserWorker => $worker, $database, test()->cache, $requests, $locale, $configuration, dirname(__DIR__, 2));
}

/** @param list<int> $granted */
function menu(array $granted, ?BufferingLogger $logger = null, ?Request $request = null, ?string $preferred = null, float $timeout = 3.0, int $actor = 7): LegacyConsoleMenu
{
    $session = new readonly class ($granted, $actor) implements ConsoleAccess, RealmGrants {
        /** @param list<int> $granted */
        public function __construct(private array $granted, private int $actor) {}

        public function consoleActor(): ?Actor
        {
            return new Actor($this->actor, 'operator');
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
    $online = new class implements LegacyConfiguration {
        public function values(): array
        {
            return ['collector_id' => 1];
        }
    };
    $plugins = plugins($request ?? request(), $preferred, $timeout, $actor);
    $database = new readonly class (test()->pdo) implements DatabaseConnection {
        public function __construct(private \PDO $pdo) {}

        public function get(): \PDO
        {
            return $this->pdo;
        }
    };

    return new LegacyConsoleMenu($session, $online, $database, new IdentityTranslator(), $plugins, $logger ?? new NullLogger());
}

/**
 * @param list<array{label: string, items: list<array{label: string, path: string}>}> $sections
 * @return list<string>
 */
function paths(array $sections): array
{
    return array_merge(...array_map(static fn(array $section): array => array_column($section['items'], 'path'), $sections));
}
