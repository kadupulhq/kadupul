<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceCollectorPresentation;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\DeviceCollectorAssignments;
use Kadupul\Inventory\Domain\DeviceCollectorAssignment;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

dataset('save outcomes', function (): array {
    return [[null, 303], [true, 401], [false, 403]];
});

test('french presentation escapes names and preserves assignment values', function (?bool $unauthenticated, int $expectedStatus): void {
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
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $access->method('canManageDevices')->willReturn(true);
        $container->set(ConsoleAccess::class, $access);
        $device = new DeviceCollectorAssignment(7, '<router>', 4, 0);
        $port = $this->createMock(DeviceCollectorAssignments::class);
        $port->method('findVisible')->willReturn($device);
        $port->method('collectors')->willReturn([1 => 'Primary', 2 => '<Collector>', 3 => '<Collector>']);
        $save = $port->expects($this->once())->method('save')->with(42, $this->callback(fn($saved) => $saved->collectorId() === 2), $device->revision());
        if ($unauthenticated !== null) {
            $save->willThrowException(new \Kadupul\Inventory\Application\Query\InventoryAccessDenied($unauthenticated));
        }
        $container->set(DeviceCollectorAssignments::class, $port);
        $path = '/inventory/devices/7/collector';
        $response = $kernel->handle(Request::create($path, 'GET', [], ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('Affecter le collecteur de l’appareil')
            ->and($response->getContent())->toContain('&lt;router&gt;')
            ->and($response->getContent())->toContain('value="2">&lt;Collector&gt;')
            ->and($response->getContent())->toContain('value="3">&lt;Collector&gt;')
            ->and($response->getContent())->not->toContain('value="4"');
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        $token = (new \DOMXPath($document))->evaluate('string(//input[@name="device_collector[_token]"]/@value)');
        $fields = ['collector_id' => '2', 'revision' => $device->revision(), '_token' => $token];
        foreach (['', '9999', null] as $invalid) {
            $data = array_replace($fields, ['collector_id' => $invalid]);
            $request = Request::create($path, 'POST', ['device_collector' => $data], ['Cacti' => 'fixture']);
            $request->headers->set('Origin', 'http://localhost');
            $response = $kernel->handle($request);
            expect($response->getStatusCode())->toBe(422)
                ->and($response->getContent())->toContain('Sélectionnez un collecteur valide.');
        }
        $request = Request::create($path, 'POST', ['device_collector' => $fields], ['Cacti' => 'fixture']);
        $request->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($request)->getStatusCode())->toBe($expectedStatus);
    } finally {
        $kernel->shutdown();
    }
})->with('save outcomes');
