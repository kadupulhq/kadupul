<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyDevices;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\DeviceLocations;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

test('compatibility links never replay mutations', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $config = $this->createMock(LegacyConfiguration::class);
        $config->method('values')->willReturn(['forced_locale' => 'fr-FR']);
        $container->set(LegacyConfiguration::class, $config);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT,value TEXT)');
        $db = $this->createMock(DatabaseConnection::class);
        $db->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $db);
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $access->method('canManageDevices')->willReturn(true);
        $container->set(ConsoleAccess::class, $access);
        $locations = $this->createMock(DeviceLocations::class);
        $locations->expects($this->once())->method('matching')->with(42, 'rack')->willReturn(['rack <A>']);
        $container->set(DeviceLocations::class, $locations);
        $base = '/inventory/devices/legacy';
        foreach (['?action=edit' => '/inventory/devices/new','?action=edit&host_template_id=2' => '/inventory/devices/new?host_template_id=2','?action=edit&host_template_id=0' => '/inventory/devices/new?host_template_id=0','?action=edit&id=7' => '/inventory/devices/7/edit','?action=gt_remove&host_id=7&id=2' => '/inventory/devices/7/associations/graph','?action=query_add&host_id=7' => '/inventory/devices/7/associations/query','?action=repopulate&host_id=7' => '/inventory/devices/7/maintenance','?action=ping_host&id=7' => '/inventory/devices/7/maintenance'] as $query => $target) {
            $response = $kernel->handle(Request::create($base . $query));
            expect($response->getStatusCode())->toBe(302)
                ->and($response->headers->get('Location'))->toBe($target)
                ->and($response->headers->get('Cache-Control'))->toContain('no-store');
        }
        $response = $kernel->handle(Request::create($base . '?filter=rack&site_id=0&host_template_id=2&poller_id=3&location=&host_status=-4'));
        expect($response->getStatusCode())->toBe(302);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $filters);
        expect($filters['template'])->toBe('2')
            ->and($filters['collector'])->toBe('3')
            ->and($filters['location_mode'])->toBe('exact')
            ->and($filters['status'])->toBe('not-up');
        foreach (['Undefined', 'Indéfini', 'Undefiniert', '未定义', ''] as $undefined) {
            $response = $kernel->handle(Request::create($base . '?location=' . rawurlencode($undefined)));
            expect($response->getStatusCode())->toBe(302);
            parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $filters);
            expect($filters['location_mode'])->toBe('exact')
                ->and($filters['location'])->toBe('');
        }
        $response = $kernel->handle(Request::create($base . '?location=' . rawurlencode('Rack Undefined')));
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $filters);
        expect($filters['location'])->toBe('Rack Undefined');

        foreach (['10' => '25', '30' => '50', '100' => '100', '250' => '100', '5000' => '100'] as $rows => $size) {
            $response = $kernel->handle(Request::create($base . '?rows=' . $rows));
            expect($response->getStatusCode())->toBe(302);
            parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $filters);
            expect($filters['size'])->toBe($size);
        }
        foreach (['0', '-2', 'garbage', '10000000000000000000'] as $rows) {
            expect($kernel->handle(Request::create($base . '?rows=' . $rows))->getStatusCode())->toBe(400);
        }
        foreach (['?action=edit&host_template_id[]=2','?action=edit&host_template_id=-1','?action=edit&host_template_id=bogus','?action=edit&id[]=7','?action=edit&id=-1','?host_status=invalid','?host_template_id=999999999','?location[]=rack'] as $query) {
            expect($kernel->handle(Request::create($base . $query))->getStatusCode())->toBe(400);
        }
        $response = $kernel->handle(Request::create($base . '?action=save', 'POST', ['id' => '7','description' => 'overwrite'], ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(409)
            ->and($response->getContent())->toContain('ancien formulaire a expiré')
            ->and($kernel->handle(Request::create($base . '?action=save'))->getStatusCode())->toBe(405);
        foreach ([str_repeat('x', 201), "\xff", "bad\0term"] as $invalidTerm) {
            $response = $kernel->handle(Request::create($base . '?action=ajax_locations&term=' . rawurlencode($invalidTerm), 'GET', [], ['Cacti' => 'fixture']));
            expect($response->getStatusCode())->toBe(400)
                ->and($response->getContent())->toBe('Recherche de localisation invalide.');
        }
        $response = $kernel->handle(Request::create($base . '?action=ajax_locations&term=rack'));
        expect(json_decode($response->getContent(), true))->toBe([['label' => 'rack <A>','value' => 'rack <A>']]);
    } finally {
        $kernel->shutdown();
    }
});
