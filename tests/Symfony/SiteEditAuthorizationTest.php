<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SiteEditAuthorization;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\SiteEditor;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\Site;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;

test('save failure preserves status', function (bool $anonymous, bool $atPersistence, bool $persistenceFailure = false): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $actor = new Actor(42, 'operator');
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturnOnConsecutiveCalls($actor, $actor, $anonymous && !$atPersistence ? null : $actor);
        $access->method('canManageDevices')->willReturnOnConsecutiveCalls(true, true, $atPersistence);
        $container->set(ConsoleAccess::class, $access);
        $site = new Site(12, 'Original', '');
        $revision = $site->revision();
        $sites = $this->createMock(SiteEditor::class);
        $sites->expects($this->exactly($atPersistence ? 3 : 2))->method('find')->with(12)->willReturn($site);
        if ($atPersistence) {
            $failure = $persistenceFailure ? new \RuntimeException('private adapter diagnostic') : new InventoryAccessDenied($anonymous);
            $sites->expects($this->once())->method('save')->willThrowException($failure);
        } else {
            $sites->expects($this->never())->method('save');
        }
        $container->set(SiteEditor::class, $sites);
        $path = '/inventory/sites/12/edit';
        $page = $kernel->handle(Request::create($path));
        expect($page->getStatusCode())->toBe(200);
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent());
        $token = (new \DOMXPath($document))->evaluate('string(//input[@name="site_edit[_token]"]/@value)');
        expect($token)->not->toBe('');
        $request = Request::create($path, 'POST', ['site_edit' => ['name' => 'Changed', 'notes' => '', 'revision' => $revision, '_token' => $token]]);
        $request->headers->set('Origin', 'http://localhost');
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe($persistenceFailure ? 502 : ($anonymous ? 401 : 403));
        if ($persistenceFailure) {
            expect($response->getContent())->toContain('Save outcome is uncertain. Reload the site before retrying.')
                ->and($response->getContent())->not->toContain('private adapter diagnostic');
        }
        expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    } finally {
        $kernel->shutdown();
    }
})->with('revocations');

dataset('revocations', function (): iterable {
    yield 'session lost before command' => [true, false];
    yield 'realm lost before command' => [false, false];
    yield 'session lost before persistence' => [true, true];
    yield 'realm lost before persistence' => [false, true];
    yield 'generic persistence failure without retry' => [false, true, true];
});
