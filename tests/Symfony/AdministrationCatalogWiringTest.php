<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Application\Query\ViewAdministrationList;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use PHPUnit\Framework\TestCase;

final class AdministrationCatalogWiringTest extends TestCase
{
    public function testTheContainerWiresEveryListToItsFeatureCatalogAndWebConnection(): void
    {
        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            $container = $kernel->getContainer()->get('test.service_container');
            $access = $this->createMock(AdministrationListAccess::class);
            $access->expects(self::exactly(count(ListScreen::cases())))->method('authorize');
            $container->set(AdministrationListAccess::class, $access);
            // The device template list reads the signed-in user's remembered filters, found through the real preference storage.
            $console = $this->createStub(ConsoleAccess::class);
            $console->method('consoleActor')->willReturn(new Actor(42, 'operator'));
            $container->set(ConsoleAccess::class, $console);
            $database = $this->createMock(Connection::class);
            // One read per list, plus the choices of the device template list's graph template filter and the users list's group filter.
            $database->expects(self::exactly(count(ListScreen::cases()) + 2))->method('fetchAllAssociative')->willReturn([]);
            $container->set('doctrine.dbal.web_connection', $database);
            $view = $container->get(ViewAdministrationList::class);
            foreach (ListScreen::cases() as $screen) {
                $result = $view($screen, []);
                self::assertSame([], $result['records'], $screen->value);
                self::assertFalse($result['hasNext']);
            }
        } finally {
            $kernel->shutdown();
        }
    }
}
