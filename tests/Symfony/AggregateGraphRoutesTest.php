<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\AggregateGraphEditorGateway;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateGraphEdit;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class AggregateGraphRoutesTest extends TestCase
{
    private const string REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $conflict = false;
    private bool $regenerationFails = false;
    private ?string $migrationNotice = null;
    /** Thrown by the editor's own permission check, after the route's realm check has passed. */
    private ?\Throwable $accessFailure = null;
    /** Thrown by the gateway's reads. */
    private ?\Throwable $failure = null;
    /** Thrown by the gateway's apply. */
    private ?\Throwable $applyFailure = null;
    /** @var array<string, mixed> replaces parts of the gateway's selection snapshot */
    private array $snapshot = [];
    /** @var array<string, int> replaces the editor's aggregate settings */
    private array $settings = ['graph_type' => 50, 'total' => 2, 'total_type' => 1, 'order_type' => 1];
    /** @var list<array{int, AggregateGraphEdit, string}> */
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

        $gateway = $this->createMock(AggregateGraphEditorGateway::class);
        $gateway->method('list')->willReturnCallback(fn(): array => $this->failure === null ? [
            'records' => [
                ['id' => 42, 'title' => 'Core Aggregate <script>', 'template' => 'Traffic <x>', 'size' => '120x500', 'members' => 3],
            ],
            'has_next' => false,
            'templates' => [
                ['id' => 2, 'name' => 'Traffic <x>'],
            ],
        ] : throw $this->failure);
        $gateway->method('find')->willReturnCallback(function (int $actorId, int $id, string $tab, array $itemFilters, bool $debug): array {
            if ($id === 999) {
                throw new AggregateTemplateNotFound('Aggregate Graph not found.');
            }
            if ($itemFilters['rfilter'] === 'a*{*') {
                throw new AggregateTemplateRejected('Invalid list filters.');
            }
            if ($id === 403) {
                throw new AggregateTemplateAccessDenied(false);
            }

            return [
                'local_graph_id' => $id,
                'aggregate_graph_id' => 9,
                'title' => 'Core Aggregate <script>',
                'title_format' => 'Core Aggregate <script>',
                'aggregate_template_id' => 2,
                'aggregate_template_name' => 'Traffic <x>',
                'template_propagation' => false,
                'gprint_prefix' => '|host_description|',
                'gprint_format' => true,
                'total_prefix' => 'Total',
                'graph_template' => ['id' => 3, 'name' => 'Interface - Traffic'],
                'revision' => self::REVISION,
                'fields' => [
                    ['name' => 'height', 'label' => 'Height', 'description' => '', 'method' => 'textbox', 'max_length' => 10, 'none' => null, 'range' => [1, 10000], 'options' => null, 'override' => true, 'value' => '120'],
                ],
                'items' => [
                    ['id' => 70, 'title' => 'Inbound <in>', 'type' => 'AREA', 'consolidation' => 'AVERAGE', 'color' => '00CF00', 'hard_return' => false, 'forced' => false, 'color_template' => 0, 'skip' => false, 'total' => true],
                ],
                'color_templates' => [['id' => 5, 'name' => 'Greens']],
                'choices' => [
                    'graph_type' => [['value' => '50', 'label' => 'Keep Graph Types'], ['value' => '8', 'label' => 'AREA/STACK']],
                    'total' => [['value' => '1', 'label' => 'No Totals'], ['value' => '2', 'label' => 'Print All Legend Items']],
                    'total_type' => [['value' => '1', 'label' => 'Total Similar Data Sources'], ['value' => '2', 'label' => 'Total All Data Sources']],
                    'order_type' => [['value' => '1', 'label' => 'No Reordering'], ['value' => '2', 'label' => 'Data Source, Graph']],
                ],
                'settings' => $this->settings,
                'helpers' => '|host_description|, |query_ifName|',
                'default_rra_id' => 1,
                'debug_command' => $debug ? '/usr/bin/rrdtool graph -' : null,
                'debug_output' => $debug ? 'OK u:0.01' : null,
                'member_rows' => [
                    ['id' => 101, 'title' => 'sw01 - Gi0/1 <b>', 'size' => '120x500', 'included' => true],
                    ['id' => 102, 'title' => 'sw02 - Gi0/1', 'size' => '120x500', 'included' => false],
                ],
                'member_has_next' => false,
                'total_members' => 1,
            ];
        });
        $gateway->method('save')->willReturnCallback(function (int $actorId, int $localGraphId, AggregateGraphEdit $edit, string $revision): array {
            if ($this->conflict) {
                throw new AggregateTemplateConflict();
            }
            if ($this->regenerationFails) {
                throw new AggregateTemplateRegenerationFailed();
            }
            $this->saves[] = [$localGraphId, $edit, $revision];

            return ['id' => $localGraphId, 'changed' => true];
        });
        $gateway->method('select')->willReturnCallback(function (int $actorId, string $operation, array $ids, int $aggregateId): array {
            if (in_array(403, $ids, true) || $aggregateId === 403) {
                throw new AggregateTemplateAccessDenied(false);
            }
            if (in_array(999, $ids, true)) {
                throw new AggregateTemplateNotFound('One or more selected graphs no longer exist.');
            }
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $graphs = [];
            foreach ($ids as $gid) {
                $graphs[] = ['id' => $gid, 'title' => 'Graph #' . $gid . ' <x>', 'revision' => self::REVISION];
            }

            return array_replace([
                'graphs' => $graphs,
                'aggregate_templates' => $this->migrationNotice === null ? [['id' => 2, 'name' => 'Traffic Aggregate']] : [],
                'migration_notice' => $this->migrationNotice,
                'reports' => [['id' => 4, 'name' => 'Weekly Report']],
                'timespans' => [['value' => '7', 'label' => 'Last Day']],
                'alignments' => [['value' => '1', 'label' => 'Center']],
                'default_timespan' => 7,
                'trees' => [['id' => 6, 'name' => 'Core Tree', 'branches' => [['id' => 0, 'label' => '[Root]'], ['id' => 8, 'label' => '- Branch']]]],
            ], $this->snapshot);
        });
        $gateway->method('apply')->willReturnCallback(function (int $actorId, string $operation, array $revisions, array $options): void {
            if ($this->applyFailure !== null) {
                throw $this->applyFailure;
            }
            if ($this->conflict) {
                throw new AggregateTemplateConflict();
            }
            if ($this->regenerationFails) {
                throw new AggregateTemplateRegenerationFailed();
            }
            $this->applied[] = [$operation, $revisions, $options];
        });
        $container->set(AggregateGraphEditorGateway::class, $gateway);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsAreRefused(): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            self::assertSame($status, $this->get('/graphing/aggregates')->getStatusCode());
            self::assertSame($status, $this->get('/graphing/aggregates/42/edit')->getStatusCode());
            self::assertSame($status, $this->get('/graphing/aggregates/actions/delete?ids[]=42')->getStatusCode());
            self::assertSame($status, $this->get('/management/aggregate-graphs/legacy')->getStatusCode());
        }
    }

    public function testListAndEditorTabsEscapeOutputAndValidateFilters(): void
    {
        $list = $this->get('/graphing/aggregates?template_id=2&rows=25');
        self::assertSame(200, $list->getStatusCode());
        $listHtml = (string) $list->getContent();
        self::assertStringContainsString('Core Aggregate &lt;script&gt;', $listHtml);
        self::assertStringContainsString('Traffic &lt;x&gt;', $listHtml);
        self::assertStringNotContainsString('<script>', $listHtml);
        self::assertSame(400, $this->get('/graphing/aggregates?rows=999')->getStatusCode());

        // Details tab
        $details = $this->get('/graphing/aggregates/42/edit?saved=1');
        self::assertSame(200, $details->getStatusCode());
        $detailsHtml = (string) $details->getContent();
        self::assertStringContainsString('<output>Aggregate Graph saved.</output>', $detailsHtml);
        self::assertStringContainsString('<output>Nothing changed, so nothing was saved.</output>', (string) $this->get('/graphing/aggregates/42/edit?saved=unchanged')->getContent());
        self::assertStringContainsString('Inbound &lt;in&gt;', $detailsHtml);

        // Items tab escapes hostile rfilter attribute and member titles (GHSA-cfhh / GHSA-fwh3)
        $hostileFilter = '"><script>alert(1)</script>';
        $items = $this->get('/graphing/aggregates/42/edit?tab=items&matching=0&rfilter=' . rawurlencode($hostileFilter));
        self::assertSame(200, $items->getStatusCode());
        $itemsHtml = (string) $items->getContent();
        self::assertStringContainsString('sw01 - Gi0/1 &lt;b&gt;', $itemsHtml);
        self::assertStringNotContainsString('<script>alert(1)</script>', $itemsHtml);
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML($itemsHtml));
        $xpath = new \DOMXPath($dom);
        self::assertSame($hostileFilter, $xpath->query('//input[@id="rfilter"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue);
        self::assertSame(0, $xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length);

        // The worker decides which expression it can search for, so an escaped slash gets there.
        self::assertSame(200, $this->get('/graphing/aggregates/42/edit?tab=items&rfilter=' . rawurlencode('a\/b'))->getStatusCode());
        // The worker refuses the first; the page refuses the second without asking it.
        foreach (['a*{*', "a\0"] as $search) {
            $refused = $this->get('/graphing/aggregates/42/edit?tab=items&rfilter=' . rawurlencode($search));
            self::assertSame([400, 'Invalid list filters.'], [$refused->getStatusCode(), $refused->getContent()], $search);
        }

        // Preview tab with debug output
        $preview = $this->get('/graphing/aggregates/42/edit?tab=preview&debug=1');
        self::assertSame(200, $preview->getStatusCode());
        self::assertStringContainsString('/usr/bin/rrdtool graph -', (string) $preview->getContent());
        self::assertStringContainsString('graph_image.php?action=edit&amp;disable_cache=1&amp;local_graph_id=42', (string) $preview->getContent());

        // Permission and not-found checks
        self::assertSame(403, $this->get('/graphing/aggregates/403/edit')->getStatusCode());
        self::assertSame(404, $this->get('/graphing/aggregates/999/edit')->getStatusCode());
        self::assertSame(400, $this->get('/graphing/aggregates/42/edit?tab=unknown')->getStatusCode());
        self::assertSame(405, $this->post('/graphing/aggregates/42/edit?tab=items', [])->getStatusCode());
    }

    public function testSavingDetailsValidatesItemsStalenessAndRegenerationFailure(): void
    {
        $validPayload = [
            'aggregate_graph_edit' => [
                'title_format' => 'Updated Aggregate',
                'gprint_prefix' => '|host_description|',
                'gprint_format' => '1',
                'graph_type' => '50',
                'total' => '2',
                'total_type' => '1',
                'total_prefix' => 'Total',
                'order_type' => '1',
                'parameters' => [
                    'height' => ['override' => '1', 'value' => '150'],
                ],
                'items' => [
                    '70' => ['color_template' => '5', 'total' => '1'],
                ],
                'revision' => self::REVISION,
                '_token' => 'csrf-token',
            ],
        ];

        $saved = $this->post('/graphing/aggregates/42/edit', $validPayload);
        self::assertSame(303, $saved->getStatusCode());
        self::assertSame('/graphing/aggregates/42/edit?saved=1', $saved->headers->get('Location'));
        self::assertCount(1, $this->saves);
        self::assertSame('Updated Aggregate', $this->saves[0][1]->titleFormat);

        // Both skip and total ticked -> 422
        $bothTicked = $validPayload;
        $bothTicked['aggregate_graph_edit']['items']['70']['skip'] = '1';
        self::assertSame(422, $this->post('/graphing/aggregates/42/edit', $bothTicked)->getStatusCode());

        // Stale revision -> 409
        $this->conflict = true;
        self::assertSame(409, $this->post('/graphing/aggregates/42/edit', $validPayload)->getStatusCode());
        $this->conflict = false;

        // Regeneration failure -> 502
        $this->regenerationFails = true;
        $failed = $this->post('/graphing/aggregates/42/edit', $validPayload);
        self::assertSame(502, $failed->getStatusCode());
        self::assertStringContainsString('could not be regenerated, so nothing was saved', (string) $failed->getContent());
        $this->regenerationFails = false;
    }

    public function testBulkAndMemberActionsConfirmAndApply(): void
    {
        self::assertSame(400, $this->get('/graphing/aggregates/actions/delete')->getStatusCode());
        self::assertSame(400, $this->get('/graphing/aggregates/actions/associate?ids[]=101')->getStatusCode());
        self::assertSame(400, $this->get('/graphing/aggregates/actions/associate?ids[]=101&aggregate_id=bad')->getStatusCode());
        self::assertSame(403, $this->get('/graphing/aggregates/actions/delete?ids[]=403')->getStatusCode());
        self::assertSame(404, $this->get('/graphing/aggregates/actions/delete?ids[]=999')->getStatusCode());

        // Confirmation page escapes graph titles
        $confirm = $this->get('/graphing/aggregates/actions/place-on-tree?ids[]=42');
        self::assertSame(200, $confirm->getStatusCode());
        self::assertStringContainsString('Graph #42 &lt;x&gt;', (string) $confirm->getContent());
        self::assertStringContainsString('Core Tree: - Branch', (string) $confirm->getContent());

        // Blocked migration hides Continue button and rejects POST
        $this->migrationNotice = 'The selected Aggregate Graphs represent elements from more than one Graph Template.';
        $blocked = $this->get('/graphing/aggregates/actions/migrate-template?ids[]=42');
        self::assertSame(200, $blocked->getStatusCode());
        self::assertStringNotContainsString('<button type="submit">Continue</button>', (string) $blocked->getContent());
        $this->migrationNotice = null;

        // Apply delete -> redirects to list
        $deleted = $this->post('/graphing/aggregates/actions/delete?ids[]=42', [
            'aggregate_graph_action' => [
                'selection' => '[42]',
                'revisions' => json_encode(['42' => self::REVISION], JSON_THROW_ON_ERROR),
                '_token' => 'csrf-token',
            ],
        ]);
        self::assertSame(303, $deleted->getStatusCode());
        self::assertSame('/graphing/aggregates', $deleted->headers->get('Location'));

        // Apply associate -> redirects to aggregate's items tab
        $associated = $this->post('/graphing/aggregates/actions/associate?ids[]=102&aggregate_id=42', [
            'aggregate_graph_action' => [
                'selection' => '[102]',
                'revisions' => json_encode(['102' => self::REVISION], JSON_THROW_ON_ERROR),
                '_token' => 'csrf-token',
            ],
        ]);
        self::assertSame(303, $associated->getStatusCode());
        self::assertSame('/graphing/aggregates/42/edit?tab=items', $associated->headers->get('Location'));
        self::assertSame('associate', $this->applied[1][0]);
        self::assertSame(42, $this->applied[1][2]['aggregate_id']);
    }

    public function testLegacyAggregateGraphsEndpointRedirectsGetsAndExpiresPosts(): void
    {
        self::assertSame('/graphing/aggregates?filter=core&template_id=2&rows=50', $this->get('/management/aggregate-graphs/legacy?filter=core&template_id=2&rows=50')->headers->get('Location'));
        self::assertSame('/graphing/aggregates', $this->get('/management/aggregate-graphs/legacy?clear=1&filter=core')->headers->get('Location'));
        self::assertSame('/graphing/aggregates/42/edit?tab=items', $this->get('/management/aggregate-graphs/legacy?action=edit&id=42&tab=items')->headers->get('Location'));
        self::assertSame(400, $this->get('/management/aggregate-graphs/legacy?action=edit')->getStatusCode());
        self::assertSame(405, $this->get('/management/aggregate-graphs/legacy?action=actions')->getStatusCode());
        self::assertSame(409, $this->post('/management/aggregate-graphs/legacy', ['action' => 'save'])->getStatusCode());

        $this->expectException(\Kadupul\Graphing\Domain\AggregateTemplateRejected::class);
        \Kadupul\Graphing\Domain\AggregateGraphEdit::fromArray([
            'title_format' => str_repeat('a', 129),
            'template_propagation' => false,
            'graph_template_id' => 1,
            'aggregate_template_id' => 0,
            'gprint_prefix' => '|host_description|',
            'gprint_format' => false,
            'graph_type' => 1,
            'total' => 1,
            'total_type' => 1,
            'total_prefix' => 'Total',
            'order_type' => 1,
            'parameters' => [],
            'items' => [],
        ]);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> the path, the form's name and the fields without the token */
    public static function changes(): iterable
    {
        yield 'edit' => ['/graphing/aggregates/42/edit', 'aggregate_graph_edit', [
            'title_format' => 'Updated Aggregate',
            'gprint_prefix' => '|host_description|',
            'gprint_format' => '1',
            'graph_type' => '50',
            'total' => '2',
            'total_type' => '1',
            'total_prefix' => 'Total',
            'order_type' => '1',
            'parameters' => ['height' => ['override' => '1', 'value' => '150']],
            'items' => ['70' => ['color_template' => '5', 'total' => '1']],
            'revision' => self::REVISION,
        ]];
        yield 'bulk action' => ['/graphing/aggregates/actions/delete?ids[]=42', 'aggregate_graph_action', [
            'selection' => '[42]',
            'revisions' => '{"42":"' . self::REVISION . '"}',
        ]];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('changes')]
    public function testAChangeWithAMissingOrWrongTokenIsRefused(string $path, string $form, array $fields): void
    {
        foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
            self::assertSame(422, $this->post($path, [$form => $fields + $token])->getStatusCode(), $case);
            self::assertSame(0, count($this->saves) + count($this->applied), $case);
        }
        // With its token the same request is a change, so the token alone was refused above.
        self::assertSame(303, $this->post($path, [$form => $fields + ['_token' => 'csrf-token']])->getStatusCode());
        self::assertSame(1, count($this->saves) + count($this->applied));
    }

    /** @return iterable<string, array{\Throwable, int}> */
    public static function editorRefusals(): iterable
    {
        yield 'session ended' => [new AggregateTemplateAccessDenied(true), 401];
        yield 'not permitted' => [new AggregateTemplateAccessDenied(false), 403];
        yield 'permission check unavailable' => [new \RuntimeException('private database detail'), 503];
    }

    #[DataProvider('editorRefusals')]
    public function testTheEditorsOwnPermissionCheckStopsEveryPage(\Throwable $refusal, int $status): void
    {
        $this->accessFailure = $refusal;

        foreach (['/graphing/aggregates', '/graphing/aggregates/42/edit', '/graphing/aggregates/actions/delete?ids[]=42'] as $path) {
            $response = $this->get($path);
            self::assertSame($status, $response->getStatusCode(), $path);
            self::assertStringNotContainsString('private database detail', (string) $response->getContent(), $path);
            self::assertStringNotContainsString('Core Aggregate', (string) $response->getContent(), $path);
        }
    }

    public function testAListThatCannotBeReadIsReportedAsUnavailable(): void
    {
        $this->failure = new \RuntimeException('private database detail');

        $response = $this->get('/graphing/aggregates');

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('30', $response->headers->get('Retry-After'));
        self::assertSame('Unable to load Aggregate Graphs. Reload before retrying.', $response->getContent());
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function refusedEditorRequests(): iterable
    {
        yield 'id beyond the column' => ['/graphing/aggregates/4294967296/edit', 404, 'Aggregate Graph not found.'];
        yield 'debug switch' => ['/graphing/aggregates/42/edit?debug=2', 400, 'Invalid Aggregate Graph request.'];
        yield 'item filter' => ['/graphing/aggregates/42/edit?tab=items&matching=perhaps', 400, 'Invalid list filters.'];
        yield 'item sort' => ['/graphing/aggregates/42/edit?tab=items&sort_column=password', 400, 'Invalid list filters.'];
    }

    #[DataProvider('refusedEditorRequests')]
    public function testTheEditorRefusesAQueryItDidNotOffer(string $path, int $status, string $message): void
    {
        $response = $this->get($path);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($message, $response->getContent());
    }

    public function testASettingNoLongerOfferedStaysSelected(): void
    {
        $this->settings['graph_type'] = 99;

        $editor = $this->xpath($this->get('/graphing/aggregates/42/edit'));

        self::assertSame('99', $editor->evaluate('string(//select[@name="aggregate_graph_edit[graph_type]"]/option[@selected]/@value)'));
    }

    public function testASelectionTheGatewayCannotUseIsNotConfirmed(): void
    {
        $this->failure = new \InvalidArgumentException('private detail');
        $invalid = $this->get('/graphing/aggregates/actions/delete?ids[]=42');
        self::assertSame(400, $invalid->getStatusCode());
        self::assertSame('Invalid graph selection.', $invalid->getContent());

        // Fewer graphs came back than were selected, so the confirmation would name the wrong set.
        $this->failure = null;
        $this->snapshot = ['graphs' => [['id' => 42, 'title' => 'Only one', 'revision' => self::REVISION]]];
        self::assertSame(503, $this->get('/graphing/aggregates/actions/delete?ids[]=42&ids[]=43')->getStatusCode());
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function blockedActions(): iterable
    {
        yield 'no reports' => ['add-to-report', ['reports' => []], 'You currently have no reports defined.'];
        yield 'no trees' => ['place-on-tree', ['trees' => []], 'No permitted trees are available.'];
        yield 'mixed templates' => ['migrate-template', ['aggregate_templates' => [], 'migration_notice' => 'More than one Graph Template.'], 'More than one Graph Template.'];
    }

    /** @param array<string, mixed> $snapshot */
    #[DataProvider('blockedActions')]
    public function testAnActionWithNothingToActOnIsExplainedAndNotApplied(string $operation, array $snapshot, string $message): void
    {
        $this->snapshot = $snapshot;
        $path = '/graphing/aggregates/actions/' . $operation . '?ids[]=42';

        $shown = $this->get($path);
        self::assertSame(200, $shown->getStatusCode());
        self::assertStringContainsString($message, (string) $shown->getContent());
        self::assertSame(0, $this->xpath($shown)->query('//button[@type="submit"]')->length);

        $posted = $this->confirm($path, [42]);
        self::assertSame(422, $posted->getStatusCode());
        self::assertStringContainsString($message, (string) $posted->getContent());
        self::assertSame([], $this->applied);
    }

    public function testConfirmationsStartFromTheOfferedDefaults(): void
    {
        $combine = $this->xpath($this->get('/graphing/aggregates/actions/combine?ids[]=42'));
        self::assertSame('New Aggregate', $combine->evaluate('string(//input[@name="aggregate_graph_action[aggregate_name]"]/@value)'));

        $this->snapshot = ['timespans' => [['value' => '1', 'label' => 'Last Hour'], ['value' => '9', 'label' => 'Last Week']], 'default_timespan' => '9'];
        $report = $this->xpath($this->get('/graphing/aggregates/actions/add-to-report?ids[]=42'));
        self::assertSame('9', $report->evaluate('string(//select[@name="aggregate_graph_action[timespan]"]/option[@selected]/@value)'));

        // A row the gateway could not describe is left out rather than offered.
        $this->snapshot = ['trees' => [
            'not a tree',
            ['id' => 6, 'name' => 'Core Tree', 'branches' => [['id' => 0, 'label' => '[Root]']]],
            ['id' => 7, 'name' => 'Edge Tree', 'branches' => [['id' => 0, 'label' => '[Root]']]],
        ]];
        foreach (['' => '6', '&tree_id=7' => '7'] as $query => $tree) {
            $page = $this->xpath($this->get('/graphing/aggregates/actions/place-on-tree?ids[]=42' . $query));
            self::assertSame(2, $page->query('//select[@name="aggregate_graph_action[tree_id]"]/option')->length, $query);
            self::assertSame($tree, $page->evaluate('string(//select[@name="aggregate_graph_action[tree_id]"]/option[@selected]/@value)'), $query);
            self::assertSame($tree . ':0', $page->evaluate('string(//select[@name="aggregate_graph_action[tree_item_id]"]/option[@selected]/@value)'), $query);
        }

        $associate = $this->xpath($this->get('/graphing/aggregates/actions/associate?ids[]=102&aggregate_id=42'));
        self::assertSame(1, $associate->query('//a[@href="/graphing/aggregates/42/edit?tab=items"]')->length);
    }

    /** @return iterable<string, array{string, array<string, string>, array<string, mixed>}> */
    public static function confirmedActions(): iterable
    {
        yield 'combine' => ['combine', ['aggregate_name' => 'All uplinks'], ['aggregate_name' => 'All uplinks']];
        yield 'migrate' => ['migrate-template', ['aggregate_template_id' => '2'], ['aggregate_template_id' => 2]];
        yield 'report' => ['add-to-report', ['report_id' => '4', 'timespan' => '7', 'align' => '1'], ['report_id' => 4, 'timespan' => 7, 'align' => 1]];
        // The branch names its own tree, which wins over a tree chosen before the branch.
        yield 'tree' => ['place-on-tree', ['tree_id' => '6', 'tree_item_id' => '7:8'], ['tree_id' => 7, 'tree_item_id' => 8]];
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, mixed> $options
     */
    #[DataProvider('confirmedActions')]
    public function testAConfirmedActionSendsTheChosenValues(string $operation, array $fields, array $options): void
    {
        $this->snapshot = ['trees' => [
            ['id' => 6, 'name' => 'Core Tree', 'branches' => [['id' => 0, 'label' => '[Root]']]],
            ['id' => 7, 'name' => 'Edge Tree', 'branches' => [['id' => 8, 'label' => '- Branch']]],
        ]];

        $response = $this->confirm('/graphing/aggregates/actions/' . $operation . '?ids[]=42', [42], $fields);

        self::assertSame(303, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/graphing/aggregates', $response->headers->get('Location'));
        self::assertSame([[$operation, [42 => self::REVISION], ['aggregate_id' => 0] + $options]], $this->applied);
    }

    /** @return iterable<string, array{\Throwable, int, string}> */
    public static function refusedActions(): iterable
    {
        yield 'regeneration failed' => [new AggregateTemplateRegenerationFailed(), 502, 'Aggregate graph regeneration failed, so no changes were saved. Try again.'];
        yield 'changed since shown' => [new \InvalidArgumentException('One or more selected graphs changed since you opened this confirmation. Review the selection again.'), 409, 'changed since you opened this confirmation'];
        yield 'not applicable' => [new \InvalidArgumentException('Select at least one graph.'), 422, 'Select at least one graph.'];
        yield 'refused by a rule' => [new \Kadupul\Graphing\Domain\AggregateTemplateRejected('Choose one of the offered values.'), 422, 'Choose one of the offered values.'];
        yield 'conflict' => [new AggregateTemplateConflict(), 409, 'changed since you opened this confirmation'];
        yield 'unknown outcome' => [new \RuntimeException('private detail'), 502, 'Operation outcome is uncertain. Reload before retrying.'];
    }

    #[DataProvider('refusedActions')]
    public function testARefusedActionKeepsTheConfirmationAndSaysWhy(\Throwable $failure, int $status, string $message): void
    {
        // The selection is still read for the page; only the change fails.
        $response = $this->confirm('/graphing/aggregates/actions/delete?ids[]=42', [42], [], $failure);

        self::assertSame($status, $response->getStatusCode());
        self::assertStringContainsString($message, (string) $response->getContent());
        self::assertStringContainsString('Graph #42', (string) $response->getContent());
        self::assertStringNotContainsString('private detail', (string) $response->getContent());
        self::assertNull($response->headers->get('Location'));
    }

    /**
     * @param list<int> $ids
     * @param array<string, string> $fields
     */
    private function confirm(string $path, array $ids, array $fields = [], ?\Throwable $applyFails = null): Response
    {
        $this->applyFailure = $applyFails;

        return $this->post($path, ['aggregate_graph_action' => $fields + [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_fill_keys($ids, self::REVISION), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
            '_token' => 'csrf-token',
        ]]);
    }

    private function xpath(Response $response): \DOMXPath
    {
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $response->getContent()));

        return new \DOMXPath($dom);
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $body */
    private function post(string $uri, array $body): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', $body, server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
