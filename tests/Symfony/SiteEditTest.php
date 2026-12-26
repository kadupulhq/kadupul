<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SiteEdit;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\EditSite;
use Kadupul\Inventory\Application\Command\SiteNotFound;
use Kadupul\Inventory\Application\Port\SiteEditor;
use Kadupul\Inventory\Application\Query\FindEditableSite;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\Site;
use Kadupul\Inventory\Domain\SiteEditConflict;
use Kadupul\Inventory\Infrastructure\Legacy\LegacySiteEditor;
use Kadupul\Inventory\Infrastructure\Symfony\SiteListParameters;
use Kadupul\Tests\SiteAuditFixture;

test('site revision and unicode bounds', function (): void {
    $site = new Site(12, 'Old', '');
    $revision = $site->revision();
    $site->revise(' ' . str_repeat('🌏', 100) . ' ', str_repeat('🌟', 1024), $revision);
    expect($site->name())->toBe(str_repeat('🌏', 100))
        ->and($site->notes())->toBe(str_repeat('🌟', 1024))
        ->and($site->revision())->not->toBe($revision);
    $revision = $site->revision();
    $site->revise($site->name(), '', $revision);
    expect($site->revision())->not->toBe($revision)
        ->and($site->notes())->toBe('');
});

test('validation is atomic', function (string $name, string $notes): void {
    $site = new Site(12, 'Old', 'Original');
    $revision = $site->revision();
    try {
        $site->revise($name, $notes, $revision);
        $this->fail('Invalid site text was accepted.');
    } catch (\InvalidArgumentException) {
        expect($site->revision())->toBe($revision);
    }
})->with('invalid text');

dataset('invalid text', function (): iterable {
    foreach ([' ', str_repeat('東', 101), "a\0b", "\0Name", "Name\0", "\xff"] as $i => $name) {
        yield "name $i" => [$name, 'Valid'];
    }
    foreach ([str_repeat('東', 1025), "a\0b", "\xff"] as $i => $notes) {
        yield "notes $i" => ['Changed', $notes];
    }
});

test('stale revision cannot mutate site', function (): void {
    $site = new Site(12, 'Original', 'Original');
    $revision = $site->revision();
    try {
        $site->revise('Changed', '', 'old-revision');
        $this->fail('Stale edit accepted.');
    } catch (SiteEditConflict) {
        expect($site->revision())->toBe($revision);
    }
});

test('query and command authorize before reading', function (?Actor $actor): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn($actor);
    $access->method('canManageDevices')->willReturn(false);
    $sites = $this->createMock(SiteEditor::class);
    $sites->expects($this->never())->method('find');
    $sites->expects($this->never())->method('save');
    expect(fn() => (new FindEditableSite($access, $sites))(12))->toThrow(function (InventoryAccessDenied $error) use (&$actor): void {
        expect($error->unauthenticated)->toBe($actor === null);
    }, message: 'Unauthorized read accepted.');
    $this->expectException(InventoryAccessDenied::class);
    (new EditSite($access, $sites))(12, 'Name', '', 'revision');
})->with('denied actors');

dataset('denied actors', function (): iterable {
    yield [null];
    yield [new Actor(42, 'viewer')];
});

test('query and command use site port and current actor', function (): void {
    $access = authorized();
    $site = new Site(12, 'Original', 'Original');
    $revision = $site->revision();
    $sites = $this->createMock(SiteEditor::class);
    $sites->expects($this->exactly(2))->method('find')->with(12)->willReturn($site);
    $sites->expects($this->once())->method('save')->with(42, $site, $revision);
    expect((new FindEditableSite($access, $sites))(12))->toBe($site);
    (new EditSite($access, $sites))(12, 'Changed', 'Notes', $revision);
    expect($site->name())->toBe('Changed')
        ->and($site->notes())->toBe('Notes');
});

test('missing site is never created', function (): void {
    $sites = $this->createMock(SiteEditor::class);
    $sites->method('find')->willReturn(null);
    $sites->expects($this->never())->method('save');
    expect((new FindEditableSite(authorized(), $sites))(12))->toBeNull();
    $this->expectException(SiteNotFound::class);
    (new EditSite(authorized(), $sites))(12, 'Name', '', 'revision');
});

test('navigation context is validated and cannot supply return url', function (): void {
    expect(SiteListParameters::context(['list' => ['q' => 'Tokyo', 'page' => '2', 'size' => '50', 'direction' => 'desc', 'return_url' => 'https://attacker.invalid/']]))->toBe(['q' => 'Tokyo', 'page' => 2, 'size' => 50, 'direction' => 'desc']);
    $this->expectException(\InvalidArgumentException::class);
    SiteListParameters::context(['list' => 'invalid']);
});

function authorized(): ConsoleAccess
{
    $access = test()->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);
    return $access;
}

dataset('audited edits', function (): iterable {
    yield 'authorized success' => ['success', 'allowed', 'succeeded'];
    yield 'revoked at persistence' => ['revoked', 'denied', 'denied'];
    yield 'stale revision after authorization' => ['stale', 'allowed', 'failed'];
    yield 'operational error after authorization' => ['failure', 'allowed', 'failed'];
});

test('edit audit records only the resolved outcome', function (string $mode, string $decision, string $outcome): void {
    $fixture = new SiteAuditFixture();
    $fixture->writer->exec("INSERT INTO sites (id, name, city, notes, zoom) VALUES (7, 'Original', 'Paris', '', '12')");
    $fixture->allowed = $mode !== 'revoked';
    if ($mode === 'failure') {
        $fixture->failOn('UPDATE', 'sites');
    }
    $editor = new LegacySiteEditor($fixture->connection, $fixture->access(), $fixture->audit());
    $site = $editor->find(7);
    $revision = $site->revision();
    $site->revise('audit-name-marker', 'password=hunter2-audit-marker', $revision);
    if ($mode === 'stale') {
        $fixture->observer->exec("UPDATE sites SET city = 'Lyon' WHERE id = 7");
    }
    try {
        $editor->save(42, $site, $revision);
        expect($mode)->toBe('success');
    } catch (InventoryAccessDenied) {
        expect($mode)->toBe('revoked');
    } catch (SiteEditConflict) {
        expect($mode)->toBe('stale');
    } catch (\PDOException $error) {
        expect($mode)->toBe('failure')
            ->and($error->getMessage())->toContain('private-failure-marker');
    }
    $fixture->assertRecords('inventory.site.edit', ['7'], $decision, $outcome, ['audit-name-marker', 'hunter2-audit-marker']);
    expect($fixture->records[0]['sites'])->toBe([['id' => 7, 'name' => $mode === 'success' ? 'audit-name-marker' : 'Original', 'city' => $mode === 'stale' ? 'Lyon' : 'Paris']]);
})->with('audited edits');
