<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class DataSourceRoutesTest extends TestCase
{
    private const string REVISION = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $untemplatedStep = false;
    private int $stepHost = 0;
    private bool $conflict = false;
    private bool $expired = false;
    private bool $broken = false;
    /** Thrown by the gateway's list and selection reads. */
    private ?\Throwable $readFailure = null;
    /** Thrown by the gateway's row and bulk changes. */
    private ?\Throwable $writeFailure = null;
    /** @var array<string, mixed> replaces parts of the editor's state */
    private array $state = [];
    /** @var list<string> */
    private array $rowChanges = [];
    private ?DataSourceRejected $refusal = null;
    /** @var list<array{int, DataSourceEdit, string}> */
    private array $saves = [];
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
                'revision' => self::REVISION,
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
            'items' => [['id' => 21, 'name' => 'Core Traffic <script>', 'revision' => self::REVISION]],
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
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testListEscapesNamesAndRejectsInvalidRegexFilter(): void
    {
        $response = $this->request('GET', '/graphing/data-sources');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Core Traffic &lt;script&gt;', (string) $response->getContent());

        // The worker refuses the first; the page refuses the others without asking it.
        foreach (['[unterminated', str_repeat('a', 51), 'a;b'] as $filter) {
            $refused = $this->request('GET', '/graphing/data-sources?rfilter=' . rawurlencode($filter));
            self::assertSame([400, 'Invalid list filters.'], [$refused->getStatusCode(), $refused->getContent()], $filter);
        }
    }

    public function testEditMasksStoredSecretsAndPreservesThemWhenBlank(): void
    {
        foreach (['1' => 'Record Updated', 'unchanged' => 'No changes were necessary.'] as $saved => $message) {
            self::assertStringContainsString('<p><output>' . $message . '</output></p>', (string) $this->request('GET', '/graphing/data-sources/21/edit?saved=' . $saved)->getContent());
        }

        $get = $this->request('GET', '/graphing/data-sources/21/edit?debug=1');
        self::assertSame(200, $get->getStatusCode());
        $html = (string) $get->getContent();
        self::assertStringNotContainsString('TOPSECRET', $html);
        self::assertStringContainsString('rrdtool create /rra/core_21.rrd', $html);
        $token = $this->extractToken($html, 'data_source_edit[_token]');

        $post = $this->request('POST', '/graphing/data-sources/21/edit?view_rrd=31', [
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
                'revision' => self::REVISION,
            ],
        ]);
        self::assertSame(303, $post->getStatusCode());
        self::assertCount(1, $this->saves);
        self::assertSame(['submitted' => false, 'value' => ''], $this->saves[0][1]->customValues[9]);

        // Schema width and range enforcement returns 422 before hitting the worker.
        $oversized = $this->request('POST', '/graphing/data-sources/21/edit?view_rrd=31', [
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
                'revision' => self::REVISION,
            ],
        ]);
        self::assertSame(422, $oversized->getStatusCode());
        self::assertCount(1, $this->saves);
    }

    public function testRefusalAboutAFieldTheFormDoesNotOfferIsDrawnOnTheForm(): void
    {
        $token = $this->extractToken((string) $this->request('GET', '/graphing/data-sources/21/edit')->getContent(), 'data_source_edit[_token]');
        $this->refusal = new DataSourceRejected('Enter a Data Source name.', 'not_offered');
        $response = $this->request('POST', '/graphing/data-sources/21/edit', ['data_source_edit' => [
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
            'revision' => self::REVISION,
        ]]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Enter a Data Source name.', (string) $response->getContent());
    }

    public function testASaveThatOnlyChoseTheTemplateGoesOnToTheSecondStep(): void
    {
        $token = $this->extractToken((string) $this->request('GET', '/graphing/data-sources/21/edit')->getContent(), 'data_source_edit[_token]');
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
            'revision' => self::REVISION,
        ];
        $this->untemplatedStep = true;
        foreach ([12 => '/graphing/data-sources/new?host_id=12&untemplated=1', 0 => '/graphing/data-sources/new?untemplated=1'] as $host => $location) {
            $this->stepHost = $host;
            $response = $this->request('POST', '/graphing/data-sources/21/edit', ['data_source_edit' => $submitted]);
            self::assertSame(303, $response->getStatusCode());
            self::assertSame($location, $response->headers->get('Location'));
        }

        // An existing record is not saved without the revision the form was drawn from.
        $unrevised = $this->request('POST', '/graphing/data-sources/21/edit', ['data_source_edit' => ['revision' => ''] + $submitted]);
        self::assertSame(422, $unrevised->getStatusCode());
        self::assertStringContainsString('Invalid Data Source request.', (string) $unrevised->getContent());
        self::assertCount(2, $this->saves);
    }

    public function testBulkDeleteRendersDependentGraphsAndAppliesCsrfProtectedSubmission(): void
    {
        $get = $this->request('GET', '/graphing/data-sources/actions/delete?id[]=21');
        self::assertSame(200, $get->getStatusCode());
        $html = (string) $get->getContent();
        self::assertStringContainsString('Core Graph &lt;img src=x&gt;', $html);
        $token = $this->extractToken($html, 'data_source_action[_token]');

        $post = $this->request('POST', '/graphing/data-sources/actions/delete', [
            'data_source_action' => [
                '_token' => $token,
                'selection' => '21',
                'revisions' => json_encode([21 => self::REVISION], JSON_THROW_ON_ERROR),
                'delete_type' => '2',
            ],
        ]);
        self::assertSame(303, $post->getStatusCode());
        self::assertCount(1, $this->applied);
        self::assertSame('delete', $this->applied[0][0]);
        self::assertSame(2, $this->applied[0][2]['delete_type']);
    }

    public function testLegacyEndpointRedirectsGetAndRefusesPostWith409(): void
    {
        $list = $this->request('GET', '/management/data-sources/legacy?host_id=12');
        self::assertSame(302, $list->getStatusCode());
        self::assertSame('/graphing/data-sources?host_id=12', $list->headers->get('Location'));
        $searched = $this->request('GET', '/management/data-sources/legacy?host_id=12&rfilter=' . str_repeat('a', 51));
        self::assertSame('/graphing/data-sources?host_id=12', $searched->headers->get('Location'));
        // The old filter script sent the search in base64, which may be longer than the search itself.
        foreach (['eth[0-9]', str_repeat('é', 25)] as $search) {
            $encoded = $this->request('GET', '/management/data-sources/legacy?host_id=12&rfilter=' . rawurlencode(base64_encode($search)));
            self::assertSame('/graphing/data-sources?' . http_build_query(['host_id' => '12', 'rfilter' => $search]), $encoded->headers->get('Location'));
        }

        $edit = $this->request('GET', '/management/data-sources/legacy?action=ds_edit&id=21&debug=1');
        self::assertSame(302, $edit->getStatusCode());
        self::assertSame('/graphing/data-sources/21/edit?debug=1', $edit->headers->get('Location'));

        $create = $this->request('GET', '/management/data-sources/legacy?action=ds_edit&host_id=12&new=1');
        self::assertSame(302, $create->getStatusCode());
        self::assertSame('/graphing/data-sources/new?host_id=12&untemplated=1', $create->headers->get('Location'));

        self::assertSame(409, $this->request('POST', '/management/data-sources/legacy')->getStatusCode());

        $this->denied = true;
        self::assertSame(403, $this->request('GET', '/graphing/data-sources')->getStatusCode());
    }

    /** @return iterable<string, array{string, ?string, array<string, string>}> the path, the form's name and the fields without the token */
    public static function changes(): iterable
    {
        $revision = ['revision' => self::REVISION];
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
        yield 'edit' => ['/graphing/data-sources/21/edit', 'data_source_edit', self::editFields()];
        yield 'RRD item add' => ['/graphing/data-sources/21/rrd/add', null, $revision];
        yield 'RRD item remove' => ['/graphing/data-sources/21/rrd/31/remove', null, $revision];
        yield 'toggle' => ['/graphing/data-sources/21/toggle', null, $revision + ['enable' => '0']];
        yield 'bulk action' => ['/graphing/data-sources/actions/delete', 'data_source_action', [
            'selection' => '21',
            'revisions' => '{"21":"' . self::REVISION . '"}',
            'delete_type' => '2',
        ]];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('changes')]
    public function testAChangeWithAMissingOrWrongTokenIsRefused(string $path, ?string $form, array $fields): void
    {
        foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
            $post = $form === null ? $fields + $token : [$form => $fields + $token];
            self::assertSame(422, $this->request('POST', $path, $post)->getStatusCode(), $case);
            self::assertSame(0, $this->changeCount(), $case);
        }
        // With its token the same request is a change, so the token alone was refused above.
        $fields['_token'] = 'csrf-token';
        self::assertSame(303, $this->request('POST', $path, $form === null ? $fields : [$form => $fields])->getStatusCode());
        self::assertSame(1, $this->changeCount());
    }

    public function testASignInTheAccessCheckNoLongerAcceptsAnswers401(): void
    {
        $this->expired = true;
        $pages = ['/graphing/data-sources', '/graphing/data-sources/21/edit', '/graphing/data-sources/actions/delete?id[]=21'];
        foreach ($pages as $path) {
            $response = $this->request('GET', $path);
            self::assertSame(401, $response->getStatusCode(), $path);
            self::assertSame('Access denied.', $response->getContent(), $path);
        }
        foreach (['21/rrd/add', '21/rrd/31/remove', '21/toggle'] as $path) {
            $response = $this->request('POST', '/graphing/data-sources/' . $path, ['_token' => 'csrf-token', 'revision' => self::REVISION, 'enable' => '0']);
            self::assertSame(401, $response->getStatusCode(), $path);
        }
        self::assertSame(0, $this->changeCount());
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function refusedRequests(): iterable
    {
        $missing = 'Data Source not found.';
        yield 'edit: unknown record' => ['GET', '/graphing/data-sources/999/edit', 404, $missing];
        yield 'edit: id beyond the column' => ['GET', '/graphing/data-sources/4294967296/edit', 404, $missing];
        yield 'edit: debug switch' => ['GET', '/graphing/data-sources/21/edit?debug=2', 400, 'Invalid Data Source request.'];
        yield 'edit: device id' => ['GET', '/graphing/data-sources/new?host_id=abc', 400, 'Invalid Data Source request.'];
        yield 'add item: id beyond the column' => ['POST', '/graphing/data-sources/4294967296/rrd/add', 404, $missing];
        yield 'remove item: item id beyond the column' => ['POST', '/graphing/data-sources/21/rrd/9999999999/remove', 404, $missing];
        yield 'toggle: id beyond the column' => ['POST', '/graphing/data-sources/4294967296/toggle', 404, $missing];
        yield 'bulk: malformed selection' => ['GET', '/graphing/data-sources/actions/delete?id[]=abc', 400, 'Invalid Data Source selection.'];
    }

    #[DataProvider('refusedRequests')]
    public function testARequestForSomethingThePageDoesNotOfferIsRefused(string $method, string $path, int $status, string $message): void
    {
        $response = $this->request($method, $path, $method === 'POST' ? ['_token' => 'csrf-token', 'revision' => self::REVISION, 'enable' => '0'] : []);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($message, $response->getContent());
        self::assertSame(0, $this->changeCount());
    }

    public function testAnEmptyBulkSelectionReturnsToTheList(): void
    {
        $response = $this->request('GET', '/graphing/data-sources/actions/delete');

        self::assertSame('/graphing/data-sources', $response->headers->get('Location'));
    }

    /** @return iterable<string, array{string, \Throwable, int, string}> */
    public static function failedReads(): iterable
    {
        $broken = new \RuntimeException('private database detail');
        yield 'list' => ['/graphing/data-sources', $broken, 503, 'Unable to load Data Sources. Reload before retrying.'];
        yield 'bulk selection' => ['/graphing/data-sources/actions/delete?id[]=21', $broken, 503, 'Unable to load Data Sources. Reload before retrying.'];
        yield 'bulk selection gone' => ['/graphing/data-sources/actions/delete?id[]=21', new DataSourceNotFound('gone'), 404, 'One or more selected Data Sources no longer exist.'];
    }

    #[DataProvider('failedReads')]
    public function testAReadThatFailsIsReportedWithoutItsDetail(string $path, \Throwable $failure, int $status, string $message): void
    {
        $this->readFailure = $failure;

        $response = $this->request('GET', $path);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($message, $response->getContent());
    }

    public function testAnUncertainSaveAnswers502(): void
    {
        $this->broken = true;
        $response = $this->request('POST', '/graphing/data-sources/21/edit', ['data_source_edit' => self::editFields() + ['_token' => 'csrf-token']]);

        self::assertSame(502, $response->getStatusCode());
        self::assertStringContainsString('Save outcome is uncertain. Reload before retrying.', (string) $response->getContent());
    }

    public function testAFieldTheFormDoesNotOfferIsRefused(): void
    {
        $extra = ['_token' => 'csrf-token', 'surprise' => '1'];
        foreach ([
            '/graphing/data-sources/21/edit' => ['data_source_edit' => self::editFields() + $extra],
            '/graphing/data-sources/actions/delete' => ['data_source_action' => ['selection' => '21', 'revisions' => '{"21":"' . self::REVISION . '"}', 'delete_type' => '2'] + $extra],
        ] as $path => $post) {
            $response = $this->request('POST', $path, $post);
            self::assertSame(422, $response->getStatusCode(), $path);
            self::assertStringContainsString('Unexpected fields were submitted.', (string) $response->getContent(), $path);
        }
        self::assertSame(0, $this->changeCount());
    }

    public function testABulkSubmissionWithoutARevisionForEachSelectedRowSaysSo(): void
    {
        $response = $this->request('POST', '/graphing/data-sources/actions/delete', ['data_source_action' => [
            '_token' => 'csrf-token',
            'selection' => '21',
            'revisions' => '{}',
            'delete_type' => '2',
        ]]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Invalid Data Source selection.', (string) $response->getContent());
        self::assertSame(0, $this->changeCount());
    }

    public function testTheEditorOffersOnlyTheFieldsThatCanChangeAndSavesWhatTheyHold(): void
    {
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

        $editor = $this->xpath($this->request('GET', '/graphing/data-sources/21/edit'));
        foreach (['ds_name' => 1, 'ds_data_source_path' => 0, 'rrd_31_data_source_name' => 0, 'rrd_31_data_input_field_id' => 1, 'custom_8' => 1, 'custom_9' => 0] as $field => $controls) {
            self::assertSame($controls, $editor->query('//*[@name="data_source_edit[' . $field . ']"]')->length, $field);
        }
        self::assertSame('public', $editor->evaluate('string(//input[@name="data_source_edit[custom_8]"]/@value)'));

        $saved = $this->request('POST', '/graphing/data-sources/21/edit', ['data_source_edit' => [
            'data_template_id' => '0',
            'host_id' => '12',
            'ds_name' => 'Core Traffic',
            'rrd_31_data_input_field_id' => '5',
            'custom_8' => 'private',
            'revision' => self::REVISION,
            '_token' => 'csrf-token',
        ]]);
        self::assertSame(303, $saved->getStatusCode(), (string) $saved->getContent());
        $edit = $this->saves[0][1];
        self::assertSame('5', (string) $edit->rrdFields[31]['data_input_field_id']);
        self::assertSame(['submitted' => true, 'value' => 'private'], $edit->customValues[8]);
        self::assertArrayNotHasKey(9, $edit->customValues);
    }

    public function testABulkDeviceChangeSendsTheChosenDevice(): void
    {
        $page = $this->xpath($this->request('GET', '/graphing/data-sources/actions/change-device?id[]=21'));
        self::assertSame(2, $page->query('//select[@name="data_source_action[host_id]"]/option')->length);

        $response = $this->confirm('change-device', ['host_id' => '12']);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(12, $this->applied[0][2]['host_id']);
    }

    /** @return iterable<string, array{string, \Throwable, int, string}> */
    public static function failedWrites(): iterable
    {
        $gone = new DataSourceNotFound('gone');
        yield 'add item: session ended' => ['add', new DataSourceAccessDenied(true), 401, 'Access denied.'];
        yield 'add item: gone' => ['add', $gone, 404, 'Data Source not found.'];
        yield 'add item: stale' => ['add', new DataSourceConflict('Stale.'), 409, 'The Data Source changed since you opened this page. Reload before retrying.'];
        yield 'bulk: not permitted' => ['bulk', new DataSourceAccessDenied(false), 403, 'Access denied.'];
        yield 'bulk: gone' => ['bulk', $gone, 404, 'One or more selected Data Sources no longer exist.'];
    }

    #[DataProvider('failedWrites')]
    public function testAChangeThatCannotBeMadeSaysWhy(string $change, \Throwable $failure, int $status, string $message): void
    {
        $this->writeFailure = $failure;

        $response = $change === 'add'
            ? $this->request('POST', '/graphing/data-sources/21/rrd/add', ['_token' => 'csrf-token', 'revision' => self::REVISION])
            : $this->confirm('delete', ['delete_type' => '2']);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($message, $response->getContent());
        self::assertSame(0, $this->changeCount());
    }

    public function testMoreRowsThanOneActionTakesAreRefused(): void
    {
        $response = $this->request('GET', '/graphing/data-sources/actions/delete?' . http_build_query(['id' => range(1, DataSourceEdit::MAX_BATCH + 1)]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Select up to ' . DataSourceEdit::MAX_BATCH . ' rows at a time.', $response->getContent());
    }

    public function testALegacyActionThatIsNotTextIsRefused(): void
    {
        $response = $this->request('GET', '/management/data-sources/legacy?action[]=ds_edit');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Invalid Data Source link.', $response->getContent());
    }

    /** @param array<string, string> $fields */
    private function confirm(string $operation, array $fields): Response
    {
        return $this->request('POST', '/graphing/data-sources/actions/' . $operation, ['data_source_action' => $fields + [
            '_token' => 'csrf-token',
            'selection' => '21',
            'revisions' => '{"21":"' . self::REVISION . '"}',
        ]]);
    }

    private function xpath(Response $response): \DOMXPath
    {
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $response->getContent()));

        return new \DOMXPath($dom);
    }

    private function changeCount(): int
    {
        return count($this->saves) + count($this->applied) + count($this->rowChanges);
    }

    /** @return array<string, string> the fields of the editor of Data Source 21, without the token */
    private static function editFields(): array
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
            'revision' => self::REVISION,
        ];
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
