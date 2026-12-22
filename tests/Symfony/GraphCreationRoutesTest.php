<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\GraphCreationGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphCreationPreference;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\Graphing\Domain\GraphValuesRejected;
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

final class GraphCreationRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $requirePrompt = false;
    /** @var list<array{int, list<int>, array<int, array{graph_type_id: int, indexes: list<string>}>, array<string, string>, bool}> */
    private array $creations = [];
    /** @var list<array{int, int}> */
    private array $reloads = [];
    /** @var list<GraphCreationPreference> */
    private array $preferences = [];
    /** Thrown by the page's own permission check, after the route's realm check has passed. */
    private ?\Throwable $accessFailure = null;
    private ?\Throwable $catalogFailure = null;
    private ?\Throwable $writeFailure = null;
    /** Whether the device is asked when a data query is reloaded. */
    private bool $reloading = true;
    /** @var list<array{?int, ?int, string, int, array<int, int>}> */
    private array $catalogReads = [];
    /** How many more times the session answers with its actor. */
    private int $sessionReads = PHP_INT_MAX;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');

        $console = new class (fn(): ?Actor => $this->sessionReads-- > 0 ? $this->actor : null) implements AuthenticatedSession, ConsoleAccess {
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

        $gateway = $this->createMock(GraphCreationGateway::class);
        $catalog = [
            'header' => 'New Graphs for [ Core <script> ] (10.0.0.1)',
            'host_id' => 12,
            'graph_type' => -2,
            'filter' => '',
            'rows' => -1,
            'effective_rows' => 25,
            'devices' => [['id' => 0, 'name' => 'None'], ['id' => 12, 'name' => 'Core (10.0.0.1)']],
            'graph_types' => [['id' => -2, 'name' => 'All'], ['id' => -1, 'name' => 'Graph Template Based'], ['id' => 1, 'name' => 'SNMP - Interface Statistics']],
            'available_templates' => [['id' => 5, 'name' => 'Unix - Ping Latency']],
            'host_templates' => [['id' => 4, 'name' => 'CPU Usage <img src=x>', 'created' => false]],
            'data_queries' => [
                [
                    'id' => 1,
                    'name' => 'SNMP - Interface Statistics',
                    'xml_error' => false,
                    'columns' => [['key' => 'ifDescr', 'label' => 'Description']],
                    'rows' => [['encoded_index' => '0123456789abcdef0123456789abcdef', 'cells' => ['eth0 <b>'], 'created' => false]],
                    'page' => 2,
                    'has_next' => true,
                    'graph_types' => [['id' => 13, 'name' => 'In/Out Bits'], ['id' => 14, 'name' => 'In/Out Bytes']],
                    'selected_graph_type' => 13,
                ],
            ],
        ];
        $gateway->method('catalog')->willReturnCallback(function (int $actorId, ?int $hostId, ?int $graphType, string $filter, int $rows, array $pages) use ($catalog): array {
            $this->catalogReads[] = [$hostId, $graphType, $filter, $rows, $pages];
            if ($this->catalogFailure !== null) {
                throw $this->catalogFailure;
            }
            if ($hostId === 13) {
                throw new AggregateTemplateAccessDenied(false);
            }

            return $catalog;
        });
        $gateway->method('create')->willReturnCallback(function (int $actorId, int $hostId, array $templateIds, array $queries, array $overrides, bool $overridesSubmitted): array {
            if ($this->writeFailure !== null) {
                throw $this->writeFailure;
            }
            $this->creations[] = [$hostId, $templateIds, $queries, $overrides, $overridesSubmitted];
            if ($this->requirePrompt && !$overridesSubmitted) {
                return [
                    'created' => 0,
                    'prompts' => [
                        ['key' => 'g_0_5_title', 'label' => 'Graph Title', 'kind' => 'text', 'value' => 'Custom "Ping"', 'choices' => [], 'max_length' => 255, 'stored' => false],
                        ['key' => 'gi_0_5_8_color_id', 'label' => 'Color', 'kind' => 'choice', 'value' => '9', 'choices' => ['0' => 'None', '9' => 'Red <b>'], 'max_length' => null, 'stored' => false],
                        ['key' => 'g_0_5_auto_scale', 'label' => 'Auto Scale', 'kind' => 'checkbox', 'value' => 'on', 'choices' => [], 'max_length' => null, 'stored' => false],
                        ['key' => 'd_0_5_3_active', 'label' => 'Active', 'kind' => 'checkbox', 'value' => '', 'choices' => [], 'max_length' => null, 'stored' => false],
                        ['key' => 'c_0_5_3_6', 'label' => 'Community', 'kind' => 'credential', 'value' => '', 'choices' => [], 'max_length' => null, 'stored' => true],
                        ['key' => 'c_0_5_3_7', 'label' => 'Password', 'kind' => 'credential', 'value' => '', 'choices' => [], 'max_length' => null, 'stored' => false],
                    ],
                ];
            }

            return ['created' => 2, 'prompts' => []];
        });
        $gateway->method('reloadQuery')->willReturnCallback(function (int $actorId, int $hostId, int $queryId): bool {
            if ($this->writeFailure !== null) {
                throw $this->writeFailure;
            }
            $this->reloads[] = [$hostId, $queryId];

            return $this->reloading;
        });
        $gateway->method('savePreference')->willReturnCallback(function (int $actorId, GraphCreationPreference $pref): void {
            if ($this->writeFailure !== null) {
                throw $this->writeFailure;
            }
            $this->preferences[] = $pref;
        });
        $container->set(GraphCreationGateway::class, $gateway);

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

    public function testCatalogEscapesContentAndSupportsTwoStepCreationReloadAndPreferences(): void
    {
        $get = $this->request('GET', '/graphing/create?host_id=12');
        self::assertSame(200, $get->getStatusCode());
        $html = (string) $get->getContent();
        self::assertStringContainsString('Core &lt;script&gt;', $html);
        self::assertStringContainsString('eth0 &lt;b&gt;', $html);
        foreach (['created=2' => 'Created 2 Graph(s).', 'reloaded=1' => 'Data Query reloaded.', 'saved=1' => 'Default Settings Saved'] as $done => $message) {
            self::assertStringContainsString('<p><output>' . $message . '</output></p>', (string) $this->request('GET', '/graphing/create?host_id=12&' . $done)->getContent());
        }

        preg_match('/action="\/graphing\/create\?host_id=12">\s*<input type="hidden" name="_token" value="([^"]+)"/', $html, $createToken);
        self::assertNotEmpty($createToken[1] ?? '');

        $this->requirePrompt = true;
        $step1 = $this->request('POST', '/graphing/create?host_id=12', [
            '_token' => $createToken[1],
            'host_id' => '12',
            'cg_g' => '5',
            'queries' => ['1' => ['0123456789abcdef0123456789abcdef']],
            'sgg' => ['1' => '13'],
        ]);
        self::assertSame(200, $step1->getStatusCode());
        $form = \Dom\HTMLDocument::createFromString((string) $step1->getContent(), LIBXML_NOERROR)->querySelector('form');
        $sent = [];
        foreach ($form->querySelectorAll('[name^="overrides["]') as $control) {
            $sent[] = [$control->getAttribute('name'), $control->getAttribute('type') ?? 'select', $control->getAttribute('type') === null ? $control->querySelector('option[selected]')->textContent : $control->getAttribute('value'), $control->hasAttribute('checked')];
        }
        // A cleared box sends the empty value ahead of it, so the user can clear what the template has.
        self::assertSame([
            ['overrides[g_0_5_title]', 'text', 'Custom "Ping"', false],
            ['overrides[gi_0_5_8_color_id]', 'select', 'Red <b>', false],
            ['overrides[g_0_5_auto_scale]', 'hidden', '', false], ['overrides[g_0_5_auto_scale]', 'checkbox', 'on', true],
            ['overrides[d_0_5_3_active]', 'hidden', '', false], ['overrides[d_0_5_3_active]', 'checkbox', 'on', false],
            ['overrides[c_0_5_3_6]', 'password', null, false], ['overrides[c_0_5_3_7]', 'password', null, false],
        ], $sent);
        // Only the credential that the template has can be kept.
        self::assertSame(['stored_c_0_5_3_6' => 'Leave blank to keep the stored value.'], array_column(array_map(static fn(\Dom\Element $hint): array => [$hint->id, $hint->textContent], iterator_to_array($form->querySelectorAll('small'))), 1, 0));
        self::assertSame('stored_c_0_5_3_6', $form->querySelector('#override_c_0_5_3_6')->getAttribute('aria-describedby'));
        self::assertSame('255', $form->querySelector('#override_g_0_5_title')->getAttribute('maxlength'));

        $step2 = $this->request('POST', '/graphing/create', [
            '_token' => $createToken[1],
            'host_id' => '12',
            'overrides_submitted' => '1',
            'templates' => ['5'],
            'overrides' => ['g_0_5_title' => 'Ping Router'],
        ]);
        self::assertSame(303, $step2->getStatusCode());
        self::assertSame('/graphing/create?host_id=12&created=2', $step2->headers->get('Location'));

        preg_match('/action="\/graphing\/create\/reload"[^>]*>\s*<input type="hidden" name="_token" value="([^"]+)"/', $html, $reloadToken);
        $reload = $this->request('POST', '/graphing/create/reload', [
            '_token' => $reloadToken[1],
            'host_id' => '12',
            'query_id' => '1',
        ]);
        self::assertSame([303, '/graphing/create?host_id=12&reloaded=1'], [$reload->getStatusCode(), $reload->headers->get('Location')]);
        self::assertSame([[12, 1]], $this->reloads);
        // A device that is down or disabled is not asked, and nothing says that it was.
        $this->reloading = false;
        self::assertSame('/graphing/create?host_id=12', $this->submit('reload')->headers->get('Location'));

        preg_match('/action="\/graphing\/create\/preferences"[^>]*>\s*<input type="hidden" name="_token" value="([^"]+)"/', $html, $prefToken);
        $pref = $this->request('POST', '/graphing/create/preferences', [
            '_token' => $prefToken[1],
            'host_id' => '12',
            'rows' => '25',
            'graph_type' => '-1',
        ]);
        self::assertSame(303, $pref->getStatusCode());
        self::assertSame([['num_rows_table' => 25, 'graph_type' => -1]], array_column($this->preferences, 'settings'));
        // The page size of the installation is chosen by the worker, which knows it.
        self::assertSame(303, $this->request('POST', '/graphing/create/preferences', ['_token' => $prefToken[1], 'host_id' => '12', 'rows' => '-1', 'graph_type' => '1'])->getStatusCode());
        self::assertSame([['num_rows_table' => -1, 'graph_type' => 1], 1, null], [$this->preferences[1]->settings, $this->preferences[1]->query, $this->preferences[1]->item]);
        foreach ([['rows' => '24', 'graph_type' => '-1'], ['rows' => '25', 'graph_type' => '0'], ['rows' => ['25'], 'graph_type' => '-1']] as $invalid) {
            self::assertSame(422, $this->request('POST', '/graphing/create/preferences', $invalid + ['_token' => $prefToken[1], 'host_id' => '12'])->getStatusCode());
        }
        self::assertCount(2, $this->preferences);
    }

    public function testAnUnknownParameterIsIgnoredWhateverItsName(): void
    {
        foreach (['1=x', '1[]=x', 'other=x', 'page=x', 'page0=1'] as $parameter) {
            self::assertSame(200, $this->request('GET', "/graphing/create?host_id=12&$parameter")->getStatusCode(), $parameter);
        }
    }

    public function testEachPageOfADataQueryIsReachedAndKeepsTheFilters(): void
    {
        $page = \Dom\HTMLDocument::createFromString((string) $this->request('GET', '/graphing/create?host_id=12&page1=2')->getContent(), LIBXML_NOERROR);
        $links = [];
        foreach ($page->querySelectorAll('nav a[rel]') as $link) {
            parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $links[$link->getAttribute('rel')]);
        }
        $filters = ['host_id' => '12', 'graph_type' => '-2', 'filter' => '', 'rows' => '-1'];
        self::assertSame(['prev' => $filters + ['page1' => '1'], 'next' => $filters + ['page1' => '3']], $links);
        self::assertSame(200, $this->request('GET', '/graphing/create?' . http_build_query($links['next']))->getStatusCode());
    }

    public function testTheGraphTypeSelectedForADataQueryBecomesItsDefault(): void
    {
        $page = \Dom\HTMLDocument::createFromString((string) $this->request('GET', '/graphing/create?host_id=12')->getContent(), LIBXML_NOERROR);
        $button = $page->querySelector('button[name=default_query]');
        $form = $button->closest('form');
        $select = $form->querySelector('select[name="sgg[1]"]');
        self::assertSame(['1', 'post', '13'], [$button->getAttribute('value'), $form->getAttribute('method'), $select->querySelector('option[selected]')->getAttribute('value')]);

        // The Enter key uses the first button of a form.
        self::assertFalse($form->querySelector('button')->hasAttribute('name'));

        $send = fn(array $post): Response => $this->request('POST', $form->getAttribute('action'), $post + ['_token' => $form->querySelector('[name=_token]')->getAttribute('value'), 'host_id' => '12', 'queries' => ['1' => ['0123456789abcdef0123456789abcdef']]]);
        $saved = $send(['default_query' => '1', 'sgg' => ['1' => '14']]);
        self::assertSame([303, '/graphing/create?host_id=12&saved=1'], [$saved->getStatusCode(), $saved->headers->get('Location')]);
        self::assertSame([['default_sgg_1' => 14], 1, 14], [$this->preferences[0]->settings, $this->preferences[0]->query, $this->preferences[0]->item]);
        foreach ([['default_query' => '1'], ['default_query' => ['1'], 'sgg' => ['1' => '14']], ['default_query' => '2', 'sgg' => ['1' => '14']], ['default_query' => '1', 'sgg' => '14']] as $invalid) {
            self::assertSame(422, $send($invalid)->getStatusCode());
        }
        self::assertCount(1, $this->preferences);
        // The button creates nothing, whatever is ticked.
        self::assertSame([], $this->creations);
    }

    public function testARefusedDeviceFallsBackToTheDefaultAndAMissingOneCreatesNothing(): void
    {
        $refused = $this->request('GET', '/graphing/create?host_id=13');
        self::assertSame(200, $refused->getStatusCode());
        self::assertStringContainsString('Access denied.', (string) $refused->getContent());
        self::assertStringContainsString('Core &lt;script&gt;', (string) $refused->getContent());

        preg_match('/action="\/graphing\/create(?:\?host_id=12)?">\s*<input type="hidden" name="_token" value="([^"]+)"/', (string) $refused->getContent(), $token);
        $omitted = $this->request('POST', '/graphing/create', ['_token' => $token[1], 'templates' => ['5']]);
        self::assertSame(422, $omitted->getStatusCode());
        self::assertSame([], $this->creations);
    }

    public function testLegacyGraphsNewRedirectsGetAndRefusesPostWith409(): void
    {
        $redir = $this->request('GET', '/graphing/create/legacy?host_id=12&graph_type=-1');
        self::assertSame(302, $redir->getStatusCode());
        self::assertSame('/graphing/create?host_id=12&graph_type=-1', $redir->headers->get('Location'));

        $clear = $this->request('GET', '/graphing/create/legacy?clear=true&filter=eth');
        self::assertSame(302, $clear->getStatusCode());
        self::assertSame('/graphing/create', $clear->headers->get('Location'));

        self::assertSame(409, $this->request('POST', '/graphing/create/legacy')->getStatusCode());
    }

    private const array POSTS = [
        'create' => ['/graphing/create', 'graph_creation_create', ['host_id' => '12', 'templates' => ['5']]],
        'reload' => ['/graphing/create/reload', 'graph_creation_reload', ['host_id' => '12', 'query_id' => '1']],
        'preference' => ['/graphing/create/preferences', 'graph_creation_preference', ['host_id' => '12', 'rows' => '25', 'graph_type' => '-1']],
    ];

    /** @return iterable<string, array{?\Throwable, int, int}> the refusal, how often the session answers and the status */
    public static function pageRefusals(): iterable
    {
        yield 'session ended' => [new AggregateTemplateAccessDenied(true), PHP_INT_MAX, 401];
        yield 'not permitted' => [new AggregateTemplateAccessDenied(false), PHP_INT_MAX, 403];
        yield 'permission check unavailable' => [new \RuntimeException('private database detail'), PHP_INT_MAX, 503];
        // The route's realm check saw the session; the page no longer does.
        yield 'session gone after the route check' => [null, 1, 401];
    }

    #[DataProvider('pageRefusals')]
    public function testThePagesOwnPermissionCheckStopsReadsAndChanges(?\Throwable $refusal, int $sessionReads, int $status): void
    {
        $this->accessFailure = $refusal;

        foreach (['page' => ['/graphing/create', null, []]] + self::POSTS as $case => [$path, $token, $fields]) {
            $this->sessionReads = $sessionReads;
            $response = $token === null ? $this->request('GET', $path) : $this->submit($case);
            self::assertSame($status, $response->getStatusCode(), $case);
            self::assertStringNotContainsString('private database detail', (string) $response->getContent(), $case);
        }
        self::assertSame([[], [], [], []], [$this->catalogReads, $this->creations, $this->reloads, $this->preferences]);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedQueries(): iterable
    {
        yield 'device' => ['host_id=abc'];
        yield 'graph type' => ['graph_type=abc'];
        yield 'graph type beyond the column' => ['graph_type=9999999999'];
        yield 'search' => ['filter[]=eth'];
        yield 'page size' => ['rows=17'];
        yield 'query page' => ['page1=0'];
    }

    #[DataProvider('malformedQueries')]
    public function testAMalformedCatalogQueryIsRefusedBeforeAnythingIsRead(string $query): void
    {
        $response = $this->request('GET', '/graphing/create?' . $query);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Invalid New Graphs request.', $response->getContent());
        self::assertSame([], $this->catalogReads);
    }

    public function testNumbersThatArriveAsNumbersAreReadLikeTheirText(): void
    {
        $request = Request::create('/graphing/create');
        $request->query->add(['host_id' => 12, 'graph_type' => -1, 'rows' => 25, 'page1' => 2]);

        self::assertSame(200, $this->kernel->handle($request)->getStatusCode());
        self::assertSame([[12, -1, '', 25, [1 => 2]]], $this->catalogReads);
    }

    public function testACatalogThatCannotBeReadIsNotShown(): void
    {
        foreach ([
            [new \RuntimeException('private database detail'), '?host_id=12', 503],
            [new AggregateTemplateAccessDenied(true), '?host_id=12', 401],
            // With no device asked for there is nothing to fall back to.
            [new AggregateTemplateAccessDenied(false), '', 403],
        ] as [$failure, $query, $status]) {
            $this->catalogFailure = $failure;
            $response = $this->request('GET', '/graphing/create' . $query);
            self::assertSame($status, $response->getStatusCode(), $query);
            self::assertStringNotContainsString('private database detail', (string) $response->getContent());
            self::assertSame($status === 503 ? '30' : null, $response->headers->get('Retry-After'));
        }
    }

    public function testOnlyCompleteSelectionsReachTheWorker(): void
    {
        $index = '0123456789abcdef0123456789abcdef';
        $response = $this->submit('create', [
            'templates' => ['5', '0', 'x'],
            'queries' => ['1' => [$index, 'not an index'], '2' => 'not a list', 'x' => [$index], '3' => [$index], '4' => ['short']],
            'sgg' => ['1' => 13, '2' => '13', '4' => '13'],
        ]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([[12, [5], [1 => ['graph_type_id' => 13, 'indexes' => [$index]]], [], false]], $this->creations);
    }

    public function testRefusedValuesAreAskedForAgainWithTheAnswers(): void
    {
        $this->writeFailure = new GraphValuesRejected('Unable to create Graphs with the submitted values.', array_map(static fn(array $prompt): array => $prompt + ['choices' => [], 'max_length' => null, 'stored' => false], [
            ['key' => 'g_0_5_title', 'label' => 'Graph Title', 'kind' => 'text', 'value' => 'Chosen'],
            ['key' => 'c_0_5_3_4', 'label' => 'Path <b>', 'kind' => 'text', 'value' => 'no path'],
            ['key' => 'c_0_5_3_6', 'label' => 'Community', 'kind' => 'credential', 'value' => '', 'stored' => true],
            ['key' => 'c_0_5_3_7', 'label' => 'Password', 'kind' => 'credential', 'value' => '', 'stored' => true],
        ]), ['c_0_5_3_4', 'c_0_5_3_6']);

        $response = $this->submit('create', ['overrides_submitted' => '1', 'templates' => ['5'], 'overrides' => ['c_0_5_3_4' => 'no path', 'c_0_5_3_6' => 'SECRET 1']]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringNotContainsString('SECRET', (string) $response->getContent());
        $page = \Dom\HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
        self::assertSame('Unable to create Graphs with the submitted values.Path <b>Community', $page->querySelector('[role="alert"]')->textContent);
        self::assertSame([['override_g_0_5_title', 'Chosen', null], ['override_c_0_5_3_4', 'no path', 'true'], ['override_c_0_5_3_6', null, 'true'], ['override_c_0_5_3_7', null, null]], array_map(
            static fn(\Dom\Element $field): array => [$field->id, $field->getAttribute('value'), $field->getAttribute('aria-invalid')],
            iterator_to_array($page->querySelectorAll('[id^="override_"]')),
        ));
        // The credential that was typed cannot be left blank now, which would keep the one of the template.
        self::assertSame([['override_c_0_5_3_6'], ['stored_c_0_5_3_7']], [
            array_map(static fn(\Dom\Element $field): string => $field->id, iterator_to_array($page->querySelectorAll('[id^="override_"][required]'))),
            array_map(static fn(\Dom\Element $hint): string => $hint->id, iterator_to_array($page->querySelectorAll('[id^="stored_"]'))),
        ]);
        // The form creates the same selection once the values are right.
        self::assertSame(['5'], array_map(static fn(\Dom\Element $field): ?string => $field->getAttribute('value'), iterator_to_array($page->querySelectorAll('[name="templates[]"]'))));
    }

    /** @return iterable<string, array{string, \Throwable, int, string}> */
    public static function refusedChanges(): iterable
    {
        $broken = new \RuntimeException('private database detail');
        foreach (array_keys(self::POSTS) as $change) {
            yield "$change: session ended" => [$change, new AggregateTemplateAccessDenied(true), 401, 'Access denied.'];
            yield "$change: not permitted" => [$change, new AggregateTemplateAccessDenied(false), 403, 'Access denied.'];
        }
        yield 'create: refused' => ['create', new GraphRejected('Choose one of the offered values.'), 422, 'Choose one of the offered values.'];
        yield 'create: unknown outcome' => ['create', $broken, 502, 'Graph creation outcome is uncertain. Reload before retrying.'];
        yield 'reload: unknown query' => ['reload', new GraphNotFound('Data Query not found.'), 404, 'Data Query not found.'];
        yield 'reload: unknown outcome' => ['reload', $broken, 502, 'Action outcome is uncertain. Reload before retrying.'];
        yield 'preference: refused' => ['preference', new GraphRejected('Choose one of the offered values.'), 422, 'Choose one of the offered values.'];
        yield 'preference: unknown outcome' => ['preference', $broken, 502, 'Save outcome is uncertain. Reload before retrying.'];
    }

    #[DataProvider('refusedChanges')]
    public function testARefusedOrFailedChangeSaysWhy(string $change, \Throwable $failure, int $status, string $message): void
    {
        $this->writeFailure = $failure;

        $response = $this->submit($change);

        self::assertSame($status, $response->getStatusCode());
        self::assertStringContainsString($message, (string) $response->getContent());
        self::assertStringNotContainsString('private database detail', (string) $response->getContent());
        self::assertNull($response->headers->get('Location'));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function malformedChanges(): iterable
    {
        yield 'create without a token' => ['create', ['_token' => null]];
        yield 'reload without a device' => ['reload', ['host_id' => '0']];
        yield 'reload of no query' => ['reload', ['query_id' => 'x']];
        yield 'preference without a token' => ['preference', ['_token' => 'forged']];
        yield 'default graph type of no query' => ['create', ['default_query' => 'x', 'sgg' => ['1' => '14']]];
        yield 'preference page size' => ['preference', ['rows' => 'many']];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('malformedChanges')]
    public function testAMalformedChangeIsNotMade(string $change, array $fields): void
    {
        $response = $this->submit($change, $fields);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('Invalid New Graphs request.', $response->getContent());
        self::assertSame([[], [], []], [$this->creations, $this->reloads, $this->preferences]);
    }

    public function testAQueryGraphTypeChoiceIsSavedForThatQuery(): void
    {
        $response = $this->submit('create', ['default_query' => 1, 'sgg' => [1 => '14']]);

        self::assertSame('/graphing/create?host_id=12&saved=1', $response->headers->get('Location'));
        self::assertEquals([GraphCreationPreference::query(1, 14)], $this->preferences);
    }

    /** @param array<string, mixed> $fields replaces the fields of a valid change */
    private function submit(string $change, array $fields = []): Response
    {
        [$path, $token, $valid] = self::POSTS[$change];

        return $this->request('POST', $path, $fields + ['_token' => 'csrf-token'] + $valid);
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
}
