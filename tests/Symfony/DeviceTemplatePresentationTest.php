<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceTemplatePresentation;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\DeviceTemplateAssignments;
use Kadupul\Inventory\Domain\DeviceTemplateAssignment;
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
        $device = new DeviceTemplateAssignment(7, '<router>', 0, 1);
        $port = $this->createMock(DeviceTemplateAssignments::class);
        $port->method('findVisible')->willReturn($device);
        $port->method('templates')->willReturn([2 => '<Template>', 3 => '<Template>']);
        $port->expects($this->once())->method('save')->with(42, $this->callback(fn($saved) => $saved->templateId() === 2), $device->revision());
        $container->set(DeviceTemplateAssignments::class, $port);
        $path = '/inventory/devices/7/template';
        $response = $kernel->handle(Request::create($path, 'GET', [], ['Cacti' => 'fixture']));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getContent())->toContain('Attribuer un modèle d’appareil')
            ->and($response->getContent())->toContain('&lt;router&gt;')
            ->and($response->getContent())->toContain('value="2">&lt;Template&gt;')
            ->and($response->getContent())->toContain('value="3">&lt;Template&gt;');
        $saved = $kernel->handle(Request::create($path . '?saved=1', 'GET', [], ['Cacti' => 'fixture']));
        expect($saved->getStatusCode())->toBe(200)
            ->and($saved->getContent())->toContain('Modèle d’appareil mis à jour.')
            ->and($saved->getContent())->not->toContain('Modèle d’appareil attribué.');
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        $token = (new \DOMXPath($document))->evaluate('string(//input[@name="device_template[_token]"]/@value)');
        $fields = ['template_id' => '2', 'revision' => $device->revision(), '_token' => $token];
        foreach (['', '9999', null] as $invalid) {
            $data = array_replace($fields, ['template_id' => $invalid]);
            $request = Request::create($path, 'POST', ['device_template' => $data], ['Cacti' => 'fixture']);
            $request->headers->set('Origin', 'http://localhost');
            $response = $kernel->handle($request);
            expect($response->getStatusCode())->toBe(422)
                ->and($response->getContent())->toContain('Sélectionnez un modèle d’appareil valide.');
        }
        $request = Request::create($path, 'POST', ['device_template' => $fields], ['Cacti' => 'fixture']);
        $request->headers->set('Origin', 'http://localhost');
        expect($kernel->handle($request)->getStatusCode())->toBe(303);
        $device->assign(2, $device->revision());
        $saved = $kernel->handle(Request::create($path . '?saved=1', 'GET', [], ['Cacti' => 'fixture']));
        expect($saved->getStatusCode())->toBe(200)
            ->and($saved->getContent())->toContain('Modèle d’appareil mis à jour.');
    } finally {
        $kernel->shutdown();
    }
});
