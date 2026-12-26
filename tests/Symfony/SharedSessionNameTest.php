<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\SharedSessionName;

use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

test('a cookie is not read when no session name is configured', function (): void {
    $requests = new RequestStack();
    $requests->push(Request::create('/about', 'GET', [], ['Cacti' => str_repeat('a', 40)]));
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['root' => '/fixture', 'database_sessions' => true]);
    $database = $this->createMock(DatabaseConnection::class);
    $database->expects($this->never())->method('get');

    $session = new SharedSession($requests, $configuration, new ReadOnlyDatabaseSessionHandler($database), $database);

    expect($session->read())->toBe([])
        ->and(session_status())->toBe(PHP_SESSION_NONE);
});
