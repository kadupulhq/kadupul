<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceRemovalPresentation;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\DeviceRemovals;
use Kadupul\Inventory\Domain\DeviceRemoval;
use Kadupul\Inventory\Domain\DeviceRemovalPolicy;
use Kadupul\Inventory\Domain\DeviceState;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

test('french presentation escapes names and preserves assignment values', function (): void {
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
        $device = new DeviceRemoval(new DeviceState(7, '<router>', 'router.invalid', true, 0, 1, 0), [11], [12]);
        $port = $this->createMock(DeviceRemovals::class);
        $port->method('findVisible')->willReturn([$device]);
        $port->expects($this->once())->method('remove')->with(42, $this->callback(fn($selection) => $selection->revisions === [7 => $device->revision()]), DeviceRemovalPolicy::Retain);
        $container->set(DeviceRemovals::class, $port);
        $path = '/inventory/devices/remove?ids[]=7';
        $response = $kernel->handle(Request::create($path, 'GET', [], ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('Supprimer les appareils')
            ->and($response->getContent())->toContain('&lt;router&gt;');
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        $token = (new \DOMXPath($document))->evaluate('string(//input[@name="device_removal[_token]"]/@value)');
        $fields = ['selection' => json_encode([7 => $device->revision()]), '_token' => $token, 'policy' => 'retain'];
        foreach (['', 'null', '{}', '{"8":"' . $device->revision() . '"}'] as $invalid) {
            $request = Request::create($path, 'POST', ['device_removal' => array_replace($fields, ['selection' => $invalid])], ['Cacti' => 'fixture']);
            $request->headers->set('Origin', 'http://localhost');
            expect($kernel->handle($request)->getStatusCode())->toBe(422);
        }
        foreach (['', 'invalid', null] as $invalid) {
            $request = Request::create($path, 'POST', ['device_removal' => array_replace($fields, ['policy' => $invalid])], ['Cacti' => 'fixture']);
            $request->headers->set('Origin', 'http://localhost');
            expect($kernel->handle($request)->getStatusCode())->toBe(422);
        }
        $request = Request::create($path, 'POST', ['device_removal' => $fields], ['Cacti' => 'fixture']);
        $request->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($request)->getStatusCode())->toBe(303);
    } finally {
        $kernel->shutdown();
    }
});
