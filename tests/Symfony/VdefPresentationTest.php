<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\VdefPresentation;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\GraphDefinition\Application\Port\VdefCatalog;
use Kadupul\GraphDefinition\Application\Port\VdefRealmAccess;
use Kadupul\GraphDefinition\Domain\VdefSummary;
use Kadupul\GraphDefinition\Infrastructure\Persistence\DoctrineVdefCatalog;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

test('external handler uses configured asset base across front controllers', function (): void {
    foreach ([
        ['/app.php', '/', 200], ['/public/index.php', '/', 200],
        ['/cacti/app.php', '/cacti/', 200], ['/cacti/public/index.php', '/cacti/', 200],
        ['/app.php', '//outside.invalid/', 502], ['/app.php', 'https://outside.invalid/', 502],
        ['/app.php', '/bad\\prefix/', 502], ['/app.php', '/bad?query/', 502],
        ['/app.php', '/bad#fragment/', 502], ['/app.php', "/bad\nprefix/", 502],
    ] as [$front, $prefix, $expectedStatus]) {
        $kernel = new Kernel('test', true);
        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            $configuration = $this->createMock(LegacyConfiguration::class);
            $configuration->method('values')->willReturn(['url_path' => $prefix]);
            $container->set(LegacyConfiguration::class, $configuration);
            $console = $this->createMock(ConsoleAccess::class);
            $console->method('consoleActor')->willReturn(new Actor(42, 'operator'));
            $container->set(ConsoleAccess::class, $console);
            $realm = $this->createMock(VdefRealmAccess::class);
            $realm->method('canManageDefinitions')->willReturn(true);
            $container->set(VdefRealmAccess::class, $realm);
            $catalog = $this->createMock(VdefCatalog::class);
            $catalog->method('find')->willReturn(['id' => 1, 'name' => 'Asset fixture', 'revision' => 'fixture', 'items' => []]);
            $catalog->method('preview')->willReturn('CURRENT_DATA_SOURCE');
            $container->set(VdefCatalog::class, $catalog);
            $request = Request::create($front . '/graph-definitions/vdefs/1/items/0', 'GET', [], [], [], [
                'SCRIPT_NAME' => $front,
                'SCRIPT_FILENAME' => dirname(__DIR__, 2) . (str_ends_with($front, '/public/index.php') ? '/public/index.php' : '/app.php'),
                'PHP_SELF' => $front . '/graph-definitions/vdefs/1/items/0',
            ]);
            expect($request->getBasePath())->toBe(dirname($front) === '/' ? '' : dirname($front));
            $response = $kernel->handle($request);
            expect($response->getStatusCode())->toBe($expectedStatus, $front . $response->getContent());
            if ($expectedStatus === 200) {
                expect($response->getContent())->toInclude('src="' . rtrim($prefix, '/') . '/public/js/vdef-item.js" defer', $front);
            } else {
                expect($response->getContent())->not->toContain('<script');
            }
        } finally {
            $kernel->shutdown();
        }
    }
});

test('malformed list arrays are refused before catalog reads', function (string $field): void {
    $kernel = new Kernel('test', true);
    $queries = 0;
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $container->set(ConsoleAccess::class, $console);
        $realm = $this->createMock(VdefRealmAccess::class);
        $realm->method('canManageDefinitions')->willReturn(true);
        $container->set(VdefRealmAccess::class, $realm);
        $catalog = $this->createMock(VdefCatalog::class);
        $catalog->method('list')->willReturnCallback(static function () use (&$queries): array {
            $queries++;
            return [];
        });
        $catalog->method('count')->willReturnCallback(static function () use (&$queries): int {
            $queries++;
            return 0;
        });
        $container->set(VdefCatalog::class, $catalog);
        $request = Request::create('/graph-definitions/vdefs', 'GET', [$field => ['malformed']]);
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe(400, $field)
            ->and($response->getContent())->toContain('Invalid VDEF list options.')
            ->and($queries)->toBe(0, 'Malformed input must not reach the catalog.');
    } finally {
        $kernel->shutdown();
    }
})->with('malformed list fields');

dataset('malformed list fields', function (): iterable {
    foreach (['filter', 'sort', 'direction', 'has_graphs'] as $field) {
        yield $field => [$field];
    }
});

test('legacy redirects use exact route identity bounds', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $container->set(ConsoleAccess::class, $console);
        $realm = $this->createMock(VdefRealmAccess::class);
        $realm->method('canManageDefinitions')->willReturn(true);
        $container->set(VdefRealmAccess::class, $realm);
        foreach (['100000000', '99999999999999999999999999', '01', '-1', "1\n", ['1']] as $invalid) {
            foreach ([['action' => 'edit', 'id' => $invalid], ['action' => 'item_edit', 'vdef_id' => $invalid, 'id' => '1'], ['action' => 'item_edit', 'vdef_id' => '1', 'id' => $invalid]] as $query) {
                $response = $kernel->handle(Request::create('/graph-definitions/vdefs/legacy', 'GET', $query));
                expect($response->getStatusCode())->toBe(302)
                    ->and($response->headers->get('Location'))->toBe('/graph-definitions/vdefs');
            }
        }
        foreach ([
            [['action' => 'edit', 'id' => '0'], '/graph-definitions/vdefs/new'],
            [['action' => 'edit', 'id' => '99999999'], '/graph-definitions/vdefs/99999999/edit'],
            [['action' => 'item_edit', 'vdef_id' => '99999999', 'id' => '99999999'], '/graph-definitions/vdefs/99999999/items/99999999'],
            [['action' => 'item_edit', 'vdef_id' => '1', 'id' => '0'], '/graph-definitions/vdefs/1/items/0'],
        ] as [$query, $location]) {
            $response = $kernel->handle(Request::create('/graph-definitions/vdefs/legacy', 'GET', $query));
            expect($response->getStatusCode())->toBe(302)
                ->and($response->headers->get('Location'))->toBe($location);
        }
    } finally {
        $kernel->shutdown();
    }
});

test('french pages translate controls and preserve rpn and stored names', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['forced_locale' => 'fr-FR']);
        $container->set(LegacyConfiguration::class, $configuration);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $container->set(ConsoleAccess::class, $console);
        $realm = $this->createMock(VdefRealmAccess::class);
        $realm->method('canManageDefinitions')->willReturn(true);
        $container->set(VdefRealmAccess::class, $realm);
        $catalog = $this->createMock(VdefCatalog::class);
        $catalog->method('list')->willReturn([new VdefSummary(1, '<router-Ø>', 2, 3)]);
        $catalog->method('count')->willReturn(1);
        $catalog->method('find')->willReturn(['id' => 1, 'name' => '<router-Ø>', 'revision' => 'fixture', 'items' => [['id' => 99, 'type' => 99, 'value' => 'legacy', 'label' => 'legacy']]]);
        $catalog->method('selected')->willReturn([1 => ['id' => 1, 'name' => '<router-Ø>', 'revision' => 'fixture']]);
        $catalog->method('preview')->willReturn('CURRENT_DATA_SOURCE,MAXIMUM');
        $container->set(VdefCatalog::class, $catalog);
        $list = $kernel->handle(Request::create('/graph-definitions/vdefs', 'GET', [], ['Cacti' => 'fixture']));
        expect($list->getStatusCode())->toBe(200)
            ->and($list->getContent())->toContain('<html lang="fr">')
            ->and($list->getContent())->toContain('Définitions VDEF')
            ->and($list->getContent())->toContain('Graphiques utilisant')
            ->and($list->getContent())->not->toContain('Graphs using')
            ->and($list->getContent())->toContain('&lt;router-Ø&gt;');
        $item = $kernel->handle(Request::create('/graph-definitions/vdefs/1/items/0', 'GET', [], ['Cacti' => 'fixture']));
        expect($item->getStatusCode())->toBe(200, $item->getContent())
            ->and($item->getContent())->toContain('Type d’élément')
            ->and($item->getContent())->toContain('Enregistrer l’élément')
            ->and($item->getContent())->toContain('CURRENT_DATA_SOURCE,MAXIMUM')
            ->and($item->getContent())->toContain('>MAXIMUM</option>');
        $special = $kernel->handle(Request::create('/graph-definitions/vdefs/1/items/0?type=4', 'GET', [], ['Cacti' => 'fixture']));
        expect($special->getStatusCode())->toBe(200)
            ->and($special->getContent())->toContain('Source de données de l’élément du graphique actuel')
            ->and($special->getContent())->toContain('value="CURRENT_DATA_SOURCE"')
            ->and($special->getContent())->not->toContain('Current Graph Item Data Source');
        $delete = $kernel->handle(Request::create('/graph-definitions/vdefs/1/items/99/delete', 'GET', [], ['Cacti' => 'fixture']));
        expect($delete->getStatusCode())->toBe(200, $delete->getContent())
            ->and($delete->getContent())->toContain('Élément VDEF')
            ->and($delete->getContent())->not->toContain('VDEF item');
    } finally {
        $kernel->shutdown();
    }
});

test('legacy entry rejects posted actions instead of replaying them', function (): void {
    $previousServer = $_SERVER;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    ob_start();
    include dirname(__DIR__, 2) . '/vdef.php';
    $body = ob_get_clean();
    $_SERVER = $previousServer;

    expect(http_response_code())->toBe(409)
        ->and((string) $body)->toContain('submitted through the Symfony forms');
    http_response_code(200);
});

test('unauthenticated list rejects malformed query before catalog access', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $access = $this->createMock(ConsoleAccess::class);
        $access->expects($this->once())->method('consoleActor')->willReturn(null);
        $container->set(ConsoleAccess::class, $access);
        $catalog = $this->createMock(VdefCatalog::class);
        $catalog->expects($this->never())->method('list');
        $catalog->expects($this->never())->method('count');
        $container->set(VdefCatalog::class, $catalog);

        $response = $kernel->handle(Request::create('/graph-definitions/vdefs?page[]=invalid'));
        expect($response->getStatusCode())->toBe(401);
    } finally {
        $kernel->shutdown();
    }
});

test('vdef routes enforce realm escape names and use stateless csrf', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/']);
        $container->set(LegacyConfiguration::class, $configuration);
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
            "INSERT INTO settings VALUES ('auth_method', '1'), ('guest_user', 'guest')",
            'CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT, password_change TEXT)',
            "INSERT INTO user_auth VALUES (42, 'operator', 'on', '', '', '')",
            'CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)',
            'INSERT INTO user_auth_realm VALUES (42, 8), (42, 14)',
            'CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)',
            'CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)',
            'CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)',
            'CREATE TABLE vdef (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT, name TEXT)',
            'CREATE TABLE vdef_items (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT, vdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT)',
            'CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, vdef_id INTEGER, local_graph_id INTEGER, graph_template_id INTEGER)',
            "INSERT INTO vdef VALUES (1, 'hash', '<VDEF>')",
            "INSERT INTO vdef_items VALUES (1, 'item', 1, 1, 4, 'CURRENT_DATA_SOURCE')",
            'INSERT INTO graph_templates_item VALUES (1, 1, 0, 1)',
        ] as $sql) {
            $database->executeStatement($sql);
        }
        $container->set(Connection::class, $database);
        $container->set('doctrine.dbal.web_connection', $database);
        $catalog = new DoctrineVdefCatalog($database);
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $container->set(ConsoleAccess::class, $access);

        $denied = $kernel->handle(Request::create('/graph-definitions/vdefs'));
        expect($denied->getStatusCode())->toBe(200)
            ->and($denied->getContent())->toContain('&lt;VDEF&gt;')
            ->and($denied->getContent())->not->toContain('<VDEF>')
            ->and($denied->getContent())->toContain('Graphs using')
            ->and($denied->getContent())->toMatch('/name="ids\[\]" value="1"[^>]*>/')
            ->and($denied->getContent())->not->toMatch('/name="ids\[\]" value="1"[^>]*disabled/');

        $legacyEdit = $kernel->handle(Request::create('/graph-definitions/vdefs/legacy?action=edit&id=1'));
        expect($legacyEdit->getStatusCode())->toBe(302)
            ->and($legacyEdit->headers->get('Location'))->toBe('/graph-definitions/vdefs/1/edit');
        $legacyItem = $kernel->handle(Request::create('/graph-definitions/vdefs/legacy?action=item_edit&vdef_id=1&type_select=6'));
        expect($legacyItem->headers->get('Location'))->toBe('/graph-definitions/vdefs/1/items/0?type=6');

        $database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 14');
        expect($kernel->handle(Request::create('/graph-definitions/vdefs'))->getStatusCode())->toBe(403);
        $database->executeStatement("INSERT INTO user_auth_group VALUES (7, 'on')");
        $database->executeStatement('INSERT INTO user_auth_group_realm VALUES (7, 14)');
        $database->executeStatement('INSERT INTO user_auth_group_members VALUES (7, 42)');
        expect($kernel->handle(Request::create('/graph-definitions/vdefs'))->getStatusCode())->toBe(200);
        $database->executeStatement("UPDATE user_auth_group SET enabled = '' WHERE id = 7");
        expect($kernel->handle(Request::create('/graph-definitions/vdefs'))->getStatusCode())->toBe(403);
        $database->executeStatement('INSERT INTO user_auth_realm VALUES (42, 14)');

        $token = $container->get(CsrfTokenManagerInterface::class)->getToken('graph_vdef_edit')->getValue();
        $database->executeStatement("INSERT INTO vdef_items VALUES (901, 'nested-reference', 1, 2, 5, '1')");
        $referenceRevision = $catalog->find(1)['revision'];
        $reference = $kernel->handle(Request::create('/graph-definitions/vdefs/1/items/901?type=1'));
        expect($reference->getStatusCode())->toBe(200)
            ->and($reference->getContent())->toContain('Its stored reference is preserved.')
            ->and($reference->getContent())->toContain('<dd>1</dd>')
            ->and($reference->getContent())->not->toContain('<form');
        $rewriteReference = Request::create('/graph-definitions/vdefs/1/items/901', 'POST', [
            'vdef_item' => ['id' => '901', 'vdef_id' => '1', 'revision' => $referenceRevision, 'type' => '1', 'value' => '1', '_token' => $token],
        ]);
        $rewriteReference->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($rewriteReference)->getStatusCode())->toBe(409)
            ->and((int) $database->fetchOne('SELECT type FROM vdef_items WHERE id=901'))->toBe(5)
            ->and($database->fetchOne('SELECT value FROM vdef_items WHERE id=901'))->toBe('1')
            ->and($catalog->find(1)['revision'])->toBe($referenceRevision);
        $database->executeStatement('DELETE FROM vdef_items WHERE id=901');
        $queryRevision = $catalog->find(1)['revision'];
        $malformedQuery = $kernel->handle(Request::create('/graph-definitions/vdefs/1/items/0?type[]=6'));
        expect($malformedQuery->getStatusCode())->toBe(400, $malformedQuery->getContent())
            ->and($malformedQuery->getContent())->toContain('Invalid VDEF item type.')
            ->and($catalog->find(1)['revision'])->toBe($queryRevision);
        $itemPage = $kernel->handle(Request::create('/graph-definitions/vdefs/1/items/0'));
        expect($itemPage->getStatusCode())->toBe(200, $itemPage->getContent())
            ->and($itemPage->getContent())->toContain('src="/public/js/vdef-item.js" defer')
            ->and($itemPage->getContent())->not->toContain('addEventListener');
        $post = Request::create('/graph-definitions/vdefs/new', 'POST', [
            'vdef_edit' => ['id' => '0', 'name' => 'New VDEF', '_token' => $token],
        ]);
        $post->headers->set('Origin', 'http://localhost');
        $response = $kernel->handle($post);
        expect($response->getStatusCode())->toBe(303, $response->getContent())
            ->and($database->fetchOne('SELECT name FROM vdef WHERE id = 2'))->toBe('New VDEF');

        $missingToken = Request::create('/graph-definitions/vdefs/new', 'POST', [
            'vdef_edit' => ['id' => '0', 'name' => 'Blocked'],
        ]);
        $missingToken->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($missingToken)->getStatusCode())->toBe(422)
            ->and($database->fetchOne("SELECT id FROM vdef WHERE name = 'Blocked'"))->toBeFalse();

        $edit = $kernel->handle(Request::create('/graph-definitions/vdefs/1/edit'));
        expect($edit->getStatusCode())->toBe(200)
            ->and($edit->getContent())->toContain('vdef=CURRENT_DATA_SOURCE')
            ->and($edit->getContent())->toContain('&lt;VDEF&gt;');

        $itemPost = Request::create('/graph-definitions/vdefs/1/items/0', 'POST', [
            'vdef_item' => ['id' => '0', 'vdef_id' => '1', 'revision' => $catalog->find(1)['revision'], 'type' => '6', 'value' => 'custom item', '_token' => $token],
        ]);
        $itemPost->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($itemPost)->getStatusCode())->toBe(303);
        $itemId = (int) $database->fetchOne("SELECT id FROM vdef_items WHERE vdef_id = 1 AND value = 'custom item'");
        expect($itemId)->toBeGreaterThan(1);

        $malformedType = Request::create('/graph-definitions/vdefs/1/items/0', 'POST', [
            'vdef_item' => ['id' => '0', 'vdef_id' => '1', 'revision' => $catalog->find(1)['revision'], 'type' => ['6'], 'value' => 'malformed', '_token' => $token],
        ]);
        $malformedType->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($malformedType)->getStatusCode())->toBe(400);

        $reorder = Request::create('/graph-definitions/vdefs/1/items/reorder', 'POST', [
            'order' => ['items' => json_encode([$itemId, 1]), 'revision' => $catalog->find(1)['revision'], '_token' => $token],
        ]);
        $reorder->headers->set('Origin', 'http://localhost');
        $reorderResponse = $kernel->handle($reorder);
        expect($reorderResponse->getStatusCode())->toBe(303, $reorderResponse->getContent())
            ->and(array_map('intval', $database->fetchFirstColumn('SELECT id FROM vdef_items WHERE vdef_id = 1 ORDER BY sequence')))->toBe([$itemId, 1]);

        $remove = Request::create('/graph-definitions/vdefs/1/items/' . $itemId . '/delete', 'POST', [
            'confirm' => ['revision' => $catalog->find(1)['revision'], '_token' => $token],
        ]);
        $remove->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($remove)->getStatusCode())->toBe(303)
            ->and($database->fetchOne('SELECT id FROM vdef_items WHERE id = ?', [$itemId]))->toBeFalse();

        $deleteUrl = '/graph-definitions/vdefs/actions/delete?ids[]=1';
        $revisions = json_encode(['1' => $catalog->find(1)['revision']]);
        $tamperedDelete = Request::create($deleteUrl, 'POST', [
            'vdef_action' => ['selection' => '[2]', 'revisions' => $revisions, 'title_format' => '', '_token' => $token],
        ]);
        $tamperedDelete->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($tamperedDelete)->getStatusCode())->toBe(409);

        $blockedDelete = Request::create($deleteUrl, 'POST', [
            'vdef_action' => ['selection' => '[1]', 'revisions' => $revisions, 'title_format' => '', '_token' => $token],
        ]);
        $blockedDelete->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($blockedDelete)->getStatusCode())->toBe(409)
            ->and($database->fetchOne('SELECT name FROM vdef WHERE id = 1'))->toBe('<VDEF>');

        $duplicate = Request::create('/graph-definitions/vdefs/actions/duplicate?ids[]=1', 'POST', [
            'vdef_action' => ['selection' => '[1]', 'revisions' => $revisions, 'title_format' => '<vdef_title> copy', '_token' => $token],
        ]);
        $duplicate->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($duplicate)->getStatusCode())->toBe(303)
            ->and((int) $database->fetchOne("SELECT COUNT(*) FROM vdef WHERE name = '<VDEF> copy'"))->toBe(1);
    } finally {
        $kernel->shutdown();
    }
});
