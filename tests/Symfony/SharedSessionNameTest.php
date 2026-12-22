<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class SharedSessionNameTest extends TestCase
{
    public function testACookieIsNotReadWhenNoSessionNameIsConfigured(): void
    {
        $requests = new RequestStack();
        $requests->push(Request::create('/about', 'GET', [], ['Cacti' => str_repeat('a', 40)]));
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['root' => '/fixture', 'database_sessions' => true]);
        $database = $this->createMock(DatabaseConnection::class);
        $database->expects(self::never())->method('get');

        $session = new SharedSession($requests, $configuration, new ReadOnlyDatabaseSessionHandler($database), $database);

        self::assertSame([], $session->read());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }
}
