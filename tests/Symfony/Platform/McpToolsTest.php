<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\McpTools;

use Kadupul\Graphing\Infrastructure\Symfony\Api\GraphArguments;
use Kadupul\Inventory\Infrastructure\Symfony\Api\DeviceArguments;
use Kadupul\Tests\Graphing\GraphApiTestCase;

// ADR 0016, decision 8: the MCP tools answer as the REST paths do.

const TOOLS = __DIR__ . '/../../../docs/api/mcp-tools.json';

abstract class McpToolsFixture extends GraphApiTestCase
{
    protected const array TABLES = [...parent::TABLES, 'sites', 'data_local', 'data_template_rrd', 'alert_rule', 'alert_incident', 'alert_notification'];

    protected function setUp(): void
    {
        $_SERVER['KADUPUL_MCP_HOSTS'] = 'localhost';
        parent::setUp();
        foreach ([3, 29, 30] as $realm) {
            $this->database->insert('user_auth_realm', ['user_id' => 1, 'realm_id' => $realm]);
        }
        $this->database->insert('sites', ['id' => 3, 'name' => 'Oslo', 'city' => 'Oslo', 'state' => 'Viken', 'country' => 'Norway', 'notes' => 'secret note']);
        $this->database->update('host', ['site_id' => 3, 'status' => 3, 'notes' => 'secret note', 'snmp_password' => 'secret-auth'], ['id' => 1]);
        $this->database->update('host', ['disabled' => 'on'], ['id' => 2]);
        foreach ([1, 2] as $id) {
            $this->database->insert('data_local', ['id' => $id, 'host_id' => $id]);
            $this->database->insert('data_template_rrd', ['local_data_id' => $id, 'data_source_name' => 'traffic_in']);
            $this->database->insert('alert_rule', ['id' => $id, 'local_data_id' => $id, 'rrd_name' => 'traffic_in', 'comparator' => 'gt', 'trigger_threshold' => 90.5, 'clear_threshold' => 80, 'for_cycles' => 3]);
            $this->database->insert('alert_incident', ['id' => $id, 'rule_id' => $id, 'active_rule_id' => $id, 'status' => 'open', 'opened_at' => 1_799_990_000, 'local_data_id' => $id, 'rrd_name' => 'traffic_in', 'rule_kind' => 'threshold']);
        }
    }

    protected function tearDown(): void
    {
        unset($_SERVER['KADUPUL_MCP_HOSTS']);
        parent::tearDown();
    }

    /** Account 2 holds every realm the tools need and may see only device 1. */
    protected function addScopedAccount(): void
    {
        $this->addUser(2, 'scoped', [3, 7, 8, 29, 30]);
        $this->database->update('user_auth', ['policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2], ['id' => 2]);
        foreach ([[1, 1], [1, 3]] as [$item, $type]) {
            $this->database->insert('user_auth_perms', ['user_id' => 2, 'item_id' => $item, 'type' => $type]);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<array-key, mixed> the JSON-RPC answer
     */
    protected function tool(string $name, array $arguments = [], int $userId = 1): array
    {
        $answer = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass() : $arguments], $userId, $this->startMcp($userId));
        self::assertSame(200, $this->response()->getStatusCode(), (string) $this->response()->getContent());
        self::assertStringNotContainsString('secret', (string) $this->response()->getContent());

        return $answer;
    }

    protected function refusal(string $name, int $userId, mixed ...$arguments): string
    {
        $result = $this->tool($name, $arguments, $userId)['result'] ?? [];
        self::assertTrue($result['isError'] ?? null);
        self::assertArrayNotHasKey('structuredContent', $result);

        return $result['content'][0]['text'];
    }

    /** @return array<string, array<string, mixed>> */
    protected function tools(): array
    {
        $tools = array_column($this->rpc('tools/list', [], 1, $this->startMcp())['result']['tools'] ?? [], null, 'name');
        // The server lists them in the order of the files on disk.
        ksort($tools);

        return $tools;
    }
}

uses(McpToolsFixture::class);

dataset('tools', [
    'list_devices' => ['list_devices', [], '/v1/devices'],
    'list_devices with filters' => ['list_devices', ['query' => 'device', 'state' => 'UP', 'disabled' => false, 'site' => 'sites/3', 'pageSize' => 1], '/v1/devices?query=device&state=UP&disabled=false&site=sites/3&pageSize=1'],
    'get_device' => ['get_device', ['device' => 1], '/v1/devices/1'],
    'list_sites' => ['list_sites', ['query' => 'oslo'], '/v1/sites?query=oslo'],
    'list_graphs' => ['list_graphs', ['device' => 'devices/1', 'pageSize' => 1], '/v1/graphs?device=devices/1&pageSize=1'],
    'get_graph' => ['get_graph', ['graph' => 1], '/v1/graphs/1'],
    'list_incidents' => ['list_incidents', ['active' => true], '/v1/incidents?active=true'],
    'list_alert_rules' => ['list_alert_rules', ['pageSize' => 1], '/v1/alertRules?pageSize=1'],
]);

test('each tool answers as its rest path does', function (string $tool, array $arguments, string $uri): void {
    $rest = $this->get($uri);
    expect($this->response()->getStatusCode())->toBe(200)->and($rest)->not->toBe([]);

    $answer = $this->tool($tool, $arguments);

    expect($answer['result']['isError'] ?? false)->toBeFalse()
        ->and($answer['result']['structuredContent'])->toBe($rest)
        ->and(json_decode($answer['result']['content'][0]['text'], true))->toBe($rest);
})->with('tools');

test('a scoped account sees the same through both', function (string $tool, array $arguments, string $uri): void {
    $this->addScopedAccount();
    $rest = $this->get($uri, 2);
    expect($this->response()->getStatusCode())->toBe(200, (string) $this->response()->getContent());

    expect($this->tool($tool, $arguments, 2)['result']['structuredContent'])->toBe($rest);
})->with('tools');

test('a scoped account sees less than an administrator', function (string $tool, string $list, int $seen): void {
    $this->addScopedAccount();

    expect($this->tool($tool, [], 2)['result']['structuredContent'][$list])->toHaveCount($seen)
        ->and(count($this->tool($tool)['result']['structuredContent'][$list]))->toBeGreaterThan($seen);
})->with([
    'devices' => ['list_devices', 'devices', 1],
    'incidents' => ['list_incidents', 'incidents', 1],
    'alert rules' => ['list_alert_rules', 'alertRules', 1],
]);

test('an account without the realm is refused', function (string $tool, array $arguments): void {
    $this->addUser(2, 'none', [8]);

    expect($this->refusal($tool, 2, ...$arguments))->toBe('This request is not allowed.');
})->with('tools');

test('a hidden, deleted or missing object is not found', function (string $tool, string $argument): void {
    $this->addScopedAccount();

    foreach ([2, 3, 999] as $id) {
        expect($this->refusal($tool, 2, ...[$argument => $id]))->toBe('The resource was not found.');
    }
})->with([
    'device' => ['get_device', 'device'],
    'graph' => ['get_graph', 'graph'],
]);

test('null leaves a filter out', function (): void {
    expect($this->tool('list_devices', ['state' => null, 'pageToken' => null])['result']['structuredContent'])->toBe($this->get('/v1/devices'));
});

test('pages follow each other until the last', function (): void {
    $names = [];
    $arguments = ['pageSize' => 3];
    do {
        $page = $this->tool('list_graphs', $arguments)['result']['structuredContent'];
        $names = [...$names, ...array_column($page['graphs'], 'name')];
        $arguments['pageToken'] = $page['nextPageToken'];
    } while ($page['nextPageToken'] !== null && count($names) < 20);

    expect($names)->toBe(array_column($this->get('/v1/graphs')['graphs'], 'name'));
});

test('a bad argument is named', function (string $tool, array $arguments, string $name): void {
    $answer = $this->tool($tool, $arguments);
    $message = $answer['error']['message'] ?? $answer['result']['content'][0]['text'];

    expect($answer['result']['structuredContent'] ?? null)->toBeNull()
        ->and(isset($answer['error']) || $answer['result']['isError'])->toBeTrue()
        ->and($message)->toContain($name);
})->with([
    'a wrong type' => ['list_devices', ['query' => 5], 'query'],
    'a list' => ['list_devices', ['query' => ['a']], 'query'],
    'text for a number' => ['list_devices', ['pageSize' => '5'], 'pageSize'],
    'a fraction' => ['list_devices', ['pageSize' => 1.5], 'pageSize'],
    'a page that no list has' => ['list_devices', ['pageSize' => 10_000_000_000], 'pageSize'],
    'a negative page' => ['list_devices', ['pageSize' => -1], 'pageSize'],
    'text for true' => ['list_devices', ['disabled' => 'true'], 'disabled'],
    'an unknown state' => ['list_devices', ['state' => 'SIDEWAYS'], 'state'],
    'a number for a resource' => ['list_devices', ['site' => 'devices/1'], 'site'],
    'a resource of another kind' => ['list_graphs', ['device' => 'sites/1'], 'device'],
    'text that is too long' => ['list_sites', ['query' => str_repeat('é', 101)], 'query'],
    'a bad page token' => ['list_incidents', ['pageToken' => 'nonsense'], 'pageToken'],
    'an unknown argument of a list' => ['list_alert_rules', ['colour' => 'red'], 'colour'],
    'an unknown argument of a get' => ['get_device', ['device' => 1, 'colour' => 'red'], 'colour'],
    'a missing number' => ['get_graph', [], 'graph'],
    'a number that is too small' => ['get_graph', ['graph' => 0], 'graph'],
    'a number that is too large' => ['get_device', ['device' => 99_999_999_999], 'device'],
    'text for a number to get' => ['get_device', ['device' => 'devices/1'], 'device'],
]);

test('a page token of other filters is refused', function (): void {
    $token = $this->tool('list_graphs', ['pageSize' => 1])['result']['structuredContent']['nextPageToken'];
    expect($token)->toBeString();

    expect($this->refusal('list_graphs', 1, pageToken: $token, device: 'devices/1'))->toContain('pageToken');
});

test('a database failure has no detail', function (): void {
    $session = $this->startMcp();
    $this->database->executeStatement('DROP TABLE host');

    $answer = $this->rpc('tools/call', ['name' => 'list_devices', 'arguments' => new \stdClass()], 1, $session);

    expect($answer['error']['message'] ?? null)->toBe('Internal server error.')
        ->and((string) $this->response()->getContent())->not->toContain('SQL')->not->toContain('host')->not->toContain('kadupul_test');
});

test('an unknown tool is refused', function (): void {
    expect($this->tool('delete_device', ['device' => 1]))->toHaveKey('error')->not->toHaveKey('result');
});

test('the tools are the committed ones', function (): void {
    self::assertSame(
        rtrim((string) file_get_contents(TOOLS)),
        json_encode(array_values($this->tools()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'The tools changed. Review the change, then update docs/api/mcp-tools.json with the actual text.',
    );
});

test('every tool only reads and says what it takes', function (): void {
    $tools = $this->tools();

    expect(array_keys($tools))->toBe(['get_device', 'get_graph', 'list_alert_rules', 'list_devices', 'list_graphs', 'list_incidents', 'list_sites']);
    foreach ($tools as $tool) {
        expect($tool['annotations'])->toMatchArray(['readOnlyHint' => true, 'openWorldHint' => false])
            ->and($tool['description'])->toBeString()->not->toBe('')
            ->and($tool['inputSchema']['additionalProperties'])->toBeFalse();
        foreach ($tool['inputSchema']['properties'] as $name => $property) {
            expect($property['description'] ?? '')->not->toBe('', $tool['name'] . '.' . $name);
        }
    }
});

test('the get tools take the number of one item', function (): void {
    expect((new DeviceArguments(7))->device)->toBe(7)
        ->and((new GraphArguments(8))->graph)->toBe(8);
    foreach (['get_device' => 'device', 'get_graph' => 'graph'] as $tool => $argument) {
        expect($this->tools()[$tool]['inputSchema']['required'])->toBe([$argument]);
    }
});

test('a client of the stateless protocol gets the same answers', function (): void {
    $headers = ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'tools/call', 'HTTP_MCP_NAME' => 'get_device'];
    $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientInfo' => ['name' => 'test', 'version' => '1'], 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()];
    $rest = $this->get('/v1/devices/1');

    $answer = $this->rpc('tools/call', ['name' => 'get_device', 'arguments' => ['device' => 1], '_meta' => $meta], 1, $headers);

    expect($answer['result']['structuredContent'] ?? $answer)->toBe($rest)
        ->and($this->response()->headers->has('Mcp-Session-Id'))->toBeFalse();
});
