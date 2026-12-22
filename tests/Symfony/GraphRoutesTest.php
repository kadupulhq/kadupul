<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\GraphEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphConflict;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class GraphRoutesTest extends TestCase
{
    private const string REVISION = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $untemplatedStep = false;
    private int $stepHost = 0;
    private bool $conflict = false;
    private int $templateId = 0;
    /** What the worker answers for a graph nobody locked or unlocked. */
    private bool $opensLocked = false;
    /** @var list<string> */
    private array $rowChanges = [];
    /** @var list<array{int, GraphEdit, string}> */
    private array $saves = [];
    /** @var list<array{int, int, array<string, mixed>, string}> */
    private array $itemSaves = [];
    /** @var list<array{string, array<int, string>, array<string, mixed>}> */
    private array $applied = [];

    protected function setUp(): void
    {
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
            $this->actor === null => throw new AggregateTemplateAccessDenied(true),
            $this->denied => throw new AggregateTemplateAccessDenied(false),
            default => $this->actor,
        });
        $container->set(AggregateTemplateEditorAccess::class, $access);

        $gateway = $this->createMock(GraphEditorGateway::class);
        $gateway->method('list')->willReturn([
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
        ]);
        $gateway->method('find')->willReturnCallback(function (int $actorId, int $id, int $hostId, bool $untemplated, ?bool $locked, bool $debug): array {
            if ($id === 999) {
                throw new GraphNotFound('Graph not found.');
            }

            return [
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
                'revision' => self::REVISION,
            ];
        });
        $gateway->method('save')->willReturnCallback(function (int $actorId, int $id, GraphEdit $edit, string $revision): array {
            if ($this->conflict) {
                throw new GraphConflict('Stale.');
            }
            $this->saves[] = [$id, $edit, $revision];

            return ['id' => $id === 0 ? 102 : $id, 'changed' => true, 'untemplated_step' => $this->untemplatedStep, 'host_id' => $this->untemplatedStep ? $this->stepHost : $edit->hostId];
        });
        $gateway->method('findItem')->willReturn([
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
            'values' => ['task_item_id' => '31', 'graph_type_id' => '20', 'color_id' => '5', 'alpha' => 'FF', 'consolidation_function_id' => '1', 'gprint_id' => '2', 'line_width' => '2.50', 'text_format' => 'Inbound'],
            'revision' => self::REVISION,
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
        $gateway->method('itemDataSources')->willReturn([
            ['id' => 0, 'label' => 'None'],
            ['id' => 31, 'label' => 'Core <x> (traffic_in)'],
        ]);
        $gateway->method('select')->willReturn([
            'items' => [['id' => 101, 'title' => 'Traffic <script>', 'revision' => self::REVISION]],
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
        ]);
        $gateway->method('apply')->willReturnCallback(function (int $actorId, string $operation, array $revisions, array $options): array {
            $this->applied[] = [$operation, $revisions, $options];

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
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testGraphListEditorAndItemEditorRenderAndSave(): void
    {
        $list = $this->request('GET', '/graphing/graphs?template_id=cg_4');
        self::assertSame(200, $list->getStatusCode());
        self::assertStringContainsString('Traffic &lt;script&gt;', (string) $list->getContent());

        $edit = $this->request('GET', '/graphing/graphs/101/edit?debug=1');
        self::assertSame(200, $edit->getStatusCode());
        $editHtml = (string) $edit->getContent();
        self::assertStringContainsString('rrdtool graph -', $editHtml);
        $token = $this->extractToken($editHtml, 'graph_edit[_token]');

        $save = $this->request('POST', '/graphing/graphs/101/edit', [
            'graph_edit' => [
                '_token' => $token,
                'template_spec' => '0',
                'host_id' => '12',
                'g_title' => 'Updated Graph',
                'g_height' => '150',
                'g_width' => '600',
                'g_base_value' => '1000',
                'g_image_format_id' => '1',
                'revision' => self::REVISION,
            ],
        ]);
        self::assertSame(303, $save->getStatusCode());
        self::assertCount(1, $this->saves);

        $itemGet = $this->request('GET', '/graphing/graphs/101/items/77/edit');
        self::assertSame(200, $itemGet->getStatusCode());
        $itemToken = $this->extractToken((string) $itemGet->getContent(), 'graph_item_edit[_token]');
        $itemSave = $this->request('POST', '/graphing/graphs/101/items/77/edit', [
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
                'revision' => self::REVISION,
            ],
        ]);
        self::assertSame(303, $itemSave->getStatusCode());
        self::assertCount(1, $this->itemSaves);

        // Oversized dashes (> 20 chars) returns 422 before reaching the worker.
        $badDashes = $this->request('POST', '/graphing/graphs/101/items/77/edit', [
            'graph_item_edit' => [
                '_token' => $this->extractToken((string) $this->request('GET', '/graphing/graphs/101/items/77/edit')->getContent(), 'graph_item_edit[_token]'),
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
                'revision' => self::REVISION,
            ],
        ]);
        self::assertSame(422, $badDashes->getStatusCode());
        self::assertCount(1, $this->itemSaves);

        $ajax = $this->request('GET', '/graphing/graphs/items/data-sources?host_id=12&data_template_id=-1&task_item_id=31');
        self::assertSame(200, $ajax->getStatusCode());
        self::assertStringContainsString('Core &lt;x&gt; (traffic_in)', (string) $ajax->getContent());
    }

    public function testASaveThatOnlyChoseTheTemplateGoesOnToTheSecondStep(): void
    {
        $token = $this->extractToken((string) $this->request('GET', '/graphing/graphs/101/edit')->getContent(), 'graph_edit[_token]');
        $submitted = [
            '_token' => $token,
            'host_id' => '12',
            'template_spec' => '0',
            'g_title' => 'Updated Graph',
            'g_height' => '150',
            'g_width' => '600',
            'g_base_value' => '1000',
            'g_image_format_id' => '1',
            'revision' => self::REVISION,
        ];
        $this->untemplatedStep = true;
        foreach ([12 => '/graphing/graphs/new?host_id=12&untemplated=1', 0 => '/graphing/graphs/new?untemplated=1'] as $host => $location) {
            $this->stepHost = $host;
            $response = $this->request('POST', '/graphing/graphs/101/edit', ['graph_edit' => $submitted]);
            self::assertSame(303, $response->getStatusCode());
            self::assertSame($location, $response->headers->get('Location'));
        }

        // An existing record is not saved without the revision the form was drawn from.
        $unrevised = $this->request('POST', '/graphing/graphs/101/edit', ['graph_edit' => ['revision' => ''] + $submitted]);
        self::assertSame(422, $unrevised->getStatusCode());
        self::assertStringContainsString('Invalid Graph request.', (string) $unrevised->getContent());
        self::assertCount(2, $this->saves);
    }

    public function testAGraphOpensAsTheInstallationSaysAndStaysAsTheUserLeftIt(): void
    {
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
            'revision' => self::REVISION,
        ];
        $locked = (string) $this->request('GET', '/graphing/graphs/101/edit')->getContent();
        self::assertStringContainsString('Unlock Graph', $locked);
        $submitted['_token'] = $this->extractToken($locked, 'graph_edit[_token]');
        self::assertSame(409, $this->request('POST', '/graphing/graphs/101/edit', ['graph_edit' => $submitted])->getStatusCode());
        self::assertSame([], $this->saves);

        $unlock = $this->request('POST', '/graphing/graphs/101/lock', ['_token' => $this->extractToken($locked, '_token'), 'locked' => '0']);
        self::assertSame('/graphing/graphs/101/edit?locked=0', $unlock->headers->get('Location'));
        $unlocked = (string) $this->request('GET', '/graphing/graphs/101/edit?locked=0')->getContent();
        self::assertStringContainsString('Lock Graph', $unlocked);
        // The form and the debug link keep the graph unlocked, and so does the page that a save goes to.
        self::assertStringContainsString('action="/graphing/graphs/101/edit?locked=0"', $unlocked);
        self::assertStringContainsString('href="/graphing/graphs/101/edit?debug=1&amp;locked=0"', $unlocked);
        $save = $this->request('POST', '/graphing/graphs/101/edit?locked=0', ['graph_edit' => $submitted]);
        self::assertSame([303, '/graphing/graphs/101/edit?saved=1&locked=0'], [$save->getStatusCode(), $save->headers->get('Location')]);
        self::assertCount(1, $this->saves);

        // Where graphs open unlocked, a user can still lock one.
        $this->opensLocked = false;
        self::assertSame(303, $this->request('POST', '/graphing/graphs/101/edit', ['graph_edit' => $submitted])->getStatusCode());
        $lock = $this->request('POST', '/graphing/graphs/101/lock', ['_token' => $this->extractToken($locked, '_token'), 'locked' => '1']);
        self::assertSame('/graphing/graphs/101/edit?locked=1', $lock->headers->get('Location'));
        self::assertSame(409, $this->request('POST', '/graphing/graphs/101/edit?locked=1', ['graph_edit' => $submitted])->getStatusCode());
        self::assertSame(400, $this->request('GET', '/graphing/graphs/101/edit?locked=2')->getStatusCode());

        // Old addresses keep their meaning.
        foreach (['lock' => '?locked=1', 'unlock' => '?locked=0', 'graph_edit' => ''] as $action => $query) {
            self::assertSame('/graphing/graphs/101/edit' . $query, $this->request('GET', "/management/graphs/legacy?action=$action&id=101")->headers->get('Location'));
        }
    }

    public function testBulkAggregateCreationRedirectsToAggregateGraphEditor(): void
    {
        $get = $this->request('GET', '/graphing/graphs/actions/create-aggregate?id[]=101');
        self::assertSame(200, $get->getStatusCode());
        $token = $this->extractToken((string) $get->getContent(), 'graph_action[_token]');
        // The settings are those the installation knows, with the ones the old page preselected.
        self::assertSame([
            'aggregate_graph_type' => ['0' => 'Keep Graph Types', '50' => 'Keep Type and STACK', '8*' => 'Convert to AREA/STACK Graph'],
            'aggregate_total' => ['1*' => 'No Totals', '2' => 'Print All Legend Items'],
            'aggregate_total_type' => ['1*' => 'Total Similar Data Sources', '2' => 'Total All Data Sources'],
            'aggregate_order_type' => ['1*' => 'No Reordering', '3' => 'Graph, Data Source'],
        ], self::selects((string) $get->getContent()));

        $post = $this->request('POST', '/graphing/graphs/actions/create-aggregate', [
            'graph_action' => [
                '_token' => $token,
                'selection' => '101',
                'revisions' => json_encode([101 => self::REVISION], JSON_THROW_ON_ERROR),
                'title_format' => 'Combined Traffic',
                'gprint_prefix' => '|host_description|',
                'aggregate_graph_type' => '8',
                'aggregate_total' => '2',
                'aggregate_total_type' => '1',
                'aggregate_total_prefix' => 'Total',
                'aggregate_order_type' => '3',
            ],
        ]);
        self::assertSame(303, $post->getStatusCode());
        self::assertSame('/graphing/aggregates/300/edit', $post->headers->get('Location'));
        $options = $this->applied[0][2];
        self::assertSame([8, 2, 1, 3], [$options['aggregate_graph_type'], $options['aggregate_total'], $options['aggregate_total_type'], $options['aggregate_order_type']]);
    }

    public function testAReportIsOfferedTheTimespanOfTheUserAndACentredGraph(): void
    {
        $page = $this->request('GET', '/graphing/graphs/actions/place-on-report?id[]=101');
        self::assertSame(200, $page->getStatusCode());
        self::assertSame(['report_id' => ['1' => 'Weekly Report'], 'timespan' => ['5' => 'Last 6 Hours', '7*' => 'Last Day'], 'align' => ['1' => 'Left', '2*' => 'Center']], self::selects((string) $page->getContent()));
    }

    /** @return array<string, array<string, string>> the options of every list of the action form, the chosen ones marked with "*" */
    private static function selects(string $html): array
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

    public function testABulkDeviceChangeNeverReadsAMissingDeviceAsNone(): void
    {
        $get = $this->request('GET', '/graphing/graphs/actions/change-device?id[]=101');
        self::assertSame(200, $get->getStatusCode());
        $form = [
            '_token' => $this->extractToken((string) $get->getContent(), 'graph_action[_token]'),
            'selection' => '101',
            'revisions' => json_encode([101 => self::REVISION], JSON_THROW_ON_ERROR),
        ];

        $this->request('POST', '/graphing/graphs/actions/change-device', ['graph_action' => $form]);
        $this->request('POST', '/graphing/graphs/actions/change-device', ['graph_action' => $form + ['host_id' => '12']]);

        // -1 is no device, which the worker refuses; 0 would be the None device.
        self::assertSame([-1, 12], array_map(static fn(array $call): mixed => $call[2]['host_id'], $this->applied));
    }

    public function testLegacyGraphAndGraphItemsEndpointsRedirectAndRefusePost(): void
    {
        $list = $this->request('GET', '/management/graphs/legacy?local_graph_ids=11,12');
        self::assertSame(302, $list->getStatusCode());
        self::assertSame('/graphing/graphs?local_graph_ids=11,12', $list->headers->get('Location'));

        $edit = $this->request('GET', '/management/graphs/legacy?action=graph_edit&id=101');
        self::assertSame(302, $edit->getStatusCode());
        self::assertSame('/graphing/graphs/101/edit', $edit->headers->get('Location'));

        $itemEdit = $this->request('GET', '/management/graphs/items/legacy?action=item_edit&local_graph_id=101&id=77');
        self::assertSame(302, $itemEdit->getStatusCode());
        self::assertSame('/graphing/graphs/101/items/77/edit', $itemEdit->headers->get('Location'));

        self::assertSame(409, $this->request('POST', '/management/graphs/legacy')->getStatusCode());
        self::assertSame(409, $this->request('POST', '/management/graphs/items/legacy')->getStatusCode());
    }

    /** @return iterable<string, array{string, ?string, array<string, string>, int}> the path, the form's name, the fields without the token and the changes it makes */
    public static function changes(): iterable
    {
        $revision = ['revision' => self::REVISION];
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
            'revisions' => '{"101":"' . self::REVISION . '"}',
            'host_id' => '12',
        ], 1];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('changes')]
    public function testAChangeWithAMissingOrWrongTokenIsRefused(string $path, ?string $form, array $fields, int $changes): void
    {
        foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
            $post = $form === null ? $fields + $token : [$form => $fields + $token];
            self::assertSame(422, $this->request('POST', $path, $post)->getStatusCode(), $case);
            self::assertSame(0, $this->changeCount(), $case);
        }
        // With its token the same request succeeds, so the token alone was refused above.
        $fields['_token'] = 'csrf-token';
        self::assertSame(303, $this->request('POST', $path, $form === null ? $fields : [$form => $fields])->getStatusCode());
        self::assertSame($changes, $this->changeCount());
    }

    private function changeCount(): int
    {
        return count($this->saves) + count($this->itemSaves) + count($this->applied) + count($this->rowChanges);
    }

    /** @param array<string, mixed> $post */
    private function request(string $method, string $uri, array $post = []): Response
    {
        $server = ['HTTP_HOST' => 'localhost'];
        if ($method === 'POST') {
            $server['HTTP_ORIGIN'] = 'http://localhost';
        }

        return $this->kernel->handle(Request::create($uri, $method, $post, [], [], $server));
    }

    private function extractToken(string $html, string $fieldName): string
    {
        $quoted = preg_quote($fieldName, '/');
        self::assertMatchesRegularExpression('/name="' . $quoted . '"[^>]*\svalue="([^"]+)"/', $html);
        preg_match('/name="' . $quoted . '"[^>]*\svalue="([^"]+)"/', $html, $m);

        return $m[1];
    }
}
