<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Platform\Contract\DatabaseConnection;

abstract class CatalogRouteFixture extends \PHPUnit\Framework\TestCase
{
    protected ?ListScreen $denied = null;
    protected bool $anonymous = false;
    protected bool $consoleAnonymous = false;
    protected string $outcome = 'rows';
    /** @var list<array<mixed>> */
    protected array $reads = [];
    /** @var list<ListScreen> */
    protected array $grants = [];
    protected Kernel $kernel;
    protected \PDO $preferences;

    /** @return list<string> */
    public static function invalidQueries(): array
    {
        return [
            'filter[]=x',
            'rows=0',
            'rows=5001',
            'page=0',
            'page=1e3',
            'page=100000',
            'sort_column=password',
            'sort_direction=bad',
            'delete=1',
            'filter=%00',
            'filter=' . str_repeat('x', 256),
        ];
    }

    protected function bootCatalog(): \Symfony\Component\DependencyInjection\ContainerInterface
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $console = self::createStub(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->consoleAnonymous ? null : new Actor(42, 'operator'));
        $container->set(ConsoleAccess::class, $console);
        $this->preferences = new \PDO('sqlite::memory:');
        $this->preferences->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $this->preferences->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
        $database = self::createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($this->preferences);
        $container->set(DatabaseConnection::class, $database);
        $access = $this->createMock(AdministrationListAccess::class);
        $access->method('authorize')->willReturnCallback(function (ListScreen $screen): void {
            $this->grants[] = $screen;
            if ($this->anonymous || $this->denied === $screen) {
                throw new AdministrationListDenied($this->anonymous);
            }
        });
        $container->set(AdministrationListAccess::class, $access);
        return $container;
    }
}
