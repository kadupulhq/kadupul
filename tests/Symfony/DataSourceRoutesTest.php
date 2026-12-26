<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataSourceRoutes;

use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Application\Port\DataSourceEditorGateway;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\Graphing\Domain\DataSourceConflict;
use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceNotFound;
use Kadupul\Graphing\Domain\DataSourceRejected;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->untemplatedStep = false;
    $this->stepHost = 0;
    $this->conflict = false;
    $this->expired = false;
    $this->broken = false;
    $this->readFailure = null;
    $this->writeFailure = null;
    $this->state = [];
    $this->rowChanges = [];
    $this->refusal = null;
    $this->saves = [];
    $this->applied = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');

    $console = new class (fn(): ?Actor => $this->actor) implements AuthenticatedSession, ConsoleAccess {
        /** @param \Closure(): ?Actor $actor */
        public function __construct(private readonly \Closure $actor) {}

        public function consoleActor(): ?Actor
        {
            return ($this->actor)();
        }

        public function canManageDevices(Actor $actor): bool
        {
            return true;
        }
    };
    $container->set(ConsoleAccess::class, $console);

    $realms = $this->createMock(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => !$this->denied && $actor === 42 && in_array($realm, [3, 8], true));
    $container->set(RealmAccessChecker::class, $realms);

    $access = $this->createMock(DataSourceEditorAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
        $this->actor === null, $this->expired => throw new DataSourceAccessDenied(true),
        $this->denied => throw new DataSourceAccessDenied(false),
        default => $this->actor,
    });
    $container->set(DataSourceEditorAccess::class, $access);

    $gateway = $this->createMock(DataSourceEditorGateway::class);
    $gateway->method('list')->willReturnCallback(function (int $actorId, array $filters): array {
        if ($filters['rfilter'] === '[unterminated') {
            throw new DataSourceRejected('Invalid list filters.');
        }

        return $this->readFailure !== null ? throw $this->readFailure : [
            'header' => 'Data Sources [ All Devices ]',
            'can_create' => true,
            'records' => [
                [
                    'id' => 21,
                    'name' => 'Core Traffic <script>',
                    'graphs' => 2,
                    'aggregates' => 1,
                    'graph_ids' => '11,12',
                    'aggregate_ids' => '30',
                    'poller_interval' => '5 Minutes',
                    'deletable' => true,
                    'active' => true,
                    'template_name' => 'Interface - Traffic',
                ],
            ],
            'has_next' => false,
            'sites' => [['id' => 1, 'name' => 'HQ']],
            'devices' => [['id' => 12, 'name' => 'Core (10.0.0.1)']],
            'templates' => [['id' => 4, 'name' => 'Interface - Traffic']],
            'profiles' => [['id' => 1, 'name' => '5 Minute Collection']],
        ];
    });
    $gateway->method('find')->willReturnCallback(function (int $actorId, int $id, int $hostId, int $viewRrd, bool $untemplated, bool $debug, bool $info): array {
        if ($id === 999) {
            throw new DataSourceNotFound('Data Source not found.');
        }
        if ($id === 0) {
            return [
                'id' => 0,
                'title' => '',
                'data_template_id' => 0,
                'data_template_name' => '',
                'host_id' => $hostId,
                'host_label' => 'None',
                'active' => true,
                'untemplated' => $untemplated,
                'view_rrd' => 0,
                'templates' => [0 => 'None', 4 => 'Interface - Traffic'],
                'devices' => [0 => 'None', 12 => 'Core (10.0.0.1)'],
                'data_inputs' => [0 => 'None', 1 => 'Get SNMP Data'],
                'profiles' => [1 => '5 Minute Collection'],
                'data_source_types' => [1 => 'GAUGE', 2 => 'COUNTER'],
                'output_fields' => [0 => 'Not Selected'],
                'editable_source_fields' => $untemplated ? ['name' => true, 'data_source_path' => true, 'data_input_id' => true, 'data_source_profile_id' => true, 'rrd_step' => true, 'active' => true] : [],
                'source_values' => $untemplated ? ['name' => '', 'data_source_path' => '', 'data_input_id' => '0', 'data_source_profile_id' => '1', 'rrd_step' => '300', 'active' => 'on'] : [],
                'rrd_items' => $untemplated ? [[
                    'id' => 0,
                    'name' => 'ds',
                    'editable' => ['data_source_name' => true, 'rrd_minimum' => true, 'rrd_maximum' => true, 'data_source_type_id' => true, 'rrd_heartbeat' => true],
                    'values' => ['data_source_name' => 'ds', 'rrd_minimum' => '0', 'rrd_maximum' => '100', 'data_source_type_id' => '1', 'rrd_heartbeat' => '600'],
                ]] : [],
                'custom_fields' => [],
                'related_graphs' => [],
                'debug_output' => null,
                'info_output' => null,
                'revision' => '',
            ];
        }

        return array_replace([
            'id' => $id,
            'title' => 'Core Traffic <script>',
            'data_template_id' => 0,
            'data_template_name' => '',
            'host_id' => 12,
            'host_label' => 'Core (10.0.0.1)',
            'active' => true,
            'untemplated' => true,
            'view_rrd' => 31,
            'templates' => [0 => 'None', 4 => 'Interface - Traffic'],
            'devices' => [0 => 'None', 12 => 'Core (10.0.0.1)'],
            'data_inputs' => [0 => 'None', 1 => 'Get SNMP Data'],
            'profiles' => [1 => '5 Minute Collection'],
            'data_source_types' => [1 => 'GAUGE', 2 => 'COUNTER'],
            'output_fields' => [0 => 'Not Selected'],
            'editable_source_fields' => ['name' => true, 'data_source_path' => true, 'data_input_id' => true, 'data_source_profile_id' => true, 'rrd_step' => true, 'active' => true],
            'source_values' => ['name' => 'Core Traffic', 'data_source_path' => '<path_rra>/core_21.rrd', 'data_input_id' => '1', 'data_source_profile_id' => '1', 'rrd_step' => '300', 'active' => 'on'],
            'rrd_items' => [
                [
                    'id' => 31,
                    'name' => 'traffic_in',
                    'editable' => ['data_source_name' => true, 'rrd_minimum' => true, 'rrd_maximum' => true, 'data_source_type_id' => true, 'rrd_heartbeat' => true],
                    'values' => ['data_source_name' => 'traffic_in', 'rrd_minimum' => '0', 'rrd_maximum' => '1000', 'data_source_type_id' => '2', 'rrd_heartbeat' => '600'],
                ],
                [
                    'id' => 32,
                    'name' => 'traffic_out',
                    'editable' => ['data_source_name' => true, 'rrd_minimum' => true, 'rrd_maximum' => true, 'data_source_type_id' => true, 'rrd_heartbeat' => true],
                    'values' => ['data_source_name' => 'traffic_out', 'rrd_minimum' => '0', 'rrd_maximum' => '1000', 'data_source_type_id' => '2', 'rrd_heartbeat' => '600'],
                ],
            ],
            'custom_fields' => [
                ['id' => 9, 'name' => 'SNMP Password', 'editable' => true, 'host_derived' => false, 'host_label' => '', 'secret' => true, 'has_stored_value' => true, 'allow_nulls' => false, 'value' => 'TOPSECRET'],
            ],
            'related_graphs' => [['id' => 11, 'title' => 'Core Graph']],
            'debug_output' => $debug ? 'rrdtool create /rra/core_21.rrd' : null,
            'info_output' => $info ? 'filename = core_21.rrd' : null,
            'revision' => REVISION,
        ], $this->state);
    });
    $gateway->method('save')->willReturnCallback(function (int $actorId, int $id, DataSourceEdit $edit, string $revision): array {
        if ($this->conflict) {
            throw new DataSourceConflict('Stale.');
        }
        if ($this->broken) {
            throw new \RuntimeException('Operation outcome is unknown.');
        }
        if ($this->refusal !== null) {
            throw $this->refusal;
        }
        $this->saves[] = [$id, $edit, $revision];

        return ['id' => $id === 0 ? 55 : $id, 'changed' => true, 'untemplated_step' => $this->untemplatedStep, 'host_id' => $this->untemplatedStep ? $this->stepHost : $edit->hostId];
    });
    $gateway->method('addRrdItem')->willReturnCallback(function (): int {
        if ($this->writeFailure !== null) {
            throw $this->writeFailure;
        }
        $this->rowChanges[] = 'rrd_add';

        return 33;
    });
    $gateway->method('removeRrdItem')->willReturnCallback(function (): void {
        $this->rowChanges[] = 'rrd_remove';
    });
    $gateway->method('toggleActive')->willReturnCallback(function (): void {
        $this->rowChanges[] = 'toggle';
    });
    $gateway->method('select')->willReturnCallback(fn(): array => $this->readFailure !== null ? throw $this->readFailure : [
        'items' => [['id' => 21, 'name' => 'Core Traffic <script>', 'revision' => REVISION]],
        'devices' => [0 => 'None', 12 => 'Core (10.0.0.1)'],
        'dependent_graphs' => ['Core Graph <img src=x>'],
        'delete_modes' => [1 => 'Leave dependent Graphs untouched.', 2 => 'Delete Graph Items.'],
        'default_delete_mode' => 1,
    ]);
    $gateway->method('apply')->willReturnCallback(function (int $actorId, string $operation, array $revisions, array $options): void {
        if ($this->writeFailure !== null) {
            throw $this->writeFailure;
        }
        if ($this->conflict) {
            throw new DataSourceConflict('Stale.');
        }
        $this->applied[] = [$operation, $revisions, $options];
    });
    $container->set(DataSourceEditorGateway::class, $gateway);

    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/']);
    $container->set(LegacyConfiguration::class, $configuration);

    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $pdo->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('list escapes names and rejects invalid regex filter', function (): void {
    $response = request('GET', '/graphing/data-sources');
    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getContent())->toContain('Core Traffic &lt;script&gt;');

    // The worker refuses the first; the page refuses the others without asking it.
    foreach (['[unterminated', str_repeat('a', 51), 'a;b'] as $filter) {
        $refused = request('GET', '/graphing/data-sources?rfilter=' . rawurlencode($filter));
        expect([$refused->getStatusCode(), $refused->getContent()])->toBe([400, 'Invalid list filters.'], $filter);
    }
});

test('edit masks stored secrets and preserves them when blank', function (): void {
    foreach (['1' => 'Record Updated', 'unchanged' => 'No changes were necessary.'] as $saved => $message) {
        expect((string) request('GET', '/graphing/data-sources/21/edit?saved=' . $saved)->getContent())->toContain('<p><output>' . $message . '</output></p>');
    }

    $get = request('GET', '/graphing/data-sources/21/edit?debug=1');
    expect($get->getStatusCode())->toBe(200);
    $html = (string) $get->getContent();
    expect($html)->not->toContain('TOPSECRET')
        ->toContain('rrdtool create /rra/core_21.rrd');
    $token = extractToken($html, 'data_source_edit[_token]');

    $post = request('POST', '/graphing/data-sources/21/edit?view_rrd=31', [
        'data_source_edit' => [
            '_token' => $token,
            'data_template_id' => '0',
            'host_id' => '12',
            'ds_name' => 'Updated Traffic',
            'ds_data_source_path' => '<path_rra>/core_21.rrd',
            'ds_data_input_id' => '1',
            'ds_data_source_profile_id' => '1',
            'ds_rrd_step' => '300',
            'ds_active' => '1',
            'rrd_31_data_source_name' => 'traffic_in',
            'rrd_31_rrd_minimum' => '0',
            'rrd_31_rrd_maximum' => '2000',
            'rrd_31_data_source_type_id' => '2',
            'rrd_31_rrd_heartbeat' => '600',
            'custom_9' => '',
            'revision' => REVISION,
        ],
    ]);
    expect($post->getStatusCode())->toBe(303)
        ->and($this->saves)->toHaveCount(1)
        ->and($this->saves[0][1]->customValues[9])->toBe(['submitted' => false, 'value' => '']);

    // Schema width and range enforcement returns 422 before hitting the worker.
    $oversized = request('POST', '/graphing/data-sources/21/edit?view_rrd=31', [
        'data_source_edit' => [
            '_token' => $token,
            'data_template_id' => '0',
            'host_id' => '12',
            'ds_name' => str_repeat('x', 251),
            'ds_data_source_path' => '<path_rra>/core_21.rrd',
            'ds_data_input_id' => '1',
            'ds_data_source_profile_id' => '1',
            'ds_rrd_step' => '300',
            'ds_active' => '1',
            'rrd_31_data_source_name' => 'traffic_in',
            'rrd_31_rrd_minimum' => '0',
            'rrd_31_rrd_maximum' => '2000',
            'rrd_31_data_source_type_id' => '2',
            'rrd_31_rrd_heartbeat' => '600',
            'custom_9' => '',
            'revision' => REVISION,
        ],
    ]);
    expect($oversized->getStatusCode())->toBe(422)
        ->and($this->saves)->toHaveCount(1);
});

test('refusal about a field the form does not offer is drawn on the form', function (): void {
    $token = extractToken((string) request('GET', '/graphing/data-sources/21/edit')->getContent(), 'data_source_edit[_token]');
    $this->refusal = new DataSourceRejected('Enter a Data Source name.', 'not_offered');
    $response = request('POST', '/graphing/data-sources/21/edit', ['data_source_edit' => [
        '_token' => $token,
        'data_template_id' => '0',
        'host_id' => '12',
        'ds_name' => 'Core Traffic',
        'ds_data_source_path' => '<path_rra>/core_21.rrd',
        'ds_data_input_id' => '1',
        'ds_data_source_profile_id' => '1',
        'ds_rrd_step' => '300',
        'ds_active' => '1',
        'rrd_31_data_source_name' => 'traffic_in',
        'rrd_31_rrd_minimum' => '0',
        'rrd_31_rrd_maximum' => '1000',
        'rrd_31_data_source_type_id' => '2',
        'rrd_31_rrd_heartbeat' => '600',
        'custom_9' => '',
        'revision' => REVISION,
    ]]);

    expect($response->getStatusCode())->toBe(422)
        ->and((string) $response->getContent())->toContain('Enter a Data Source name.');
});

test('a save that only chose the template goes on to the second step', function (): void {
    $token = extractToken((string) request('GET', '/graphing/data-sources/21/edit')->getContent(), 'data_source_edit[_token]');
    $submitted = [
        '_token' => $token,
        'host_id' => '12',
        'data_template_id' => '0',
        'ds_name' => 'Core Traffic',
        'ds_data_source_path' => '<path_rra>/core_21.rrd',
        'ds_data_input_id' => '1',
        'ds_data_source_profile_id' => '1',
        'ds_rrd_step' => '300',
        'ds_active' => '1',
        'rrd_31_data_source_name' => 'traffic_in',
        'rrd_31_rrd_minimum' => '0',
        'rrd_31_rrd_maximum' => '1000',
        'rrd_31_data_source_type_id' => '2',
        'rrd_31_rrd_heartbeat' => '600',
        'custom_9' => '',
        'revision' => REVISION,
    ];
    $this->untemplatedStep = true;
    foreach ([12 => '/graphing/data-sources/new?host_id=12&untemplated=1', 0 => '/graphing/data-sources/new?untemplated=1'] as $host => $location) {
        $this->stepHost = $host;
        $response = request('POST', '/graphing/data-sources/21/edit', ['data_source_edit' => $submitted]);
        expect($response->getStatusCode())->toBe(303)
            ->and($response->headers->get('Location'))->toBe($location);
    }

    // An existing record is not saved without the revision the form was drawn from.
    $unrevised = request('POST', '/graphing/data-sources/21/edit', ['data_source_edit' => ['revision' => ''] + $submitted]);
    expect($unrevised->getStatusCode())->toBe(422)
        ->and((string) $unrevised->getContent())->toContain('Invalid Data Source request.')
        ->and($this->saves)->toHaveCount(2);
});

test('bulk delete renders dependent graphs and applies csrf protected submission', function (): void {
    $get = request('GET', '/graphing/data-sources/actions/delete?id[]=21');
    expect($get->getStatusCode())->toBe(200);
    $html = (string) $get->getContent();
    expect($html)->toContain('Core Graph &lt;img src=x&gt;');
    $token = extractToken($html, 'data_source_action[_token]');

    $post = request('POST', '/graphing/data-sources/actions/delete', [
        'data_source_action' => [
            '_token' => $token,
            'selection' => '21',
            'revisions' => json_encode([21 => REVISION], JSON_THROW_ON_ERROR),
            'delete_type' => '2',
        ],
    ]);
    expect($post->getStatusCode())->toBe(303)
        ->and($this->applied)->toHaveCount(1)
        ->and($this->applied[0][0])->toBe('delete')
        ->and($this->applied[0][2]['delete_type'])->toBe(2);
});

test('legacy endpoint redirects get and refuses post with 409', function (): void {
    $list = request('GET', '/management/data-sources/legacy?host_id=12');
    expect($list->getStatusCode())->toBe(302)
        ->and($list->headers->get('Location'))->toBe('/graphing/data-sources?host_id=12');
    $searched = request('GET', '/management/data-sources/legacy?host_id=12&rfilter=' . str_repeat('a', 51));
    expect($searched->headers->get('Location'))->toBe('/graphing/data-sources?host_id=12');
    // The old filter script sent the search in base64, which may be longer than the search itself.
    foreach (['eth[0-9]', str_repeat('é', 25)] as $search) {
        $encoded = request('GET', '/management/data-sources/legacy?host_id=12&rfilter=' . rawurlencode(base64_encode($search)));
        expect($encoded->headers->get('Location'))->toBe('/graphing/data-sources?' . http_build_query(['host_id' => '12', 'rfilter' => $search]));
    }

    $edit = request('GET', '/management/data-sources/legacy?action=ds_edit&id=21&debug=1');
    expect($edit->getStatusCode())->toBe(302)
        ->and($edit->headers->get('Location'))->toBe('/graphing/data-sources/21/edit?debug=1');

    $create = request('GET', '/management/data-sources/legacy?action=ds_edit&host_id=12&new=1');
    expect($create->getStatusCode())->toBe(302)
        ->and($create->headers->get('Location'))->toBe('/graphing/data-sources/new?host_id=12&untemplated=1');

    expect(request('POST', '/management/data-sources/legacy')->getStatusCode())->toBe(409);

    $this->denied = true;
    expect(request('GET', '/graphing/data-sources')->getStatusCode())->toBe(403);
});

dataset('changes', function (): iterable {
    $revision = ['revision' => REVISION];
    yield 'create' => ['/graphing/data-sources/new?untemplated=1', 'data_source_edit', [
        'data_template_id' => '0',
        'host_id' => '0',
        'ds_name' => 'New Traffic',
        'ds_data_source_path' => '',
        'ds_data_input_id' => '1',
        'ds_data_source_profile_id' => '1',
        'ds_rrd_step' => '300',
        'ds_active' => '1',
        'rrd_0_data_source_name' => 'ds',
        'rrd_0_rrd_minimum' => '0',
        'rrd_0_rrd_maximum' => '100',
        'rrd_0_data_source_type_id' => '1',
        'rrd_0_rrd_heartbeat' => '600',
        'revision' => '',
    ]];
    yield 'edit' => ['/graphing/data-sources/21/edit', 'data_source_edit', editFields()];
    yield 'RRD item add' => ['/graphing/data-sources/21/rrd/add', null, $revision];
    yield 'RRD item remove' => ['/graphing/data-sources/21/rrd/31/remove', null, $revision];
    yield 'toggle' => ['/graphing/data-sources/21/toggle', null, $revision + ['enable' => '0']];
    yield 'bulk action' => ['/graphing/data-sources/actions/delete', 'data_source_action', [
        'selection' => '21',
        'revisions' => '{"21":"' . REVISION . '"}',
        'delete_type' => '2',
    ]];
});

test('a change with a missing or wrong token is refused', function (string $path, ?string $form, array $fields): void {
    foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
        $post = $form === null ? $fields + $token : [$form => $fields + $token];
        expect(request('POST', $path, $post)->getStatusCode())->toBe(422, $case)
            ->and(changeCount())->toBe(0, $case);
    }
    // With its token the same request is a change, so the token alone was refused above.
    $fields['_token'] = 'csrf-token';
    expect(request('POST', $path, $form === null ? $fields : [$form => $fields])->getStatusCode())->toBe(303)
        ->and(changeCount())->toBe(1);
})->with('changes');

test('a sign in the access check no longer accepts answers 401', function (): void {
    $this->expired = true;
    $pages = ['/graphing/data-sources', '/graphing/data-sources/21/edit', '/graphing/data-sources/actions/delete?id[]=21'];
    foreach ($pages as $path) {
        $response = request('GET', $path);
        expect($response->getStatusCode())->toBe(401, $path)
            ->and($response->getContent())->toBe('Access denied.', $path);
    }
    foreach (['21/rrd/add', '21/rrd/31/remove', '21/toggle'] as $path) {
        $response = request('POST', '/graphing/data-sources/' . $path, ['_token' => 'csrf-token', 'revision' => REVISION, 'enable' => '0']);
        expect($response->getStatusCode())->toBe(401, $path);
    }
    expect(changeCount())->toBe(0);
});

dataset('refused requests', function (): iterable {
    $missing = 'Data Source not found.';
    yield 'edit: unknown record' => ['GET', '/graphing/data-sources/999/edit', 404, $missing];
    yield 'edit: id beyond the column' => ['GET', '/graphing/data-sources/4294967296/edit', 404, $missing];
    yield 'edit: debug switch' => ['GET', '/graphing/data-sources/21/edit?debug=2', 400, 'Invalid Data Source request.'];
    yield 'edit: device id' => ['GET', '/graphing/data-sources/new?host_id=abc', 400, 'Invalid Data Source request.'];
    yield 'add item: id beyond the column' => ['POST', '/graphing/data-sources/4294967296/rrd/add', 404, $missing];
    yield 'remove item: item id beyond the column' => ['POST', '/graphing/data-sources/21/rrd/9999999999/remove', 404, $missing];
    yield 'toggle: id beyond the column' => ['POST', '/graphing/data-sources/4294967296/toggle', 404, $missing];
    yield 'bulk: malformed selection' => ['GET', '/graphing/data-sources/actions/delete?id[]=abc', 400, 'Invalid Data Source selection.'];
});

test('a request for something the page does not offer is refused', function (string $method, string $path, int $status, string $message): void {
    $response = request($method, $path, $method === 'POST' ? ['_token' => 'csrf-token', 'revision' => REVISION, 'enable' => '0'] : []);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getContent())->toBe($message)
        ->and(changeCount())->toBe(0);
})->with('refused requests');

test('an empty bulk selection returns to the list', function (): void {
    $response = request('GET', '/graphing/data-sources/actions/delete');

    expect($response->headers->get('Location'))->toBe('/graphing/data-sources');
});

dataset('failed reads', function (): iterable {
    $broken = new \RuntimeException('private database detail');
    yield 'list' => ['/graphing/data-sources', $broken, 503, 'Unable to load Data Sources. Reload before retrying.'];
    yield 'bulk selection' => ['/graphing/data-sources/actions/delete?id[]=21', $broken, 503, 'Unable to load Data Sources. Reload before retrying.'];
    yield 'bulk selection gone' => ['/graphing/data-sources/actions/delete?id[]=21', new DataSourceNotFound('gone'), 404, 'One or more selected Data Sources no longer exist.'];
});

test('a read that fails is reported without its detail', function (string $path, \Throwable $failure, int $status, string $message): void {
    $this->readFailure = $failure;

    $response = request('GET', $path);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getContent())->toBe($message);
})->with('failed reads');

test('an uncertain save answers 502', function (): void {
    $this->broken = true;
    $response = request('POST', '/graphing/data-sources/21/edit', ['data_source_edit' => editFields() + ['_token' => 'csrf-token']]);

    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->toContain('Save outcome is uncertain. Reload before retrying.');
});

test('a field the form does not offer is refused', function (): void {
    $extra = ['_token' => 'csrf-token', 'surprise' => '1'];
    foreach ([
        '/graphing/data-sources/21/edit' => ['data_source_edit' => editFields() + $extra],
        '/graphing/data-sources/actions/delete' => ['data_source_action' => ['selection' => '21', 'revisions' => '{"21":"' . REVISION . '"}', 'delete_type' => '2'] + $extra],
    ] as $path => $post) {
        $response = request('POST', $path, $post);
        expect($response->getStatusCode())->toBe(422, $path)
            ->and((string) $response->getContent())->toInclude('Unexpected fields were submitted.', $path);
    }
    expect(changeCount())->toBe(0);
});

test('a bulk submission without a revision for each selected row says so', function (): void {
    $response = request('POST', '/graphing/data-sources/actions/delete', ['data_source_action' => [
        '_token' => 'csrf-token',
        'selection' => '21',
        'revisions' => '{}',
        'delete_type' => '2',
    ]]);

    expect($response->getStatusCode())->toBe(422)
        ->and((string) $response->getContent())->toContain('Invalid Data Source selection.')
        ->and(changeCount())->toBe(0);
});

test('the editor offers only the fields that can change and saves what they hold', function (): void {
    $this->state = [
        'editable_source_fields' => ['name' => true, 'data_source_path' => false],
        'source_values' => ['name' => 'Core Traffic', 'data_source_path' => '<path_rra>/core_21.rrd'],
        'output_fields' => [0 => 'Not Selected', 5 => 'octets'],
        'rrd_items' => [[
            'id' => 31,
            'name' => 'traffic_in',
            'editable' => ['data_source_name' => false, 'data_input_field_id' => true],
            'values' => ['data_source_name' => 'traffic_in', 'data_input_field_id' => '0'],
        ]],
        'custom_fields' => [
            ['id' => 8, 'name' => 'Community', 'editable' => true, 'host_derived' => false, 'host_label' => '', 'secret' => false, 'has_stored_value' => true, 'allow_nulls' => false, 'value' => 'public'],
            ['id' => 9, 'name' => 'Host Address', 'editable' => false, 'host_derived' => true, 'host_label' => 'Core', 'secret' => false, 'has_stored_value' => true, 'allow_nulls' => true, 'value' => '10.0.0.1'],
        ],
    ];

    $editor = xpath(request('GET', '/graphing/data-sources/21/edit'));
    foreach (['ds_name' => 1, 'ds_data_source_path' => 0, 'rrd_31_data_source_name' => 0, 'rrd_31_data_input_field_id' => 1, 'custom_8' => 1, 'custom_9' => 0] as $field => $controls) {
        expect($editor->query('//*[@name="data_source_edit[' . $field . ']"]')->length)->toBe($controls, $field);
    }
    expect($editor->evaluate('string(//input[@name="data_source_edit[custom_8]"]/@value)'))->toBe('public');

    $saved = request('POST', '/graphing/data-sources/21/edit', ['data_source_edit' => [
        'data_template_id' => '0',
        'host_id' => '12',
        'ds_name' => 'Core Traffic',
        'rrd_31_data_input_field_id' => '5',
        'custom_8' => 'private',
        'revision' => REVISION,
        '_token' => 'csrf-token',
    ]]);
    expect($saved->getStatusCode())->toBe(303, (string) $saved->getContent());
    $edit = $this->saves[0][1];
    expect((string) $edit->rrdFields[31]['data_input_field_id'])->toBe('5')
        ->and($edit->customValues[8])->toBe(['submitted' => true, 'value' => 'private']);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(9, $edit->customValues);
});

test('a bulk device change sends the chosen device', function (): void {
    $page = xpath(request('GET', '/graphing/data-sources/actions/change-device?id[]=21'));
    expect($page->query('//select[@name="data_source_action[host_id]"]/option')->length)->toBe(2);

    $response = confirm('change-device', ['host_id' => '12']);

    expect($response->getStatusCode())->toBe(303)
        ->and($this->applied[0][2]['host_id'])->toBe(12);
});

dataset('failed writes', function (): iterable {
    $gone = new DataSourceNotFound('gone');
    yield 'add item: session ended' => ['add', new DataSourceAccessDenied(true), 401, 'Access denied.'];
    yield 'add item: gone' => ['add', $gone, 404, 'Data Source not found.'];
    yield 'add item: stale' => ['add', new DataSourceConflict('Stale.'), 409, 'The Data Source changed since you opened this page. Reload before retrying.'];
    yield 'bulk: not permitted' => ['bulk', new DataSourceAccessDenied(false), 403, 'Access denied.'];
    yield 'bulk: gone' => ['bulk', $gone, 404, 'One or more selected Data Sources no longer exist.'];
});

test('a change that cannot be made says why', function (string $change, \Throwable $failure, int $status, string $message): void {
    $this->writeFailure = $failure;

    $response = $change === 'add'
        ? request('POST', '/graphing/data-sources/21/rrd/add', ['_token' => 'csrf-token', 'revision' => REVISION])
        : confirm('delete', ['delete_type' => '2']);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getContent())->toBe($message)
        ->and(changeCount())->toBe(0);
})->with('failed writes');

test('more rows than one action takes are refused', function (): void {
    $response = request('GET', '/graphing/data-sources/actions/delete?' . http_build_query(['id' => range(1, DataSourceEdit::MAX_BATCH + 1)]));

    expect($response->getStatusCode())->toBe(400)
        ->and($response->getContent())->toBe('Select up to ' . DataSourceEdit::MAX_BATCH . ' rows at a time.');
});

test('a legacy action that is not text is refused', function (): void {
    $response = request('GET', '/management/data-sources/legacy?action[]=ds_edit');

    expect($response->getStatusCode())->toBe(400)
        ->and($response->getContent())->toBe('Invalid Data Source link.');
});

/** @param array<string, string> $fields */
function confirm(string $operation, array $fields): Response
{
    return request('POST', '/graphing/data-sources/actions/' . $operation, ['data_source_action' => $fields + [
        '_token' => 'csrf-token',
        'selection' => '21',
        'revisions' => '{"21":"' . REVISION . '"}',
    ]]);
}

function xpath(Response $response): \DOMXPath
{
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) $response->getContent()))->toBeTrue();

    return new \DOMXPath($dom);
}

function changeCount(): int
{
    return count(test()->saves) + count(test()->applied) + count(test()->rowChanges);
}

/** @return array<string, string> the fields of the editor of Data Source 21, without the token */
function editFields(): array
{
    return [
        'data_template_id' => '0',
        'host_id' => '12',
        'ds_name' => 'Core Traffic',
        'ds_data_source_path' => '<path_rra>/core_21.rrd',
        'ds_data_input_id' => '1',
        'ds_data_source_profile_id' => '1',
        'ds_rrd_step' => '300',
        'ds_active' => '1',
        'rrd_31_data_source_name' => 'traffic_in',
        'rrd_31_rrd_minimum' => '0',
        'rrd_31_rrd_maximum' => '1000',
        'rrd_31_data_source_type_id' => '2',
        'rrd_31_rrd_heartbeat' => '600',
        'custom_9' => '',
        'revision' => REVISION,
    ];
}

/** @param array<string, mixed> $post */
function request(string $method, string $uri, array $post = []): Response
{
    $server = ['HTTP_HOST' => 'localhost'];
    if ($method === 'POST') {
        $server['HTTP_ORIGIN'] = 'http://localhost';
    }

    return test()->kernel->handle(Request::create($uri, $method, $post, [], [], $server));
}

function extractToken(string $html, string $fieldName): string
{
    $quoted = preg_quote($fieldName, '/');
    expect($html)->toMatch('/name="' . $quoted . '"[^>]*\svalue="([^"]+)"/');
    preg_match('/name="' . $quoted . '"[^>]*\svalue="([^"]+)"/', $html, $m);

    return $m[1];
}
