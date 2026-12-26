<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Command\GraphRemovalMode;
use Kadupul\Graphing\Application\Command\RemoveGraphs;
use Kadupul\Graphing\Application\Port\GraphTitle;
use Kadupul\Graphing\Domain\GraphRemovalFilter;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryGraphRemoval;
use PHPUnit\Framework\TestCase;

abstract class RemoveGraphsFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected \Doctrine\DBAL\Connection $db;

    protected function setUp(): void
    {
        $this->db = $this->operatorDatabase(8, 5);
    }

    protected function useCase(InMemoryGraphRemoval $graphs): RemoveGraphs
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));

        return new RemoveGraphs($access, $graphs, $graphs);
    }

    /** @return list<GraphTitle> */
    protected function titles(int $count): array
    {
        return array_map(static fn(int $id): GraphTitle => new GraphTitle($id, "Graph $id"), range(1, $count));
    }
}

pest()->extend(RemoveGraphsFixture::class);

test('counting reads and removes nothing', function (): void {
    $graphs = new InMemoryGraphRemoval($this->titles(3));
    $report = ($this->useCase($graphs))(false, null, new GraphRemovalFilter([7], [], [], [], false), GraphRemovalMode::Count, false);

    expect($report->graphs)->toHaveCount(3);
    expect($graphs->batches)->toBe([]);
    expect($graphs->filters[0]->hostIds)->toBe([7]);
});

test('no selector is refused for counting and removing but not for listing', function (): void {
    $none = new GraphRemovalFilter([], [], [], [], false);
    foreach ([GraphRemovalMode::Count, GraphRemovalMode::Remove] as $mode) {
        $graphs = new InMemoryGraphRemoval($this->titles(2));
        $report = ($this->useCase($graphs))(false, null, $none, $mode, false);

        expect($report->refused)->toBeTrue();
        expect($report->succeeded())->toBeFalse();
        expect($graphs->filters)->toBe([], 'a refused run never reads the graphs');
        expect($graphs->batches)->toBe([]);
    }
    $graphs = new InMemoryGraphRemoval($this->titles(2));
    expect(($this->useCase($graphs))(false, null, $none, GraphRemovalMode::Listing, false)->refused)->toBeFalse();
    $all = new GraphRemovalFilter([], [], [], [], true);
    expect(($this->useCase(new InMemoryGraphRemoval($this->titles(1))))(false, null, $all, GraphRemovalMode::Remove, false)->refused)->toBeFalse();
});

test('removal passes the data source choice and batches by 500', function (): void {
    $graphs = new InMemoryGraphRemoval($this->titles(1001));
    $report = ($this->useCase($graphs))(false, null, new GraphRemovalFilter([], [], [], [], true), GraphRemovalMode::Remove, true);

    expect($report->removed)->toBe(1001);
    expect($report->succeeded())->toBeTrue();
    expect(array_map('count', $graphs->batches))->toBe([500, 500, 1]);
    expect($graphs->kept)->toBe([true, true, true]);
});

test('nothing matching is not a success', function (): void {
    $report = ($this->useCase(new InMemoryGraphRemoval([])))(false, null, new GraphRemovalFilter([9], [], [], [], false), GraphRemovalMode::Remove, false);

    expect($report->succeeded())->toBeFalse();
    expect($report->removed)->toBe(0);
});

test('a failed worker propagates', function (): void {
    $this->expectException(\RuntimeException::class);
    ($this->useCase(new InMemoryGraphRemoval($this->titles(2), fails: true)))(false, null, new GraphRemovalFilter([], [], [], [], true), GraphRemovalMode::Remove, false);
});

test('an operator without graph access is denied before anything is read', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 5');
    $graphs = new InMemoryGraphRemoval($this->titles(2));

    try {
        ($this->useCase($graphs))(false, null, new GraphRemovalFilter([], [], [], [], true), GraphRemovalMode::Remove, false);
        self::fail('Expected a denial.');
    } catch (GraphManagementDenied) {
        expect($graphs->filters)->toBe([]);
        expect($graphs->batches)->toBe([]);
    }
});
