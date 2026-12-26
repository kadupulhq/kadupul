<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphRoutes;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\GraphEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphConflict;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->untemplatedStep = false;
    $this->stepHost = 0;
    $this->conflict = false;
    $this->accessFailure = null;
    $this->readFailure = null;
    $this->applyFailure = null;
    $this->listFilters = [];
    $this->selectedTrees = [];
    $this->state = [];
    $this->itemAlpha = 'FF';
    $this->templateId = 0;
    $this->opensLocked = false;
    $this->rowChanges = [];
    $this->saves = [];
    $this->itemSaves = [];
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
    $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => !$this->denied && $actor === 42 && in_array($realm, [5, 8], true));
    $container->set(RealmAccessChecker::class, $realms);

    $access = $this->createMock(AggregateTemplateEditorAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
        $this->accessFailure !== null => throw $this->accessFailure,
        $this->actor === null => throw new AggregateTemplateAccessDenied(true),
        $this->denied => throw new AggregateTemplateAccessDenied(false),
        default => $this->actor,
    });
    $container->set(AggregateTemplateEditorAccess::class, $access);

    $gateway = $this->createMock(GraphEditorGateway::class);
    $gateway->method('list')->willReturnCallback(function (int $actorId, array $filters): array {
        $this->listFilters[] = $filters;
        if ($filters['rfilter'] === '[unterminated') {
            throw new GraphRejected('Invalid list filters.');
        }

        return $this->readFailure !== null ? throw $this->readFailure : [
            'header' => 'Graph Management [ All Devices ]',
            'can_create' => true,
            'records' => [
                ['id' => 101, 'title' => 'Traffic <script>', 'source_type' => 'Graph Template', 'source_name' => 'Interface - Traffic', 'size' => '120x500'],
            ],
            'has_next' => false,
            'sites' => [['id' => 1, 'name' => 'HQ']],
            'devices' => [['id' => 12, 'name' => 'Core (10.0.0.1)']],
            'templates' => [['id' => 'cg_4', 'name' => 'Interface - Traffic']],
            'trees' => [['id' => 2, 'name' => 'Main Tree']],
        ];
    });
    $gateway->method('find')->willReturnCallback(function (int $actorId, int $id, int $hostId, bool $untemplated, ?bool $locked, bool $debug): array {
        if ($id === 999) {
            throw new GraphNotFound('Graph not found.');
        }

        return array_replace([
            'id' => $id,
            'title' => 'Traffic <script>',
            'graph_template_id' => $this->templateId,
            'template_spec' => '0',
            'graph_template_name' => '',
            'host_id' => 12,
            'host_label' => 'Core (10.0.0.1)',
            'multi_device' => false,
            'locked' => $locked ?? $this->opensLocked,
            'untemplated' => true,
            'can_change_template' => true,
            'can_change_device' => true,
            'templates' => ['0' => 'None', '4' => 'Interface - Traffic'],
            'devices' => [0 => 'None', 12 => 'Core (10.0.0.1)'],
            'image_formats' => [1 => 'PNG', 3 => 'SVG'],
            'editable_graph_fields' => ['title' => true, 'height' => true, 'width' => true, 'base_value' => true, 'image_format_id' => true],
            'graph_values' => ['title' => 'Traffic Graph', 'height' => '120', 'width' => '500', 'base_value' => '1000', 'image_format_id' => '1'],
            'input_fields' => [],
            'items' => [
                ['id' => 77, 'sequence' => 1, 'type' => 'LINE1', 'data_source' => 'Core (traffic_in)', 'cf' => 'AVERAGE', 'text_format' => 'Inbound', 'value' => '', 'color_hex' => '00FF00', 'hard_return' => false],
            ],
            'related_data_sources' => [['id' => 21, 'name' => 'Core Traffic']],
            'debug_command' => $debug ? 'rrdtool graph -' : null,
            'debug_output' => $debug ? 'OK' : null,
            'revision' => REVISION,
        ], $this->state);
    });
    $gateway->method('save')->willReturnCallback(function (int $actorId, int $id, GraphEdit $edit, string $revision): array {
        if ($this->conflict) {
            throw new GraphConflict('Stale.');
        }
        $this->saves[] = [$id, $edit, $revision];

        return ['id' => $id === 0 ? 102 : $id, 'changed' => true, 'untemplated_step' => $this->untemplatedStep, 'host_id' => $this->untemplatedStep ? $this->stepHost : $edit->hostId];
    });
    $gateway->method('findItem')->willReturnCallback(fn(): array => $this->readFailure !== null ? throw $this->readFailure : [
        'graph_id' => 101,
        'graph_title' => 'Traffic <script>',
        'item_id' => 77,
        'host_filter' => 12,
        'data_template_filter' => -1,
        'devices' => [-1 => 'Any', 0 => 'None', 12 => 'Core (10.0.0.1)'],
        'data_templates' => [-1 => 'Any', 0 => 'None', 4 => 'Interface - Traffic'],
        'task_items' => [0 => 'None', 31 => 'Core (traffic_in)'],
        'graph_types' => [4 => 'LINE1', 20 => 'LINE:STACK'],
        'colors' => [0 => 'None', 5 => 'Green (#00FF00)'],
        'consolidation_functions' => [1 => 'AVERAGE', 4 => 'LAST'],
        'cdefs' => [0 => 'None'],
        'vdefs' => [0 => 'None'],
        'gprints' => [2 => 'Normal'],
        'values' => ['task_item_id' => '31', 'graph_type_id' => '20', 'color_id' => '5', 'alpha' => $this->itemAlpha, 'consolidation_function_id' => '1', 'gprint_id' => '2', 'line_width' => '2.50', 'text_format' => 'Inbound'],
        'revision' => REVISION,
    ]);
    $gateway->method('saveItem')->willReturnCallback(function (int $actorId, int $graphId, int $itemId, array $itemPayload, string $revision): int {
        $this->itemSaves[] = [$graphId, $itemId, $itemPayload, $revision];

        return $itemId === 0 ? 78 : $itemId;
    });
    $gateway->method('moveItem')->willReturnCallback(function (): void {
        $this->rowChanges[] = 'move';
    });
    $gateway->method('removeItem')->willReturnCallback(function (): void {
        $this->rowChanges[] = 'remove';
    });
    $gateway->method('itemDataSources')->willReturnCallback(fn(): array => $this->readFailure !== null ? throw $this->readFailure : [
        ['id' => 0, 'label' => 'None'],
        ['id' => 31, 'label' => 'Core <x> (traffic_in)'],
    ]);
    $gateway->method('select')->willReturnCallback(function (int $actorId, string $operation, array $ids, int $treeId): array {
        $this->selectedTrees[] = $treeId;

        return $this->readFailure !== null ? throw $this->readFailure : [
            'items' => [['id' => 101, 'title' => 'Traffic <script>', 'revision' => REVISION]],
            'delete_modes' => [1 => 'Leave referenced Data Sources untouched.', 2 => 'Delete Data Sources.'],
            'default_delete_mode' => 1,
            'referenced_data_sources' => ['Core DS'],
            'templates' => ['4' => 'Interface - Traffic'],
            'devices' => [0 => 'None', 12 => 'Core (10.0.0.1)'],
            'aggregate_templates' => [3 => 'Total Traffic'],
            'default_title_format' => 'Aggregate Traffic',
            'aggregate' => [
                'choices' => [
                    'graph_type' => [0 => 'Keep Graph Types', 50 => 'Keep Type and STACK', 8 => 'Convert to AREA/STACK Graph'],
                    'total' => [1 => 'No Totals', 2 => 'Print All Legend Items'],
                    'total_type' => [1 => 'Total Similar Data Sources', 2 => 'Total All Data Sources'],
                    'order_type' => [1 => 'No Reordering', 3 => 'Graph, Data Source'],
                ],
                'defaults' => ['graph_type' => 8, 'total' => 1, 'total_type' => 1, 'order_type' => 1],
            ],
            'reports' => [1 => 'Weekly Report'],
            'timespans' => [5 => 'Last 6 Hours', 7 => 'Last Day'],
            'default_timespan' => 7,
            'alignments' => [1 => 'Left', 2 => 'Center'],
            'trees' => [2 => 'Main Tree'],
            'branches' => [0 => '[Root]', 21 => 'Core Routers'],
        ];
    });
    $gateway->method('apply')->willReturnCallback(function (int $actorId, string $operation, array $revisions, array $options): array {
        $this->applied[] = [$operation, $revisions, $options];
        if ($this->applyFailure !== null) {
            throw $this->applyFailure;
        }

        return $operation === 'create-aggregate' ? ['aggregate_graph_id' => 300] : [];
    });
    $container->set(GraphEditorGateway::class, $gateway);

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

test('graph list editor and item editor render and save', function (): void {
    $list = request('GET', '/graphing/graphs?template_id=cg_4');
    expect($list->getStatusCode())->toBe(200)
        ->and((string) $list->getContent())->toContain('Traffic &lt;script&gt;');
    // The worker refuses the first; the page refuses the others without asking it.
    foreach (['[unterminated', str_repeat('a', 51), 'a;b'] as $filter) {
        $refused = request('GET', '/graphing/graphs?rfilter=' . rawurlencode($filter));
        expect([$refused->getStatusCode(), $refused->getContent()])->toBe([400, 'Invalid list filters.'], $filter);
    }

    foreach (['1' => 'Record Updated', 'unchanged' => 'No changes were necessary.'] as $saved => $message) {
        expect((string) request('GET', '/graphing/graphs/101/edit?saved=' . $saved)->getContent())->toContain('<p><output>' . $message . '</output></p>');
    }
    $edit = request('GET', '/graphing/graphs/101/edit?debug=1');
    expect($edit->getStatusCode())->toBe(200);
    $editHtml = (string) $edit->getContent();
    expect($editHtml)->toContain('rrdtool graph -');
    $token = extractToken($editHtml, 'graph_edit[_token]');

    $save = request('POST', '/graphing/graphs/101/edit', [
        'graph_edit' => [
            '_token' => $token,
            'template_spec' => '0',
            'host_id' => '12',
            'g_title' => 'Updated Graph',
            'g_height' => '150',
            'g_width' => '600',
            'g_base_value' => '1000',
            'g_image_format_id' => '1',
            'revision' => REVISION,
        ],
    ]);
    expect($save->getStatusCode())->toBe(303)
        ->and($this->saves)->toHaveCount(1);

    $itemGet = request('GET', '/graphing/graphs/101/items/77/edit');
    expect($itemGet->getStatusCode())->toBe(200);
    $itemToken = extractToken((string) $itemGet->getContent(), 'graph_item_edit[_token]');
    $itemSave = request('POST', '/graphing/graphs/101/items/77/edit', [
        'graph_item_edit' => [
            '_token' => $itemToken,
            'host_id' => '12',
            'data_template_id' => '-1',
            'graph_type_id' => '20',
            'task_item_id' => '31',
            'color_id' => '5',
            'alpha' => 'FF',
            'consolidation_function_id' => '1',
            'cdef_id' => '0',
            'vdef_id' => '0',
            'value' => '',
            'gprint_id' => '2',
            'textalign' => '',
            'text_format' => 'Inbound',
            'line_width' => '2.50',
            'dashes' => '',
            'dash_offset' => '',
            'revision' => REVISION,
        ],
    ]);
    expect($itemSave->getStatusCode())->toBe(303)
        ->and($this->itemSaves)->toHaveCount(1);

    // Oversized dashes (> 20 chars) returns 422 before reaching the worker.
    $badDashes = request('POST', '/graphing/graphs/101/items/77/edit', [
        'graph_item_edit' => [
            '_token' => extractToken((string) request('GET', '/graphing/graphs/101/items/77/edit')->getContent(), 'graph_item_edit[_token]'),
            'host_id' => '12',
            'data_template_id' => '-1',
            'task_item_id' => '31',
            'graph_type_id' => '4',
            'color_id' => '5',
            'alpha' => 'FF',
            'consolidation_function_id' => '1',
            'cdef_id' => '0',
            'vdef_id' => '0',
            'value' => '',
            'gprint_id' => '2',
            'textalign' => '',
            'text_format' => 'Inbound',
            'line_width' => '1.00',
            'dashes' => '1,2,3,4,5,6,7,8,9,10,11',
            'dash_offset' => '0',
            'revision' => REVISION,
        ],
    ]);
    expect($badDashes->getStatusCode())->toBe(422)
        ->and($this->itemSaves)->toHaveCount(1);

    $ajax = request('GET', '/graphing/graphs/items/data-sources?host_id=12&data_template_id=-1&task_item_id=31');
    expect($ajax->getStatusCode())->toBe(200)
        ->and((string) $ajax->getContent())->toContain('Core &lt;x&gt; (traffic_in)');
});

dataset('template filters', function (): iterable {
    yield 'all templates' => ['-1', true];
    yield 'no template' => ['0', true];
    yield 'template id' => ['12', true];
    yield 'graph template' => ['cg_5', true];
    yield 'data query graph' => ['dq_17', true];
    yield 'trailing text' => ['5 OR 1=1', false];
    yield 'trailing line end' => ["cg_5\n", false];
    yield 'leading text' => ['x-1', false];
    yield 'graph template with text' => ["cg_5'; DROP TABLE host", false];
    yield 'embedded digit' => ['abc1', false];
    yield 'empty' => ['', false];
});

test('the template filter accepts only a whole template reference', function (string $filter, bool $valid): void {
    $query = '?' . http_build_query(['template_id' => $filter]);
    $list = request('GET', '/graphing/graphs' . $query);
    expect($list->getStatusCode())->toBe($valid ? 200 : 400)
        ->and(array_column($this->listFilters, 'template_id'))->toBe($valid ? [$filter] : []);

    // An old link keeps a filter the list accepts, and leaves out the default and anything else.
    $legacy = request('GET', '/management/graphs/legacy' . $query);
    expect($legacy->getStatusCode())->toBe(302)
        ->and($legacy->headers->get('Location'))->toBe('/graphing/graphs' . ($valid && $filter !== '-1' ? $query : ''));
})->with('template filters');

test('a save that only chose the template goes on to the second step', function (): void {
    $token = extractToken((string) request('GET', '/graphing/graphs/101/edit')->getContent(), 'graph_edit[_token]');
    $submitted = [
        '_token' => $token,
        'host_id' => '12',
        'template_spec' => '0',
        'g_title' => 'Updated Graph',
        'g_height' => '150',
        'g_width' => '600',
        'g_base_value' => '1000',
        'g_image_format_id' => '1',
        'revision' => REVISION,
    ];
    $this->untemplatedStep = true;
    foreach ([12 => '/graphing/graphs/new?host_id=12&untemplated=1', 0 => '/graphing/graphs/new?untemplated=1'] as $host => $location) {
        $this->stepHost = $host;
        $response = request('POST', '/graphing/graphs/101/edit', ['graph_edit' => $submitted]);
        expect($response->getStatusCode())->toBe(303)
            ->and($response->headers->get('Location'))->toBe($location);
    }

    // An existing record is not saved without the revision the form was drawn from.
    $unrevised = request('POST', '/graphing/graphs/101/edit', ['graph_edit' => ['revision' => ''] + $submitted]);
    expect($unrevised->getStatusCode())->toBe(422)
        ->and((string) $unrevised->getContent())->toContain('Invalid Graph request.')
        ->and($this->saves)->toHaveCount(2);
});

test('a graph opens as the installation says and stays as the user left it', function (): void {
    $this->templateId = 4;
    $this->opensLocked = true;
    $submitted = [
        'host_id' => '12',
        'template_spec' => '0',
        'g_title' => 'Updated Graph',
        'g_height' => '150',
        'g_width' => '600',
        'g_base_value' => '1000',
        'g_image_format_id' => '1',
        'revision' => REVISION,
    ];
    $locked = (string) request('GET', '/graphing/graphs/101/edit')->getContent();
    expect($locked)->toContain('Unlock Graph');
    $submitted['_token'] = extractToken($locked, 'graph_edit[_token]');
    expect(request('POST', '/graphing/graphs/101/edit', ['graph_edit' => $submitted])->getStatusCode())->toBe(409)
        ->and($this->saves)->toBe([]);

    $unlock = request('POST', '/graphing/graphs/101/lock', ['_token' => extractToken($locked, '_token'), 'locked' => '0']);
    expect($unlock->headers->get('Location'))->toBe('/graphing/graphs/101/edit?locked=0');
    $unlocked = (string) request('GET', '/graphing/graphs/101/edit?locked=0')->getContent();
    expect($unlocked)->toContain('Lock Graph');
    // The form and the debug link keep the graph unlocked, and so does the page that a save goes to.
    expect($unlocked)->toContain('action="/graphing/graphs/101/edit?locked=0"')
        ->toContain('href="/graphing/graphs/101/edit?debug=1&amp;locked=0"');
    $save = request('POST', '/graphing/graphs/101/edit?locked=0', ['graph_edit' => $submitted]);
    expect([$save->getStatusCode(), $save->headers->get('Location')])->toBe([303, '/graphing/graphs/101/edit?saved=1&locked=0'])
        ->and($this->saves)->toHaveCount(1);

    // Where graphs open unlocked, a user can still lock one.
    $this->opensLocked = false;
    expect(request('POST', '/graphing/graphs/101/edit', ['graph_edit' => $submitted])->getStatusCode())->toBe(303);
    $lock = request('POST', '/graphing/graphs/101/lock', ['_token' => extractToken($locked, '_token'), 'locked' => '1']);
    expect($lock->headers->get('Location'))->toBe('/graphing/graphs/101/edit?locked=1')
        ->and(request('POST', '/graphing/graphs/101/edit?locked=1', ['graph_edit' => $submitted])->getStatusCode())->toBe(409)
        ->and(request('GET', '/graphing/graphs/101/edit?locked=2')->getStatusCode())->toBe(400);

    // Old addresses keep their meaning.
    foreach (['lock' => '?locked=1', 'unlock' => '?locked=0', 'graph_edit' => ''] as $action => $query) {
        expect(request('GET', "/management/graphs/legacy?action=$action&id=101")->headers->get('Location'))->toBe('/graphing/graphs/101/edit' . $query);
    }
});

test('bulk aggregate creation redirects to aggregate graph editor', function (): void {
    $get = request('GET', '/graphing/graphs/actions/create-aggregate?id[]=101');
    expect($get->getStatusCode())->toBe(200);
    $token = extractToken((string) $get->getContent(), 'graph_action[_token]');
    // The settings are those the installation knows, with the ones the old page preselected.
    expect(selects((string) $get->getContent()))->toBe([
        'aggregate_graph_type' => ['0' => 'Keep Graph Types', '50' => 'Keep Type and STACK', '8*' => 'Convert to AREA/STACK Graph'],
        'aggregate_total' => ['1*' => 'No Totals', '2' => 'Print All Legend Items'],
        'aggregate_total_type' => ['1*' => 'Total Similar Data Sources', '2' => 'Total All Data Sources'],
        'aggregate_order_type' => ['1*' => 'No Reordering', '3' => 'Graph, Data Source'],
    ]);

    $post = request('POST', '/graphing/graphs/actions/create-aggregate', [
        'graph_action' => [
            '_token' => $token,
            'selection' => '101',
            'revisions' => json_encode([101 => REVISION], JSON_THROW_ON_ERROR),
            'title_format' => 'Combined Traffic',
            'gprint_prefix' => '|host_description|',
            'aggregate_graph_type' => '8',
            'aggregate_total' => '2',
            'aggregate_total_type' => '1',
            'aggregate_total_prefix' => 'Total',
            'aggregate_order_type' => '3',
        ],
    ]);
    expect($post->getStatusCode())->toBe(303)
        ->and($post->headers->get('Location'))->toBe('/graphing/aggregates/300/edit');
    $options = $this->applied[0][2];
    expect([$options['aggregate_graph_type'], $options['aggregate_total'], $options['aggregate_total_type'], $options['aggregate_order_type']])->toBe([8, 2, 1, 3]);
});

test('an aggregate that could not be created is reported on its form', function (): void {
    $get = request('GET', '/graphing/graphs/actions/create-aggregate?id[]=101');
    $this->applyFailure = new \RuntimeException('private database detail');

    $post = request('POST', '/graphing/graphs/actions/create-aggregate', ['graph_action' => [
        '_token' => extractToken((string) $get->getContent(), 'graph_action[_token]'),
        'selection' => '101', 'revisions' => json_encode([101 => REVISION], JSON_THROW_ON_ERROR),
        'title_format' => 'Combined Traffic', 'gprint_prefix' => '|host_description|', 'aggregate_graph_type' => '8',
        'aggregate_total' => '2', 'aggregate_total_type' => '1', 'aggregate_total_prefix' => 'Total', 'aggregate_order_type' => '3',
    ]]);

    expect($post->getStatusCode())->toBe(502)
        ->and($this->applied)->toHaveCount(1)
        ->and((string) $post->getContent())->toContain('Action outcome is uncertain. Reload before retrying.')
        ->and((string) $post->getContent())->toContain('value="Combined Traffic"')
        ->and((string) $post->getContent())->not->toContain('private database detail');
});

test('a report is offered the timespan of the user and a centred graph', function (): void {
    $page = request('GET', '/graphing/graphs/actions/place-on-report?id[]=101');
    expect($page->getStatusCode())->toBe(200)
        ->and(selects((string) $page->getContent()))->toBe(['report_id' => ['1' => 'Weekly Report'], 'timespan' => ['5' => 'Last 6 Hours', '7*' => 'Last Day'], 'align' => ['1' => 'Left', '2*' => 'Center']]);
});

/** @return array<string, array<string, string>> the options of every list of the action form, the chosen ones marked with "*" */
function selects(string $html): array
{
    $lists = [];
    foreach (\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('select[name^="graph_action["]') as $select) {
        $options = [];
        foreach ($select->querySelectorAll('option') as $option) {
            $options[$option->getAttribute('value') . ($option->hasAttribute('selected') ? '*' : '')] = trim((string) $option->textContent);
        }
        $lists[substr((string) $select->getAttribute('name'), strlen('graph_action['), -1)] = $options;
    }

    return $lists;
}

test('a bulk device change never reads a missing device as none', function (): void {
    $get = request('GET', '/graphing/graphs/actions/change-device?id[]=101');
    expect($get->getStatusCode())->toBe(200);
    $form = [
        '_token' => extractToken((string) $get->getContent(), 'graph_action[_token]'),
        'selection' => '101',
        'revisions' => json_encode([101 => REVISION], JSON_THROW_ON_ERROR),
    ];

    request('POST', '/graphing/graphs/actions/change-device', ['graph_action' => $form]);
    request('POST', '/graphing/graphs/actions/change-device', ['graph_action' => $form + ['host_id' => '12']]);

    // -1 is no device, which the worker refuses; 0 would be the None device.
    expect(array_map(static fn(array $call): mixed => $call[2]['host_id'], $this->applied))->toBe([-1, 12]);
});

test('legacy graph and graph items endpoints redirect and refuse post', function (): void {
    $list = request('GET', '/management/graphs/legacy?local_graph_ids=11,12');
    expect($list->getStatusCode())->toBe(302)
        ->and($list->headers->get('Location'))->toBe('/graphing/graphs?local_graph_ids=11,12');
    $searched = request('GET', '/management/graphs/legacy?local_graph_ids=11,12&rfilter=' . str_repeat('a', 51));
    expect($searched->headers->get('Location'))->toBe('/graphing/graphs?local_graph_ids=11,12');
    // The old filter script sent the search in base64; a link typed by hand may hold it plainly.
    foreach ([base64_encode('eth[0-9]'), 'eth[0-9]'] as $search) {
        $encoded = request('GET', '/management/graphs/legacy?host_id=12&rfilter=' . rawurlencode($search));
        expect($encoded->headers->get('Location'))->toBe('/graphing/graphs?' . http_build_query(['host_id' => '12', 'rfilter' => 'eth[0-9]']));
    }

    $edit = request('GET', '/management/graphs/legacy?action=graph_edit&id=101');
    expect($edit->getStatusCode())->toBe(302)
        ->and($edit->headers->get('Location'))->toBe('/graphing/graphs/101/edit');

    $itemEdit = request('GET', '/management/graphs/items/legacy?action=item_edit&local_graph_id=101&id=77');
    expect($itemEdit->getStatusCode())->toBe(302)
        ->and($itemEdit->headers->get('Location'))->toBe('/graphing/graphs/101/items/77/edit');

    expect(request('POST', '/management/graphs/legacy')->getStatusCode())->toBe(409)
        ->and(request('POST', '/management/graphs/items/legacy')->getStatusCode())->toBe(409);
});

/** @return iterable<string, array{string, ?string, array<string, string>, int}> the path, the form's name, the fields without the token and the changes it makes */
function changes(): iterable
{
    $revision = ['revision' => REVISION];
    $graph = [
        'template_spec' => '0',
        'host_id' => '12',
        'g_title' => 'Updated Graph',
        'g_height' => '150',
        'g_width' => '600',
        'g_base_value' => '1000',
        'g_image_format_id' => '1',
    ] + $revision;
    $item = [
        'host_id' => '12',
        'data_template_id' => '-1',
        'graph_type_id' => '20',
        'task_item_id' => '31',
        'color_id' => '5',
        'alpha' => 'FF',
        'consolidation_function_id' => '1',
        'cdef_id' => '0',
        'vdef_id' => '0',
        'value' => '',
        'gprint_id' => '2',
        'textalign' => '',
        'text_format' => 'Inbound',
        'line_width' => '2.50',
        'dashes' => '',
        'dash_offset' => '',
    ] + $revision;
    yield 'create' => ['/graphing/graphs/new?untemplated=1', 'graph_edit', $graph, 1];
    yield 'edit' => ['/graphing/graphs/101/edit', 'graph_edit', $graph, 1];
    // The lock is a state of the page: it redirects and writes nothing.
    yield 'lock' => ['/graphing/graphs/101/lock', null, ['locked' => '1'], 0];
    yield 'item create' => ['/graphing/graphs/101/items/new', 'graph_item_edit', $item, 1];
    yield 'item edit' => ['/graphing/graphs/101/items/77/edit', 'graph_item_edit', $item, 1];
    yield 'item move' => ['/graphing/graphs/101/items/77/move/up', null, $revision, 1];
    yield 'item remove' => ['/graphing/graphs/101/items/77/remove', null, $revision, 1];
    yield 'bulk action' => ['/graphing/graphs/actions/change-device', 'graph_action', [
        'selection' => '101',
        'revisions' => '{"101":"' . REVISION . '"}',
        'host_id' => '12',
    ], 1];
}

test('a change with a missing or wrong token is refused', function (string $path, ?string $form, array $fields, int $changes): void {
    foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
        $post = $form === null ? $fields + $token : [$form => $fields + $token];
        expect(request('POST', $path, $post)->getStatusCode())->toBe(422, $case)
            ->and(changeCount())->toBe(0, $case);
    }
    // With its token the same request succeeds, so the token alone was refused above.
    $fields['_token'] = 'csrf-token';
    expect(request('POST', $path, $form === null ? $fields : [$form => $fields])->getStatusCode())->toBe(303)
        ->and(changeCount())->toBe($changes);
})->with(changes(...));

dataset('editor refusals', function (): iterable {
    yield 'session ended' => [new AggregateTemplateAccessDenied(true), 401];
    yield 'not permitted' => [new AggregateTemplateAccessDenied(false), 403];
    yield 'permission check unavailable' => [new \RuntimeException('private database detail'), 503];
});

test('the editors own permission check stops every page and change', function (\Throwable $refusal, int $status): void {
    $this->accessFailure = $refusal;

    foreach (['/graphing/graphs', '/graphing/graphs/items/data-sources'] as $path) {
        $response = request('GET', $path);
        expect($response->getStatusCode())->toBe($status, $path)
            ->and((string) $response->getContent())->not->toInclude('private database detail', $path);
    }
    foreach (changes() as $case => [$path, $form, $fields]) {
        $fields['_token'] = 'csrf-token';
        expect(request('POST', $path, $form === null ? $fields : [$form => $fields])->getStatusCode())->toBe($status, $case);
    }
    expect(changeCount())->toBe(0);
})->with('editor refusals');

dataset('refused requests', function (): iterable {
    $graph = 'Invalid Graph request.';
    $item = 'Invalid Graph item request.';
    $filters = 'Invalid list filters.';
    yield 'list: unknown sort' => ['GET', '/graphing/graphs?sort_column=password', 400, $filters];
    yield 'list: unknown source' => ['GET', '/graphing/graphs?source=9', 400, $filters];
    yield 'list: template filter' => ['GET', '/graphing/graphs?template_id=xx_1', 400, $filters];
    yield 'list: graph ids' => ['GET', '/graphing/graphs?local_graph_ids=1,,2', 400, $filters];
    yield 'edit: unknown graph' => ['GET', '/graphing/graphs/999/edit', 404, 'Graph not found.'];
    yield 'edit: id beyond the column' => ['GET', '/graphing/graphs/9999999999/edit', 404, 'Graph not found.'];
    yield 'edit: debug switch' => ['GET', '/graphing/graphs/101/edit?debug=2', 400, $graph];
    yield 'edit: device id' => ['GET', '/graphing/graphs/new?host_id=abc', 400, $graph];
    yield 'lock: id beyond the column' => ['POST', '/graphing/graphs/9999999999/lock', 404, 'Graph not found.'];
    yield 'locked graph' => ['POST', '/graphing/graphs/101/edit?locked=1', 409, 'Unlock the Graph before editing.'];
    yield 'item: graph beyond the column' => ['GET', '/graphing/graphs/9999999999/items/77/edit', 404, 'Graph not found.'];
    yield 'item: beyond the column' => ['GET', '/graphing/graphs/101/items/9999999999/edit', 404, 'Graph item not found.'];
    yield 'item: filter' => ['GET', '/graphing/graphs/101/items/77/edit?host_id=abc', 400, $item];
    yield 'item move: beyond the column' => ['POST', '/graphing/graphs/101/items/9999999999/move/up', 404, 'Graph item not found.'];
    yield 'item sources: filter' => ['GET', '/graphing/graphs/items/data-sources?task_item_id=abc', 400, $item];
    yield 'bulk: malformed selection' => ['GET', '/graphing/graphs/actions/delete?id[]=abc', 400, 'Invalid Graph selection.'];
    yield 'bulk: tree id' => ['GET', '/graphing/graphs/actions/place-on-tree?id[]=101&tree_id=abc', 400, 'Invalid Graph selection.'];
    yield 'bulk: posted tree id' => ['POST', '/graphing/graphs/actions/place-on-tree', 422, 'Invalid Graph selection.'];
});

test('a request for something the page does not offer is refused', function (string $method, string $path, int $status, string $message): void {
    $post = str_contains($path, 'place-on-tree') ? ['graph_action' => ['selection' => '101', 'tree_id' => 'abc']] : ['_token' => 'csrf-token', 'revision' => REVISION];
    $response = request($method, $path, $method === 'POST' ? $post : []);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getContent())->toBe($message)
        ->and(changeCount())->toBe(0);
})->with('refused requests');

dataset('failed reads', function (): iterable {
    $broken = new \RuntimeException('private database detail');
    $unavailable = 'Unable to load Graphs. Reload before retrying.';
    yield 'list' => ['/graphing/graphs', $broken, 503, $unavailable];
    yield 'bulk selection' => ['/graphing/graphs/actions/delete?id[]=101', $broken, 503, $unavailable];
    yield 'bulk selection gone' => ['/graphing/graphs/actions/delete?id[]=101', new GraphNotFound('gone'), 404, 'One or more selected Graphs no longer exist.'];
    yield 'item editor' => ['/graphing/graphs/101/items/77/edit', $broken, 503, $unavailable];
    yield 'item of no graph' => ['/graphing/graphs/101/items/77/edit', new GraphNotFound('Graph not found.'), 404, 'Graph not found.'];
    yield 'item data sources' => ['/graphing/graphs/items/data-sources', $broken, 503, $unavailable];
});

test('a read that fails is reported without its detail', function (string $path, \Throwable $failure, int $status, string $message): void {
    $this->readFailure = $failure;

    $response = request('GET', $path);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getContent())->toBe($message);
})->with('failed reads');

test('bulk pages start from their own defaults', function (): void {
    foreach (['duplicate' => '<graph_title> (1)', 'convert-to-template' => '<graph_title> Template', 'create-aggregate' => 'Aggregate Traffic'] as $operation => $title) {
        $html = (string) request('GET', '/graphing/graphs/actions/' . $operation . '?id[]=101')->getContent();
        $dom = new \DOMDocument();
        expect(@$dom->loadHTML($html))->toBeTrue()
            ->and((new \DOMXPath($dom))->evaluate('string(//input[@name="graph_action[title_format]"]/@value)'))->toBe($title, $operation);
    }

    // A number is read like its text.
    $request = Request::create('/graphing/graphs/actions/place-on-tree?id[]=101');
    $request->query->set('tree_id', 2);
    expect($this->kernel->handle($request)->getStatusCode())->toBe(200)
        ->and($this->selectedTrees[3])->toBe(2);

    $request = Request::create('/graphing/graphs');
    $request->query->add(['template_id' => 4, 'host_id' => 12]);
    expect($this->kernel->handle($request)->getStatusCode())->toBe(200)
        ->and([$this->listFilters[0]['template_id'], $this->listFilters[0]['host_id']])->toBe(['4', 12]);
});

test('an item is not saved without the revision it was drawn from', function (): void {
    [$path, $form, $fields] = iterator_to_array(changes())['item edit'];

    $response = request('POST', $path, [$form => ['revision' => 'old', '_token' => 'csrf-token'] + $fields]);

    expect($response->getStatusCode())->toBe(422)
        ->and((string) $response->getContent())->toContain('Invalid Graph item request.')
        ->and(changeCount())->toBe(0);
});

test('an opacity off the offered steps is kept through a save', function (): void {
    $this->itemAlpha = '7E';
    $editor = xpath(request('GET', '/graphing/graphs/101/items/77/edit'));
    expect($editor->evaluate('string(//select[@name="graph_item_edit[alpha]"]/option[@selected]/@value)'))->toBe('7E');

    [$path, $form, $fields] = iterator_to_array(changes())['item edit'];
    $saved = request('POST', $path, [$form => ['alpha' => '7E', '_token' => 'csrf-token'] + $fields]);

    expect($saved->getStatusCode())->toBe(303)
        ->and($this->itemSaves[0][2]['alpha'])->toBe('7E');
});

test('the graph editor draws each kind of setting and saves it', function (): void {
    $this->state = [
        'editable_graph_fields' => ['title' => true, 'vertical_label' => false, 'slope_mode' => true, 'auto_scale_opts' => true, 'legend_position' => true, 'legend_direction' => true],
        'graph_values' => ['title' => 'Traffic Graph', 'slope_mode' => 'on', 'auto_scale_opts' => '2', 'legend_position' => 'north', 'legend_direction' => ''],
        'input_fields' => [
            ['id' => 3, 'name' => 'Stacked', 'column_name' => 'hard_return', 'kind' => 'checkbox', 'choices' => [], 'value' => 'on'],
            ['id' => 5, 'name' => 'Color', 'column_name' => 'color_id', 'kind' => 'choice', 'choices' => ['0' => 'None', '9' => 'Green'], 'value' => '9'],
            ['id' => 4, 'name' => 'Legend', 'column_name' => 'text_format', 'kind' => 'text', 'choices' => [], 'value' => 'Inbound'],
        ],
    ];

    $editor = xpath(request('GET', '/graphing/graphs/101/edit'));
    expect($editor->query('//*[@name="graph_edit[g_vertical_label]"]')->length)->toBe(0)
        ->and($editor->query('//input[@type="checkbox" and @name="graph_edit[g_slope_mode]" and @checked]')->length)->toBe(1)
        ->and($editor->query('//input[@type="checkbox" and @name="graph_edit[inp_3]" and @checked]')->length)->toBe(1)
        ->and($editor->evaluate('string(//select[@name="graph_edit[inp_5]"]/option[@selected]/@value)'))->toBe('9')
        ->and($editor->evaluate('string(//input[@name="graph_edit[inp_4]"]/@value)'))->toBe('Inbound');
    foreach (['g_auto_scale_opts' => '2', 'g_legend_position' => 'north', 'g_legend_direction' => ''] as $select => $selected) {
        expect($editor->query('//select[@name="graph_edit[' . $select . ']"]/option[@selected and @value="' . $selected . '"]')->length)->toBe(1, $select);
    }

    $saved = request('POST', '/graphing/graphs/101/edit', ['graph_edit' => [
        'template_spec' => '0',
        'host_id' => '12',
        'g_title' => 'Updated Graph',
        'g_auto_scale_opts' => '4',
        'g_legend_position' => 'east',
        'g_legend_direction' => 'topdown',
        'inp_4' => 'Outbound',
        'inp_5' => '0',
        'revision' => REVISION,
        '_token' => 'csrf-token',
    ]]);

    expect($saved->getStatusCode())->toBe(303, (string) $saved->getContent());
    $edit = $this->saves[0][1];
    expect($edit->graphFields)->toBe(['title' => 'Updated Graph', 'slope_mode' => '', 'auto_scale_opts' => '4', 'legend_position' => 'east', 'legend_direction' => 'topdown'])
        ->and($edit->inputValues)->toBe([3 => '', 5 => '0', 4 => 'Outbound']);
});

test('choosing another template in the editor saves that template', function (): void {
    $fields = iterator_to_array(changes())['edit'][2];

    $saved = request('POST', '/graphing/graphs/101/edit', ['graph_edit' => ['template_spec' => '4', '_token' => 'csrf-token'] + $fields]);

    expect($saved->getStatusCode())->toBe(303, (string) $saved->getContent())
        ->and($this->saves[0][1]->templateSpec)->toBe('4');
});

dataset('confirmed actions', function (): iterable {
    yield 'delete' => ['delete', ['delete_type' => '2'], ['delete_type' => 2]];
    yield 'change template' => ['change-template', ['template_spec' => '4'], ['template_spec' => '4']];
    yield 'place on tree' => ['place-on-tree', ['tree_id' => '2', 'tree_item_id' => '21'], ['tree_id' => 2, 'tree_item_id' => 21]];
    yield 'aggregate from template' => ['create-aggregate-from-template', ['title_format' => 'All uplinks', 'aggregate_template_id' => '3'], ['title_format' => 'All uplinks', 'aggregate_template_id' => 3]];
    yield 'place on report' => ['place-on-report', ['report_id' => '1', 'timespan' => '7', 'align' => '2'], ['report_id' => 1, 'timespan' => 7, 'align' => 2]];
});

test('a bulk action sends the chosen values', function (string $operation, array $fields, array $options): void {
    $response = request('POST', '/graphing/graphs/actions/' . $operation, ['graph_action' => $fields + [
        '_token' => 'csrf-token',
        'selection' => '101',
        'revisions' => '{"101":"' . REVISION . '"}',
    ]]);

    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($this->applied[0][0])->toBe($operation)
        ->and(array_intersect_key($this->applied[0][2], $options))->toBe($options);
})->with('confirmed actions');

function xpath(Response $response): \DOMXPath
{
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) $response->getContent()))->toBeTrue();

    return new \DOMXPath($dom);
}

function changeCount(): int
{
    return count(test()->saves) + count(test()->itemSaves) + count(test()->applied) + count(test()->rowChanges);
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
