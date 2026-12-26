<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\AssociateDataQuery;
use Kadupul\Graphing\Application\Command\DataQueryAssociation;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Domain\ReindexMethod;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryDataQueryAssociation;
use PHPUnit\Framework\TestCase;

abstract class AssociateDataQueryFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected \Doctrine\DBAL\Connection $db;

    /** @var list<AuditEvent> */
    protected array $events = [];

    protected function setUp(): void
    {
        $this->db = $this->operatorDatabase(8, 3);
    }

    protected function useCase(InMemoryDataQueryAssociation $association): AssociateDataQuery
    {
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->events[] = $event;
        });
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $trail);

        return new AssociateDataQuery($access, $association, $association);
    }

    protected static function method(string $typed): ReindexMethod
    {
        return ReindexMethod::parse($typed) ?? throw new \LogicException('The method parses.');
    }
}

pest()->extend(AssociateDataQueryFixture::class);

test('it associates a known query with a known device and audits it', function (): void {
    $association = new InMemoryDataQueryAssociation();
    $result = ($this->useCase($association))(false, null, '7', '3', self::method('uptime'));

    expect($result->succeeded())->toBeTrue();
    expect($association->associated)->toBe([[7, 3, 1]]);
    expect([$result->device?->hostname, $result->dataQuery?->name])->toBe(['core1', 'Interfaces']);
    expect($this->events)->toHaveCount(1);
    expect([$this->events[0]->action, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['device.data-query.associate', 'local:7.3', AuditEvent::SUCCEEDED]);
});

test('a device id that is numeric but written as a float still finds the device', function (): void {
    expect((($this->useCase(new InMemoryDataQueryAssociation()))(false, null, '7e0', '3', self::method('0')))->succeeded())->toBeTrue();
});

test('an unknown device or query is refused before anything is written or audited', function (): void {
    $association = new InMemoryDataQueryAssociation();

    expect(($this->useCase($association))(false, null, '8', '3', self::method('1'))->status)->toBe(DataQueryAssociation::UNKNOWN_DEVICE);
    expect(($this->useCase($association))(false, null, '7', '99', self::method('1'))->status)->toBe(DataQueryAssociation::UNKNOWN_QUERY);
    expect($association->associated)->toBe([]);
    expect($this->events)->toBe([]);
});

test('an existing association with the same method is refused and not rewritten', function (): void {
    $association = new InMemoryDataQueryAssociation();
    $result = ($this->useCase($association))(false, null, '7', '4', self::method('uptime'));

    expect($result->status)->toBe(DataQueryAssociation::ALREADY);
    expect($result->succeeded())->toBeFalse();
    expect($association->associated)->toBe([]);
});

test('an existing association with another method is replaced', function (): void {
    $association = new InMemoryDataQueryAssociation();
    $result = ($this->useCase($association))(false, null, '7', '4', self::method('3'));

    expect($result->succeeded())->toBeTrue();
    expect($association->associated)->toBe([[7, 4, 3]]);
});

test('a failed worker is reported not thrown and audited as failed', function (): void {
    $association = new InMemoryDataQueryAssociation(fails: true);
    $result = ($this->useCase($association))(false, null, '7', '3', self::method('1'));

    expect($result->status)->toBe(DataQueryAssociation::FAILED);
    expect($association->associated)->toBe([[7, 3, 1]]);
    expect($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

test('graphs alone are not enough because the web page is host php', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $this->db->executeStatement('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (1, 5)');
    $association = new InMemoryDataQueryAssociation();

    try {
        ($this->useCase($association))(false, null, '7', '3', self::method('1'));
        self::fail('The operator without the devices realm was admitted.');
    } catch (GraphManagementDenied) {
        expect($association->associated)->toBe([]);
        expect(array_map(static fn(AuditEvent $event): string => $event->decision, $this->events))->toBe([AuditEvent::DENIED]);
    }
});
