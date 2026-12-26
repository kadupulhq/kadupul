<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SiteCreate;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\CreateSite;
use Kadupul\Inventory\Application\Port\SiteCreator;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\NewSite;
use Kadupul\Inventory\Infrastructure\Legacy\LegacySiteCreator;
use Kadupul\Inventory\Infrastructure\Legacy\SiteWriteAudit;
use Kadupul\Kernel;
use Kadupul\Tests\SiteAuditFixture;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

test('creation validates and normalizes all fields', function (): void {
    $site = new NewSite(['name' => ' 東京 ', 'notes' => str_repeat('🌏', 1024), 'city' => str_repeat('東', 50), 'latitude' => '-90', 'longitude' => '180.0000000000', 'timezone' => 'UTC', 'zoom' => '23']);
    expect($site->fields['name'])->toBe('東京')
        ->and($site->fields['latitude'])->toBe('-90')
        ->and($site->fields['longitude'])->toBe('180.0000000000')
        ->and($site->fields['timezone'])->toBe('UTC')
        ->and(array_keys($site->fields))->toBe(array_keys(NewSite::DEFAULTS));
    $defaults = new NewSite(['name' => 'New']);
    expect($defaults->fields['latitude'])->toBe('0')
        ->and($defaults->fields['zoom'])->toBe('12');
});

dataset('invalid fields', function (): iterable {
    foreach (['name' => ['', str_repeat('東', 101), "a\0b"], 'notes' => [str_repeat('東', 1025)], 'city' => [str_repeat('x', 51)], 'timezone' => ['Invalid/Zone'], 'latitude' => ['90.1', '-90.1', 'NaN', '1e2', '1.12345678901'], 'longitude' => ['180.1'], 'zoom' => ['24', '-1', '0.5'], 'address1' => [[1], "\xff"]] as $field => $values) {
        foreach ($values as $index => $value) {
            yield $field . $index => [[$field => $value]];
        }
    }
    yield 'unexpected id' => [['id' => '42']];
});

test('invalid data cannot reach persistence', function (array $fields): void {
    $creator = $this->createMock(SiteCreator::class);
    $creator->expects($this->never())->method('create');
    $this->expectException(\InvalidArgumentException::class);
    (new CreateSite(access(), $creator))(array_replace(['name' => 'Valid'], $fields));
})->with('invalid fields');

test('use case passes actor and validated data to port', function (): void {
    $creator = $this->createMock(SiteCreator::class);
    $creator->expects($this->once())->method('create')->with(42, $this->callback(static fn(NewSite $site): bool => $site->fields['name'] === 'Tokyo'))->willReturn(7);
    expect((new CreateSite(access(), $creator))(['name' => ' Tokyo ']))->toBe(7);
});

test('unauthorized creation does not reach port', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(null);
    $creator = $this->createMock(SiteCreator::class);
    $creator->expects($this->never())->method('create');
    $this->expectException(InventoryAccessDenied::class);
    (new CreateSite($access, $creator))(['name' => 'Denied']);
});

function access(): ConsoleAccess
{
    $access = test()->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);

    return $access;
}

dataset('requests', function (): iterable {
    yield 'success' => ['success', 303];
    yield 'extra field' => ['extra', 422];
    yield 'invalid name' => ['invalid', 422];
    yield 'missing csrf' => ['csrf', 422];
    yield 'revoked at persistence' => ['revoked', 403];
    yield 'uncertain write' => ['failure', 502];
});

test('symfony form routes only validated authorized posts', function (string $mode, int $expected): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->set(ConsoleAccess::class, access());
        $creator = $this->createMock(SiteCreator::class);
        if ($mode === 'revoked') {
            $creator->expects($this->once())->method('create')->willThrowException(new InventoryAccessDenied(false));
        } elseif ($mode === 'failure') {
            $creator->expects($this->once())->method('create')->willThrowException(new \RuntimeException('private-sql-host'));
        } elseif ($mode === 'success') {
            $creator->expects($this->once())->method('create')->willReturn(7);
        } else {
            $creator->expects($this->never())->method('create');
        }
        $container->set(SiteCreator::class, $creator);
        $token = $container->get(CsrfTokenManagerInterface::class)->getToken('inventory_site_create')->getValue();
        $data = ['name' => $mode === 'invalid' ? '' : 'Tokyo', '_token' => $token];
        if ($mode === 'extra') {
            $data['id'] = '99';
        }
        if ($mode === 'csrf') {
            unset($data['_token']);
        }
        $request = Request::create('/inventory/sites/new', 'POST', ['site_create' => $data]);
        if ($mode !== 'csrf') {
            $request->headers->set('Origin', 'http://localhost');
        }
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe($expected, substr(strip_tags($response->getContent()), 0, 900))
            ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($response->getContent())->not->toContain('private-sql-host');
        if ($mode === 'success') {
            expect($response->headers->get('Location'))->toContain('/inventory/sites/7/edit');
        }
    } finally {
        $kernel->shutdown();
    }
})->with('requests');

dataset('audited creations', function (): iterable {
    yield 'authorized success' => ['success', 'allowed', 'succeeded'];
    yield 'revoked at persistence' => ['revoked', 'denied', 'denied'];
    yield 'operational error after authorization' => ['failure', 'allowed', 'failed'];
});

test('creation audit records only the resolved outcome', function (string $mode, string $decision, string $outcome): void {
    $fixture = new SiteAuditFixture();
    $fixture->allowed = $mode !== 'revoked';
    if ($mode === 'failure') {
        $fixture->failOn('INSERT', 'settings');
    }
    $creator = new LegacySiteCreator($fixture->connection, $fixture->access(), $fixture->audit());
    $site = new NewSite(['name' => 'audit-name-marker', 'notes' => 'password=hunter2-audit-marker']);
    try {
        $id = $creator->create(42, $site);
        expect($mode)->toBe('success');
    } catch (InventoryAccessDenied) {
        expect($mode)->toBe('revoked');
    } catch (\PDOException $error) {
        expect($mode)->toBe('failure')
            ->and($error->getMessage())->toContain('private-failure-marker');
    }
    $fixture->assertRecords('inventory.site.create', [$mode === 'success' ? (string) $id : 'new'], $decision, $outcome, ['audit-name-marker', 'hunter2-audit-marker']);
    // The observer connection sees only committed rows at the moment of recording.
    expect($fixture->records[0]['sites'])->toBe($mode === 'success' ? [['id' => $id, 'name' => 'audit-name-marker', 'city' => '']] : []);
})->with('audited creations');

test('unavailable audit sink cannot replace a committed creation', function (): void {
    $fixture = new SiteAuditFixture();
    $trail = $this->createMock(\Kadupul\IdentityAccess\Contract\AuditTrail::class);
    $trail->expects($this->once())->method('record')->willThrowException(new \RuntimeException('Audit sink is unavailable.'));
    $creator = new LegacySiteCreator($fixture->connection, $fixture->access(), new SiteWriteAudit($trail));
    expect($creator->create(42, new NewSite(['name' => 'Committed'])))->toBe(1)
        ->and($fixture->observer->query('SELECT name FROM sites WHERE id = 1')->fetchColumn())->toBe('Committed');
});
