<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\AddGraphs;
use Kadupul\Graphing\Application\Command\GraphAddition;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\GraphManagementDenied;
use Kadupul\Graphing\Application\Command\GraphRequest;
use Kadupul\Graphing\Application\Command\GraphResult;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Infrastructure\Cli\CliConsoleAccess;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\InMemoryGraphs;
use PHPUnit\Framework\TestCase;

abstract class AddGraphsFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    protected \Doctrine\DBAL\Connection $db;

    protected function setUp(): void
    {
        $this->db = $this->operatorDatabase(8, 5);
    }

    protected function add(InMemoryGraphs $graphs, GraphRequest $request): GraphAddition
    {
        $access = new GraphCommandAccess(new CliConsoleAccess($this->db, $this->db), $this->createStub(CollectorTopology::class), $this->createStub(AuditTrail::class));

        return (new AddGraphs($access, $graphs, $graphs))(false, null, $request);
    }

    protected function request(mixed ...$options): GraphRequest
    {
        return new GraphRequest(...['hostId' => '7', 'templateId' => '3', 'graphType' => 'cg', ...$options]);
    }
}

pest()->extend(AddGraphsFixture::class);

test('the lists are answered in the order the script tried them', function (): void {
    $graphs = new InMemoryGraphs();
    $all = new GraphRequest(listTemplates: true, listHosts: true, listQueries: true);

    expect($this->add($graphs, $all)->status)->toBe(GraphAddition::TEMPLATES);
    expect($this->add($graphs, new GraphRequest(listHosts: true, listQueries: true))->status)->toBe(GraphAddition::DEVICES);
    expect($this->add($graphs, new GraphRequest(listQueries: true, listFields: true, hostId: '7'))->status)->toBe(GraphAddition::QUERIES);
    expect($this->add($graphs, new GraphRequest(listInputFields: true, listTemplates: false, templateId: '4'))->status)->toBe(GraphAddition::INPUT_FIELDS);
});

test('the graph templates of a device template are listed only for a positive number', function (): void {
    $graphs = new InMemoryGraphs();

    expect(array_map(static fn($choice): string => $choice->name, $this->add($graphs, new GraphRequest(listTemplates: true, hostTemplateId: '2'))->choices))->toBe(['Load']);
    expect($this->add($graphs, new GraphRequest(listTemplates: true, hostTemplateId: '9'))->status)->toBe(GraphAddition::BAD_HOST_TEMPLATE, 'none attached');
    // The script compared the text with 0 by PHP's rules, so any text that sorts after "0" counted as positive and was then refused as not a number.
    expect($this->add($graphs, new GraphRequest(listTemplates: true, hostTemplateId: 'abc'))->status)->toBe(GraphAddition::BAD_HOST_TEMPLATE);
    foreach (['0', '', '-1', '-'] as $zero) {
        expect($this->add($graphs, new GraphRequest(listTemplates: true, hostTemplateId: $zero))->choices)->toHaveCount(2, "'{$zero}' lists every template");
    }
});

test('input fields need a positive template', function (): void {
    expect($this->add(new InMemoryGraphs(), new GraphRequest(listInputFields: true, templateId: '0'))->status)->toBe(GraphAddition::NEEDS_TEMPLATE);
});

test('an id is found only by the canonical form of an array key', function (): void {
    $graphs = new InMemoryGraphs();
    expect($this->add($graphs, $this->request())->status)->toBe(GraphAddition::DONE);
    foreach (['07', '7.0', ' 7', '7 ', '7e0', '+7'] as $device) {
        $result = $this->add($graphs, $this->request(hostId: $device));
        expect([$result->status, $result->subject])->toBe([GraphAddition::UNKNOWN_HOST, $device]);
    }
    expect($this->add($graphs, $this->request(hostId: '0'))->status)->toBe(GraphAddition::UNKNOWN_HOST);
    expect($this->add($graphs, $this->request(templateId: '03'))->status)->toBe(GraphAddition::UNKNOWN_TEMPLATE);
    expect($this->add($graphs, $this->request(queryId: '1.0'))->status)->toBe(GraphAddition::UNKNOWN_QUERY);
    expect($this->add($graphs, $this->request(queryId: '1', queryType: '9'))->status)->toBe(GraphAddition::UNKNOWN_QUERY_TYPE);
});

test('a data query is associated once and only for a real device', function (): void {
    $graphs = new InMemoryGraphs();
    $this->add($graphs, $this->request(hostId: '8', graphType: 'ds', queryId: '1', queryType: '2', snmpFields: ['ifName'], snmpValues: ['eth0'], reindexMethod: 3));
    expect($graphs->associations)->toBe(['8:1:3']);

    $graphs = new InMemoryGraphs();
    $this->add($graphs, $this->request(hostId: '7', graphType: 'ds', queryId: '1', queryType: '2', snmpFields: ['ifName'], snmpValues: ['eth0']));
    $this->add($graphs, $this->request(hostId: '8', queryId: '1', listFields: true));
    $this->add($graphs, $this->request(hostId: '99', queryId: '1', graphType: 'ds'));
    expect($graphs->associations)->toBe([], 'cached already, only listing, and no such device');
});

test('a failed association stops the run', function (): void {
    $graphs = new InMemoryGraphs(failFrom: 1);

    $result = $this->add($graphs, $this->request(hostId: '8', graphType: 'ds', queryId: '1', queryType: '2', snmpFields: ['ifName'], snmpValues: ['eth0']));

    expect($result->status)->toBe(GraphAddition::FAILED);
    expect($graphs->drafts)->toBe([]);
});

test('the field checks run for the list modes and the dq type', function (): void {
    $graphs = new InMemoryGraphs();
    $fields = $this->add($graphs, $this->request(listFields: true));
    expect([$fields->status, $fields->names])->toBe([GraphAddition::FIELDS, ['ifName', 'ifStatus']]);

    $cases = [
        [['snmpFields' => ['ifName'], 'snmpValues' => ['eth0'], 'snmpValueExpressions' => ['^eth']], GraphAddition::BOTH_VALUE_KINDS],
        [['snmpFields' => ['ifName', 'ifStatus'], 'snmpValues' => ['eth0']], GraphAddition::VALUE_COUNT],
        [['snmpFields' => ['ifName'], 'snmpValueExpressions' => ['^eth', '^lo']], GraphAddition::EXPRESSION_COUNT],
        [['snmpFields' => ['ifName']], GraphAddition::NEEDS_VALUE],
        [['snmpFields' => ['nothing'], 'snmpValues' => ['x']], GraphAddition::UNKNOWN_FIELD],
        [['snmpFields' => ['ifName'], 'snmpValues' => ['nothing']], GraphAddition::UNKNOWN_VALUE],
        [['snmpFields' => ['ifName'], 'snmpValueExpressions' => ['^zz']], GraphAddition::UNKNOWN_VALUE],
    ];
    foreach ($cases as [$options, $status]) {
        expect($this->add($graphs, $this->request(...['graphType' => 'dq', ...$options]))->status)->toBe($status, $status);
    }
    // 'dq' passes the checks and then fails as an unknown type, as the script did.
    expect($this->add($graphs, $this->request(graphType: 'dq', snmpFields: ['ifName'], snmpValues: ['eth0']))->status)->toBe(GraphAddition::BAD_TYPE);
});

test('a value matches loosely and zero or empty is not checked', function (): void {
    $graphs = new InMemoryGraphs();

    expect($this->add($graphs, $this->request(graphType: 'dq', snmpFields: ['ifName'], snmpValues: ['1.0']))->status)->toBe(GraphAddition::BAD_TYPE, '1.0 equals the known 1');
    expect($this->add($graphs, $this->request(graphType: 'dq', snmpFields: ['ifName'], snmpValues: ['abc']))->status)->toBe(GraphAddition::UNKNOWN_VALUE);
    expect($this->add($graphs, $this->request(graphType: 'dq', snmpFields: ['ifName'], snmpValues: ['0']))->status)->toBe(GraphAddition::BAD_TYPE, '"0" is falsy, so it is not checked');
    expect($this->add($graphs, $this->request(graphType: 'dq', snmpFields: ['ifName'], snmpValues: ['']))->status)->toBe(GraphAddition::BAD_TYPE);
});

test('the values of the last field are printed once per field given', function (): void {
    $graphs = new InMemoryGraphs();

    $result = $this->add($graphs, $this->request(listValues: true, snmpFields: ['ifName', 'ifStatus']));

    expect([$result->status, $result->names, $result->repeats])->toBe([GraphAddition::VALUES, ['Up', 'Down'], 2]);
    expect($this->add($graphs, $this->request(listValues: true))->status)->toBe(GraphAddition::NEEDS_FIELD);
});

test('the data query checks do not run for a data query graph', function (): void {
    $graphs = new InMemoryGraphs();

    $result = $this->add($graphs, $this->request(graphType: 'ds', queryId: '1', queryType: '2', snmpFields: ['nothing'], snmpValues: ['nothing']));

    expect($result->status)->toBe(GraphAddition::DONE);
});

test('a graph is created from a template once unless forced', function (): void {
    $graphs = new InMemoryGraphs(existing: ['3:7' => 41]);

    $exists = $this->add($graphs, $this->request());
    expect($exists->status)->toBe(GraphAddition::EXISTS);
    expect($exists->graphs[0]->dataSources)->toBe('1041');
    expect($graphs->drafts)->toBe([]);

    $forced = $this->add($graphs, $this->request(force: true, graphTitle: 'Mine'));
    expect([$forced->status, $forced->graphs[0]->kind, $forced->graphs[0]->graphId, $forced->graphs[0]->dataSources])->toBe([GraphAddition::DONE, GraphResult::CREATED, 101, '201']);
    expect([$graphs->drafts[0]->title, $graphs->drafts[0]->templateId, $graphs->drafts[0]->deviceId, $graphs->drafts[0]->queryId])->toBe(['Mine', 3, 7, null]);
});

test('a graph the whitelist refuses is reported and not an error', function (): void {
    $result = $this->add(new InMemoryGraphs(refuseFrom: 1), $this->request());

    expect([$result->status, $result->graphs[0]->kind])->toBe([GraphAddition::DONE, GraphResult::REFUSED]);
});

test('input fields are parsed as the script read them', function (): void {
    $graphs = new InMemoryGraphs();

    $this->add($graphs, $this->request(templateId: '4', inputFields: 'index_type=ifIndex 9:index_value=a=b index_t'));

    expect($graphs->drafts[0]->customData)->toBe([['9', '21', 'ifIndex'], ['9', '22', 'a'], ['9', null, null]], 'the value ends at a second equals sign, and a part of a name files it under no field');
});

test('an unknown input field is refused before anything is made', function (): void {
    $graphs = new InMemoryGraphs();

    $result = $this->add($graphs, $this->request(templateId: '4', inputFields: 'index_type=1 nothing=2'));

    expect([$result->status, $result->subject])->toBe([GraphAddition::UNKNOWN_INPUT, 'nothing']);
    expect($graphs->drafts)->toBe([]);
    expect($this->add($graphs, $this->request(inputFields: 'index_type=1'))->status)->toBe(GraphAddition::UNKNOWN_INPUT, 'a template without input fields');
});

test('a data query graph is made for each index and existing ones are retitled', function (): void {
    $graphs = new InMemoryGraphs(indexes: ['1', '2', '3'], existing: ['3:7:2' => 55]);

    $result = $this->add($graphs, $this->request(graphType: 'ds', queryId: '1', queryType: '2', snmpFields: ['ifName'], snmpValues: ['eth0'], graphTitle: 'New'));

    expect($result->status)->toBe(GraphAddition::DONE);
    expect(array_map(static fn(GraphResult $graph): string => $graph->kind, $result->graphs))->toBe([GraphResult::CREATED, GraphResult::EXISTS, GraphResult::CREATED]);
    expect($graphs->titles)->toBe(['55:New']);
    expect($result->graphs[0]->dataSources)->toBe('501, 201', 'the first data source of the graph, then each the creation made');
    expect($result->graphs[1]->dataSources)->toBe('1055');
    expect(array_map(static fn($draft): ?string => $draft->queryIndex, $graphs->drafts))->toBe(['1', '3']);
});

test('an existing data query graph keeps its title when none is given', function (): void {
    $graphs = new InMemoryGraphs(indexes: ['2'], existing: ['3:7:2' => 55]);

    $this->add($graphs, $this->request(graphType: 'ds', queryId: '1', queryType: '2', snmpFields: ['ifName'], snmpValues: ['eth0']));

    expect($graphs->titles)->toBe([]);
});

test('the filters pair each field with its value or its expression', function (): void {
    $graphs = new InMemoryGraphs();

    $this->add($graphs, $this->request(graphType: 'ds', queryId: '1', queryType: '2', snmpFields: ['ifName', 'ifStatus'], snmpValues: ['eth0'], snmpValueExpressions: ['x', '^Up']));

    expect(array_map(static fn($filter): array => [$filter->field, $filter->value, $filter->expression], $graphs->filters))->toBe([['ifName', 'eth0', null], ['ifStatus', null, '^Up']]);
});

test('a field with neither value nor expression finds no index', function (): void {
    $graphs = new InMemoryGraphs();

    $result = $this->add($graphs, $this->request(graphType: 'ds', queryId: '1', queryType: '2', snmpFields: ['ifName', 'ifStatus'], snmpValues: ['eth0']));

    expect([$result->status, $result->subject, $result->detail])->toBe([GraphAddition::NO_INDEXES, 'core1', 'eth0']);
    expect($graphs->filters)->toBe([], 'the query is not run');
});

test('a data query graph needs its query type and fields', function (): void {
    $graphs = new InMemoryGraphs();

    foreach ([['queryId' => '1', 'queryType' => '2'], ['queryId' => '1', 'snmpFields' => ['ifName']], ['queryType' => '2', 'snmpFields' => ['ifName']]] as $options) {
        expect($this->add($graphs, $this->request(...['graphType' => 'ds', ...$options]))->status)->toBe(GraphAddition::NEEDS_OPTIONS, json_encode($options, JSON_THROW_ON_ERROR));
    }
});

test('a failed creation keeps what was done before', function (): void {
    $graphs = new InMemoryGraphs(indexes: ['1', '2'], failFrom: 2);

    $result = $this->add($graphs, $this->request(graphType: 'ds', queryId: '1', queryType: '2', snmpFields: ['ifName'], snmpValues: ['eth0']));

    expect($result->status)->toBe(GraphAddition::FAILED);
    expect($result->graphs)->toHaveCount(1);
});

test('an operator without graph management writes nothing', function (): void {
    $graphs = new InMemoryGraphs();
    $this->db = $this->operatorDatabase(8, 3);

    try {
        $this->add($graphs, $this->request());
        self::fail('The run was not refused.');
    } catch (GraphManagementDenied) {
        expect($graphs->drafts)->toBe([]);
    }
    $this->expectException(GraphManagementDenied::class);
    $this->add($graphs, new GraphRequest(listHosts: true));
});
