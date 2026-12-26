<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\AddDataSource;
use Kadupul\Graphing\Application\Command\DataSourceAddition;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryDataSourceCreation;
use PHPUnit\Framework\TestCase;

abstract class AddDataSourceFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected \Doctrine\DBAL\Connection $db;

    /** @var list<AuditEvent> */
    protected array $events = [];

    protected function setUp(): void
    {
        $this->db = $this->operatorDatabase(8, 3);
    }

    protected function useCase(InMemoryDataSourceCreation $creation): AddDataSource
    {
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->events[] = $event;
        });
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $trail);

        return new AddDataSource($access, $creation, $creation);
    }
}

pest()->extend(AddDataSourceFixture::class);

test('it adds a data source and audits the new id', function (): void {
    $creation = new InMemoryDataSourceCreation();
    $result = ($this->useCase($creation))(false, null, '7', '3');

    expect($result->succeeded())->toBeTrue();
    expect($result->id)->toBe(41);
    expect($creation->created)->toBe([[7, 3, true]]);
    expect([$result->device?->name, $result->dataTemplate?->name])->toBe(['core1', 'Traffic']);
    expect($this->events)->toHaveCount(1);
    expect([$this->events[0]->action, $this->events[0]->targetType, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['data-source.add', 'data-source', 'local:41', AuditEvent::SUCCEEDED]);
});

test('an id written as a float still finds the device and the template', function (): void {
    $creation = new InMemoryDataSourceCreation();

    expect(($this->useCase($creation))(false, null, '7e0', '3.0')->succeeded())->toBeTrue();
    expect($creation->created)->toBe([[7, 3, true]]);
});

test('a device of zero means no device and no lookup for it or for a template of zero', function (): void {
    $creation = new InMemoryDataSourceCreation();
    $useCase = $this->useCase($creation);

    expect($useCase(false, null, '0', '0')->succeeded())->toBeTrue();
    expect($useCase(false, null, '-0', '0.0')->succeeded())->toBeTrue();
    expect($useCase(false, null, '0e5', '3')->succeeded())->toBeTrue();
    // The original pushed the device's fields out unless the device id was the text "0"; "0.0" and "-0" did.
    expect($creation->created)->toBe([[0, 0, false], [0, 0, true], [0, 3, true]]);
});

test('an unknown device or template is refused before anything is written or audited', function (): void {
    $creation = new InMemoryDataSourceCreation();

    foreach ([['8', '3', DataSourceAddition::UNKNOWN_DEVICE], ['-7', '3', DataSourceAddition::UNKNOWN_DEVICE], ['7.5', '3', DataSourceAddition::UNKNOWN_DEVICE],
        ['7', '4', DataSourceAddition::UNKNOWN_TEMPLATE], ['7', '-3', DataSourceAddition::UNKNOWN_TEMPLATE]] as [$device, $template, $status]) {
        expect(($this->useCase($creation))(false, null, $device, $template)->status)->toBe($status, $device . ' ' . $template);
    }
    expect($creation->created)->toBe([]);
    expect($this->events)->toBe([]);
});

test('a failed worker is reported not thrown and audited as failed', function (): void {
    $creation = new InMemoryDataSourceCreation(fails: true);
    $result = ($this->useCase($creation))(false, null, '7', '3');

    expect($result->status)->toBe(DataSourceAddition::FAILED);
    expect($result->succeeded())->toBeFalse();
    expect($creation->created)->toBe([[7, 3, true]]);
    expect([$this->events[0]->outcome, $this->events[0]->targetId])->toBe([AuditEvent::FAILED, 'local:0']);
});

test('graphs alone are not enough because the web pages are host php and data sources php', function (): void {
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE realm_id = 3');
    $this->db->executeStatement('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (1, 5)');
    $creation = new InMemoryDataSourceCreation();

    try {
        ($this->useCase($creation))(false, null, '7', '3');
        self::fail('The operator without the devices realm was admitted.');
    } catch (GraphManagementDenied) {
        expect($creation->created)->toBe([]);
        expect(array_map(static fn(AuditEvent $event): string => $event->decision, $this->events))->toBe([AuditEvent::DENIED]);
    }
});
