<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SiteLifecycle;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\DeleteSites;
use Kadupul\Inventory\Application\Command\DuplicateSites;
use Kadupul\Inventory\Application\Port\SiteLifecycle;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\Query\PrepareSiteAction;
use Kadupul\Inventory\Domain\NewSite;
use Kadupul\Inventory\Domain\Site;
use Kadupul\Inventory\Domain\SiteEditConflict;
use Kadupul\Inventory\Domain\SiteSelection;
use Kadupul\Inventory\Infrastructure\Legacy\LegacySiteLifecycle;
use Kadupul\Kernel;
use Kadupul\Tests\SiteAuditFixture;
use Symfony\Component\HttpFoundation\Request;

test('every field participates in the revision', function (): void {
    $site = new Site(7, 'Original', '');
    foreach (array_keys(NewSite::DEFAULTS) as $key) {
        $fields = $site->fields();
        $fields[$key] = $key === 'timezone' ? 'UTC' : (in_array($key, ['latitude', 'longitude', 'zoom'], true) ? '2' : 'Changed');
        $copy = clone $site;
        $copy->revise($fields['name'], $fields['notes'], $site->revision(), $fields);
        expect($copy->revision())->not->toBe($site->revision(), $key);
    }
});

test('duplication rule copies settings without changing the source', function (): void {
    $site = new Site(7, 'Tokyo', 'Notes', ['city' => 'Tokyo', 'timezone' => 'Asia/Tokyo']);
    $before = $site->revision();
    $copy = $site->duplicate('<site> backup');
    expect($copy->fields['name'])->toBe('Tokyo backup')
        ->and($copy->fields['timezone'])->toBe('Asia/Tokyo')
        ->and($site->revision())->toBe($before);
    $this->expectException(\InvalidArgumentException::class);
    $site->duplicate(str_repeat('x', 101));
});

test('invalid full edit does not partially mutate', function (): void {
    $site = new Site(7, 'Original', '');
    $revision = $site->revision();
    try {
        $site->revise('Changed', 'Changed', $revision, ['latitude' => '91']);
        $this->fail('Invalid coordinate accepted');
    } catch (\InvalidArgumentException) {
        expect($site->revision())->toBe($revision);
    }
});

dataset('invalid selections', function (): iterable {
    foreach ([[], [0], [-1], ['01'], ['1e2'], [1, '1'], [4294967296], [[1]], range(1, 101), [2 => 1], ['id' => 1]] as $ids) {
        yield [$ids];
    }
});

test('selections are bounded and reject ambiguous ids', function (array $ids): void {
    $this->expectException(\InvalidArgumentException::class);
    SiteSelection::validateIds($ids);
})->with('invalid selections');

test('selection orders locks deterministically', function (): void {
    $selection = new SiteSelection([12 => str_repeat('a', 64), 2 => str_repeat('b', 64)]);
    expect(array_keys($selection->revisions))->toBe([2, 12]);
});

test('application use cases authorize before persistence', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(null);
    $sites = $this->createMock(SiteLifecycle::class);
    $sites->expects($this->never())->method('find');
    $sites->expects($this->never())->method('delete');
    $sites->expects($this->never())->method('duplicate');
    foreach ([new PrepareSiteAction($access, $sites), new DeleteSites($access, $sites), new DuplicateSites($access, $sites)] as $command) {
        expect(fn() => $command($command instanceof PrepareSiteAction ? [7] : new SiteSelection([7 => str_repeat('a', 64)]), '<site> copy'))->toThrow(function (InventoryAccessDenied $error): void {
            expect($error->unauthenticated)->toBeTrue();
        }, message: 'Anonymous operation accepted');
    }
});

test('confirmation rejects csrf tampering and stale snapshots', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $access->method('canManageDevices')->willReturn(true);
        $container->set(ConsoleAccess::class, $access);
        $site = new Site(7, '<Site>', '');
        $sites = $this->createMock(SiteLifecycle::class);
        $sites->method('find')->willReturn([$site]);
        $sites->expects($this->once())->method('delete')->willThrowException(new SiteEditConflict('This site changed. Reload it before saving.'));
        $container->set(SiteLifecycle::class, $sites);
        $path = '/inventory/sites/delete?ids[]=7';
        $page = $kernel->handle(Request::create($path));
        expect($page->getStatusCode())->toBe(200)
            ->and($page->getContent())->toContain('&lt;Site&gt;');
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent());
        $xpath = new \DOMXPath($document);
        $data = ['selection' => json_encode([7 => $site->revision()]), '_token' => $xpath->evaluate('string(//input[@name="site_action[_token]"]/@value)')];
        foreach ([false, true] as $origin) {
            $request = Request::create($path, 'POST', ['site_action' => $data]);
            if ($origin) {
                $request->headers->set('Origin', 'http://localhost');
            }
            $response = $kernel->handle($request);
            expect($response->getStatusCode())->toBe($origin ? 409 : 422)
                ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
        }
        $request = Request::create($path, 'POST', ['site_action' => array_replace($data, ['selection' => json_encode([8 => $site->revision()])])]);
        $request->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($request)->getStatusCode())->toBe(422);
    } finally {
        $kernel->shutdown();
    }
});

test('collector exception requires an actual sites route', function (): void {
    $directory = sys_get_temp_dir() . '/kadupul-site-config-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    file_put_contents($directory . '/include/config.php', '<?php $poller_id = 2;');
    try {
        foreach ([null, 'inventory_devices', 'inventory_site_action', 'platform_about', 'platform_about_legacy'] as $route) {
            $stack = new \Symfony\Component\HttpFoundation\RequestStack();
            if ($route !== null) {
                $request = Request::create('/?route=inventory_sites');
                $request->attributes->set('_route', $route);
                $stack->push($request);
            }
            expect(fn() => (new \Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration($directory, $stack))->values())->toThrow(function (\RuntimeException $error) use (&$route): void {
                expect($error->getMessage())->toContain(in_array($route, ['inventory_site_action', 'platform_about', 'platform_about_legacy'], true) ? 'Online primary configuration' : 'outside supported online collector administration routes');
            }, message: 'Collector configuration was accepted');
        }
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

test('compatibility route never replays legacy mutations', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $access->method('canManageDevices')->willReturn(true);
        $kernel->getContainer()->get('test.service_container')->set(ConsoleAccess::class, $access);
        $response = $kernel->handle(Request::create('/inventory/sites/legacy', 'POST', ['action' => 'actions', 'selected_items' => 'malicious serialized input']));
        expect($response->getStatusCode())->toBe(409);
        $response = $kernel->handle(Request::create('/inventory/sites/legacy?action=edit&id=7'));
        expect($response->headers->get('Location'))->toBe('/inventory/sites/7/edit');
        $response = $kernel->handle(Request::create('/inventory/sites/legacy?action=edit&id=0'));
        expect($response->headers->get('Location'))->toBe('/inventory/sites/new')
            ->and($kernel->handle(Request::create('/inventory/sites/legacy?action=edit&id[]=7'))->getStatusCode())->toBe(400)
            ->and($kernel->handle(Request::create('/inventory/sites/legacy?action=save'))->getStatusCode())->toBe(405);
    } finally {
        $kernel->shutdown();
    }
});

dataset('audited operations', function (): iterable {
    yield 'authorized deletion' => ['delete', 'success', 'allowed', 'succeeded'];
    yield 'authorized duplication' => ['duplicate', 'success', 'allowed', 'succeeded'];
    yield 'deletion revoked at persistence' => ['delete', 'revoked', 'denied', 'denied'];
    yield 'duplication revoked at persistence' => ['duplicate', 'revoked', 'denied', 'denied'];
    yield 'stale deletion after authorization' => ['delete', 'stale', 'allowed', 'failed'];
    yield 'duplication error after authorization' => ['duplicate', 'failure', 'allowed', 'failed'];
    yield 'deletion error after authorization' => ['delete', 'failure', 'allowed', 'failed'];
});

test('bulk audit records each site only after resolution', function (string $operation, string $mode, string $decision, string $outcome): void {
    $fixture = new SiteAuditFixture();
    $fixture->writer->exec("INSERT INTO sites (id, name, city, zoom) VALUES (2, 'Second', 'Paris', '12'), (5, 'Fifth', 'Tokyo', '12'); INSERT INTO host (id, site_id) VALUES (1, 2)");
    $fixture->allowed = $mode !== 'revoked';
    $sites = new LegacySiteLifecycle($fixture->connection, $fixture->access(), $fixture->audit());
    $revisions = [];
    foreach ($sites->find([5, 2]) as $site) {
        $revisions[$site->id] = $site->revision();
    }
    if ($mode === 'stale') {
        $fixture->observer->exec("UPDATE sites SET city = 'Lyon' WHERE id = 5");
    }
    if ($mode === 'failure') {
        $fixture->failOn('INSERT', 'settings');
    }
    $before = $fixture->observer->query('SELECT id, name, city FROM sites ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    try {
        if ($operation === 'delete') {
            $sites->delete(42, new SiteSelection($revisions));
        } else {
            expect($sites->duplicate(42, new SiteSelection($revisions), 'password=hunter2-audit-marker <site>'))->toBe([6, 7]);
        }
        expect($mode)->toBe('success');
    } catch (InventoryAccessDenied) {
        expect($mode)->toBe('revoked');
    } catch (SiteEditConflict) {
        expect($mode)->toBe('stale');
    } catch (\PDOException $error) {
        expect($mode)->toBe('failure')
            ->and($error->getMessage())->toContain('private-failure-marker');
    }
    $fixture->assertRecords('inventory.site.' . $operation, ['2', '5'], $decision, $outcome, ['hunter2-audit-marker', 'Second', 'Fifth']);
    $committed = $before;
    if ($mode === 'success') {
        $committed = $operation === 'delete' ? [] : [...$before, ['id' => 6, 'name' => 'password=hunter2-audit-marker Second', 'city' => 'Paris'], ['id' => 7, 'name' => 'password=hunter2-audit-marker Fifth', 'city' => 'Tokyo']];
    }
    foreach ($fixture->records as $record) {
        expect($record['sites'])->toBe($committed);
    }
})->with('audited operations');

test('deleting a site removes its tree items settings and report references', function (): void {
    $fixture = new SiteAuditFixture();
    $fixture->writer->exec("INSERT INTO sites (id, name, city, zoom) VALUES (2, 'Berlin', 'Berlin', '12'), (5, 'Oslo', 'Oslo', '12')");
    $fixture->writer->exec('INSERT INTO graph_tree_items (id, graph_tree_id, parent, site_id, title) VALUES (10, 1, 0, 2, \'\'), (11, 1, 0, 5, \'\'), (12, 1, 0, 0, \'Header\')');
    $fixture->writer->exec('INSERT INTO settings_tree (user_id, graph_tree_item_id, status) VALUES (42, 10, 1), (42, 11, 0), (42, 12, 1)');
    $fixture->writer->exec('INSERT INTO reports_items (id, report_id, site_id) VALUES (1, 9, 2), (2, 9, 5)');

    $sites = new LegacySiteLifecycle($fixture->connection, $fixture->access(), $fixture->audit());
    $found = $sites->find([2]);
    $sites->delete(42, new SiteSelection([2 => $found[0]->revision()]));

    expect(array_map('intval', $fixture->observer->query('SELECT id FROM graph_tree_items ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)))->toBe([11, 12])
        ->and(array_map('intval', $fixture->observer->query('SELECT graph_tree_item_id FROM settings_tree ORDER BY graph_tree_item_id')->fetchAll(\PDO::FETCH_COLUMN)))->toBe([11, 12])
        ->and(array_map(
            static fn(array $r): array => [(int) $r['id'], (int) $r['site_id']],
            $fixture->observer->query('SELECT id, site_id FROM reports_items ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC),
        ))->toBe([[1, 0], [2, 5]])
        ->and((string) $fixture->observer->query("SELECT COUNT(*) FROM settings WHERE name = 'time_last_change_branch'")->fetchColumn())->toBe('1');
});
