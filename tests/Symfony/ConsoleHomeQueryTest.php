<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ConsoleHomeQuery;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Port\ConsoleHomeContent;
use Kadupul\Platform\Application\Port\ProductVersion;
use Kadupul\Platform\Application\Query\ConsoleHomeAccessDenied;
use Kadupul\Platform\Application\Query\ViewConsoleHome;
use Kadupul\Platform\Application\ReadModel\ConsoleCollectorStatus;
use Kadupul\Platform\Application\ReadModel\ConsoleHomeContent as Content;
use Kadupul\Platform\Application\ReadModel\ProductRelease;

dataset('refused actors', function (): iterable {
    yield 'anonymous' => [null, null, true];
    yield 'no console realm' => [new Actor(3, 'operator'), null, false];
    yield 'identity changed between checks' => [new Actor(3, 'operator'), new Actor(4, 'other'), false];
});

test('refused visitors cannot read home content or release', function (?Actor $actor, ?Actor $consoleActor, bool $anonymous): void {
    $authenticated = $this->createMock(AuthenticatedAccess::class);
    $authenticated->method('authenticatedActor')->willReturn($actor);
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn($consoleActor);
    $content = $this->createMock(ConsoleHomeContent::class);
    $content->expects($this->never())->method('forActor');
    $version = $this->createMock(ProductVersion::class);
    $version->expects($this->never())->method('release');

    expect(fn() => (new ViewConsoleHome($authenticated, $console, $content, $version))())->toThrow(function (ConsoleHomeAccessDenied $denied) use (&$anonymous): void {
        expect($denied->anonymous)->toBe($anonymous);
    }, message: 'Expected denied access.');
})->with('refused actors');

test('authorized console receives the collector state without http or session dependencies', function (): void {
    $actor = new Actor(3, 'operator');
    $authenticated = $this->createMock(AuthenticatedAccess::class);
    $authenticated->method('authenticatedActor')->willReturn($actor);
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn($actor);
    $status = new Content(false, new ConsoleCollectorStatus('recovery', 37));
    $content = $this->createMock(ConsoleHomeContent::class);
    $content->expects($this->once())->method('forActor')->with($actor)->willReturn($status);
    $release = new ProductRelease('1.3.0', '1');
    $version = $this->createMock(ProductVersion::class);
    $version->method('release')->willReturn($release);

    $home = (new ViewConsoleHome($authenticated, $console, $content, $version))();

    expect($home->release)->toBe($release)
        ->and($home->content)->toBe($status);
});
