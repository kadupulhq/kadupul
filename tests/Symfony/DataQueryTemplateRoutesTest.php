<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\DataQueryTemplateAccess;
use Kadupul\Graphing\Application\Port\DataQueryTemplateStore;
use Kadupul\Graphing\Application\Port\DataQueryXmlFields;
use Kadupul\Graphing\Application\Query\DataQueryTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataQuery\DataQueryGraph;
use Kadupul\Graphing\Domain\DataQuery\DataQueryGraphChange;
use Kadupul\Graphing\Domain\DataQuery\DataQueryMapping;
use Kadupul\Graphing\Domain\DataQuery\DataQueryRecord;
use Kadupul\Graphing\Domain\DataQuery\Suggestion;
use Kadupul\Graphing\Domain\DataQuery\SuggestionKind;
use Kadupul\Graphing\Infrastructure\Persistence\DataQueryMappingRequired;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The routes that replaced data_queries.php's bulk actions and association editor, against a recording store. */
final class DataQueryTemplateRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private int $reads = 0;
    /** @var list<array{string, list<mixed>}> */
    private array $writes = [];
    private ?\Throwable $failure = null;
    private ?\Throwable $authorizationFailure = null;
    /** @var list<string> */
    private array $failingReads = [];
    private bool $xmlFound = true;
    private DataQueryGraph $graph;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        $this->graph = new DataQueryGraph(5, 7, 'In/Out <b>', 10, [new DataQueryMapping(20, 200, 'ifInOctets')]);
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(DataQueryTemplateAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->authorizationFailure ?? ($this->denied || $this->actor === null ? throw new DataQueryTemplateAccessDenied($this->actor === null) : $this->actor));
        $container->set(DataQueryTemplateAccess::class, $access);
        $container->set(DataQueryTemplateStore::class, $this->store());
        $xml = $this->createMock(DataQueryXmlFields::class);
        $xml->method('outputs')->willReturnCallback(fn(): ?array => $this->xmlFound ? ['ifInOctets' => 'ifInOctets (Bytes In)', 'ifOutOctets' => 'ifOutOctets (Bytes Out)'] : null);
        $container->set(DataQueryXmlFields::class, $xml);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testEveryRouteStopsAnonymousAndUnauthorizedRequestsBeforeReading(): void
    {
        $routes = [['GET', '/data-collection/queries/actions/delete?ids[]=7'], ['POST', '/data-collection/queries/actions/duplicate?ids[]=7'],
            ['GET', '/data-collection/queries/7/graphs'], ['GET', '/data-collection/queries/7/graphs/new'], ['POST', '/data-collection/queries/7/graphs/5/edit'],
            ['POST', '/data-collection/queries/7/graphs/5/delete'], ['POST', '/data-collection/queries/7/graphs/5/suggestions/graph/0/new'],
            ['POST', '/data-collection/queries/7/graphs/5/suggestions/data/1/delete'], ['GET', '/data-collection/queries/legacy?action=edit&id=7']];
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            foreach ($routes as [$method, $uri]) {
                self::assertSame($status, $this->request($method, $uri)->getStatusCode(), $method . ' ' . $uri);
            }
        }
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    public function testBulkSelectionsAreValidatedBeforeAnyRead(): void
    {
        foreach (['', '?ids=7', '?ids[]=0', '?ids[]=7x', '?ids[]=16777216', '?ids[a]=7', '?' . http_build_query(['ids' => range(1, 101)])] as $query) {
            self::assertSame(400, $this->request('GET', '/data-collection/queries/actions/delete' . $query)->getStatusCode(), $query);
        }
        self::assertSame(0, $this->reads);
        self::assertSame(404, $this->request('GET', '/data-collection/queries/actions/delete?ids[]=7&ids[]=99')->getStatusCode());
    }

    public function testDeleteConfirmsEscapesAndBlocksQueriesThatGraphsUse(): void
    {
        $page = $this->request('GET', '/data-collection/queries/actions/delete?ids[]=8&ids[]=7');
        self::assertSame(200, $page->getStatusCode());
        self::assertSame('no-store, private', $page->headers->get('Cache-Control'));
        $html = (string) $page->getContent();
        self::assertStringContainsString('Interfaces &lt;b&gt;', $html);
        self::assertStringNotContainsString('Interfaces <b>', $html);
        self::assertStringContainsString('Data Queries that are in use cannot be Deleted.', $html);
        self::assertStringNotContainsString('<button type="submit">Continue', $html);
        $free = (string) $this->request('GET', '/data-collection/queries/actions/delete?ids[]=8')->getContent();
        self::assertStringContainsString('Continue', $free);
        self::assertStringNotContainsString('in use cannot be Deleted', $free);
    }

    public function testBulkPostsNeedTheTokenAndTheSelectionTheyConfirmed(): void
    {
        $good = ['selection' => '[8]', 'revisions' => '{"8":"r8"}', '_token' => 'csrf-token'];
        foreach ([array_diff_key($good, ['_token' => 1]), ['selection' => '[7]'] + $good, ['revisions' => '{"8":1}'] + $good, ['extra' => 'x'] + $good, ['selection' => '[8'] + $good] as $fields) {
            self::assertSame(422, $this->post('/data-collection/queries/actions/delete?ids[]=8', 'data_query_action', $fields)->getStatusCode(), json_encode($fields, JSON_THROW_ON_ERROR));
        }
        self::assertSame([], $this->writes);
        $done = $this->post('/data-collection/queries/actions/delete?ids[]=8', 'data_query_action', $good);
        self::assertSame(303, $done->getStatusCode());
        self::assertSame('/data-collection/queries', $done->headers->get('Location'));
        self::assertSame(['deleteQueries', [42, [8], [8 => 'r8']]], $this->writes[0]);
        $copied = $this->post('/data-collection/queries/actions/duplicate?ids[]=8', 'data_query_action', ['name_format' => 'Copy of <dataquery_name>'] + $good);
        self::assertSame(303, $copied->getStatusCode());
        self::assertSame(['duplicateQueries', [42, [8], [8 => 'r8'], 'Copy of <dataquery_name>']], $this->writes[1]);
        foreach ([[new \InvalidArgumentException(DataQueryTemplateStore::STALE), 409], [new \InvalidArgumentException(DataQueryTemplateStore::IN_USE), 409],
            [new \InvalidArgumentException(DataQueryTemplateStore::MISSING), 404], [new \InvalidArgumentException('Enter a valid name format.'), 422],
            [new DataQueryTemplateAccessDenied(false), 403], [new \RuntimeException('lost'), 502]] as [$failure, $status]) {
            $this->failure = $failure;
            self::assertSame($status, $this->post('/data-collection/queries/actions/delete?ids[]=8', 'data_query_action', $good)->getStatusCode());
        }
    }

    public function testTheAssociationListShowsXmlStatusAndReadOnlyRows(): void
    {
        $html = (string) $this->request('GET', '/data-collection/queries/7/graphs')->getContent();
        foreach (['Successfully located XML file', 'In/Out &lt;b&gt;', '/data-collection/queries/7/graphs/5/edit', '/data-collection/queries/7/graphs/6/delete',
            '/data-collection/queries/7/graphs/new', '/data-collection/queries/7/edit', 'Mapped Graph Templates with Graphs are read only', 'Stored &lt;i&gt;'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringNotContainsString('/data-collection/queries/7/graphs/5/delete', $html);
        $this->xmlFound = false;
        $missing = (string) $this->request('GET', '/data-collection/queries/7/graphs')->getContent();
        self::assertStringContainsString('Could not locate XML file.', $missing);
        self::assertStringNotContainsString('/graphs/5/edit', $missing);
        self::assertSame(409, $this->request('GET', '/data-collection/queries/7/graphs/5/edit')->getStatusCode());
        self::assertSame(404, $this->request('GET', '/data-collection/queries/9/graphs')->getStatusCode());
        self::assertSame('', (string) $this->request('HEAD', '/data-collection/queries/7/graphs')->getContent());
    }

    public function testTheEditorShowsMappingsAndSuggestedValues(): void
    {
        $page = $this->request('GET', '/data-collection/queries/7/graphs/5/edit');
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getContent();
        foreach (['Associated Graph/Data Templates [edit: Interfaces &lt;b&gt;]', 'Data Template - Interface &lt;Traffic&gt;', 'Data Source: traffic_in', 'Data Source: ifOutOctets',
            'ifOutOctets (Bytes Out)', 'Suggested Values - Graphs', '|host_description| &lt;Title&gt;', 'data_query_change[_token]',
            '/data-collection/queries/7/graphs/5/suggestions/graph/1/down', '/data-collection/queries/7/graphs/5/suggestions/data/20/new'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        // The stored mapping is checked; the unmapped source starts on the column of its own name when one exists.
        self::assertMatchesRegularExpression('/name="data_query_graph\[mappings\]\[s20_200\]\[enabled\]"[^>]*checked/', $html);
        self::assertDoesNotMatchRegularExpression('/name="data_query_graph\[mappings\]\[s20_201\]\[enabled\]"[^>]*checked/', $html);
        // The first value of a field offers no Move Up.
        self::assertStringNotContainsString('/suggestions/graph/1/up', $html);
        self::assertSame(404, $this->request('GET', '/data-collection/queries/7/graphs/9/edit')->getStatusCode());
        $new = (string) $this->request('GET', '/data-collection/queries/7/graphs/new')->getContent();
        self::assertStringContainsString('Associated Graph/Data Templates [new]', $new);
        self::assertStringNotContainsString('Suggested Values', $new);
    }

    public function testAssociationSavesValidateBeforeTheStore(): void
    {
        $good = ['graph_template_id' => '10', 'name' => 'Traffic', 'revision' => $this->graph->revision, '_token' => 'csrf-token',
            'mappings' => ['s20_200' => ['enabled' => '1', 'field' => 'ifInOctets'], 's20_201' => ['enabled' => '1', 'field' => 'ifOutOctets']]];
        foreach ([array_diff_key($good, ['_token' => 1]), ['name' => ''] + $good, ['graph_template_id' => '11'] + $good, ['extra' => 'x'] + $good,
            ['mappings' => ['s20_200' => ['enabled' => '1', 'field' => 'nope']]] + $good, ['name' => ['x']] + $good] as $fields) {
            self::assertSame(422, $this->post('/data-collection/queries/7/graphs/5/edit', 'data_query_graph', $fields)->getStatusCode());
        }
        self::assertSame([], $this->writes);
        $saved = $this->post('/data-collection/queries/7/graphs/5/edit', 'data_query_graph', $good);
        self::assertSame(303, $saved->getStatusCode());
        self::assertSame('/data-collection/queries/7/graphs/5/edit', $saved->headers->get('Location'));
        [, [$actor, $query, $graph, $change, $revision]] = $this->writes[0];
        self::assertInstanceOf(DataQueryGraphChange::class, $change);
        self::assertSame([42, 7, 5, 'Traffic', 10, $this->graph->revision], [$actor, $query, $graph, $change->name, $change->graphTemplateId, $revision]);
        self::assertSame([[20, 200, 'ifInOctets'], [20, 201, 'ifOutOctets']], array_map(static fn(DataQueryMapping $m): array => [$m->dataTemplateId, $m->dataSourceId, $m->field], $change->mappings));
        $created = $this->post('/data-collection/queries/7/graphs/new', 'data_query_graph', ['graph_template_id' => '10', 'name' => 'New', 'revision' => '', '_token' => 'csrf-token']);
        self::assertSame('/data-collection/queries/7/graphs/12/edit', $created->headers->get('Location'));
        self::assertSame([null, null], [$this->writes[1][1][2], $this->writes[1][1][4]]);
        $this->failure = new DataQueryMappingRequired("You must select an XML output column for Data Source '%name%' and toggle the checkbox to its right", 'traffic_out');
        $refused = $this->post('/data-collection/queries/7/graphs/5/edit', 'data_query_graph', $good);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('Data Source &#039;traffic_out&#039;', (string) $refused->getContent());
        foreach ([[new \InvalidArgumentException(DataQueryTemplateStore::STALE), 409], [new \RuntimeException('x'), 502], [new DataQueryTemplateAccessDenied(false), 403]] as [$failure, $status]) {
            $this->failure = $failure;
            self::assertSame($status, $this->post('/data-collection/queries/7/graphs/5/edit', 'data_query_graph', $good)->getStatusCode());
        }
    }

    public function testDeletingAnAssociationConfirmsWithItsRevision(): void
    {
        self::assertStringContainsString('Graph Name: In/Out &lt;b&gt;', (string) $this->request('GET', '/data-collection/queries/7/graphs/5/delete')->getContent());
        self::assertSame(422, $this->post('/data-collection/queries/7/graphs/5/delete', 'data_query_change', ['revision' => 'x'])->getStatusCode());
        $done = $this->post('/data-collection/queries/7/graphs/5/delete', 'data_query_change', ['revision' => 'x', '_token' => 'csrf-token']);
        self::assertSame('/data-collection/queries/7/graphs', $done->headers->get('Location'));
        self::assertSame(['deleteGraph', [42, 7, 5, 'x']], $this->writes[0]);
        $this->failure = new \InvalidArgumentException(DataQueryTemplateStore::GRAPH_IN_USE);
        self::assertSame(409, $this->post('/data-collection/queries/7/graphs/5/delete', 'data_query_change', ['revision' => 'x', '_token' => 'csrf-token'])->getStatusCode());
        self::assertSame(404, $this->request('GET', '/data-collection/queries/7/graphs/9/delete')->getStatusCode());
    }

    public function testSuggestedValuesChangeOnlyWithAToken(): void
    {
        self::assertSame(400, $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/1/up', 'data_query_change', [])->getStatusCode());
        self::assertSame(404, $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/20/new', 'suggestion_graph', ['field' => 'a', 'text' => 'b', '_token' => 'csrf-token'])->getStatusCode());
        $empty = $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/0/new', 'suggestion_graph', ['field' => '', 'text' => 'b', '_token' => 'csrf-token']);
        self::assertSame(422, $empty->getStatusCode());
        self::assertStringContainsString('Suggested Values - Graphs', (string) $empty->getContent());
        self::assertSame([], $this->writes);
        $added = $this->post('/data-collection/queries/7/graphs/5/suggestions/data/20/new', 'suggestion_data_20', ['field' => 'name', 'text' => '|query_ifName|', '_token' => 'csrf-token']);
        self::assertSame(303, $added->getStatusCode());
        self::assertSame(['addSuggestion', [42, 7, 5, SuggestionKind::DataSource, 20, 'name', '|query_ifName|']], $this->writes[0]);
        foreach (['up' => 'moveSuggestion', 'down' => 'moveSuggestion', 'delete' => 'deleteSuggestion'] as $operation => $method) {
            self::assertSame(303, $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/1/' . $operation, 'data_query_change', ['_token' => 'csrf-token'])->getStatusCode());
            self::assertSame($method, end($this->writes)[0]);
        }
        $this->failure = new \InvalidArgumentException('Suggested value not found.');
        self::assertSame(404, $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/9/delete', 'data_query_change', ['_token' => 'csrf-token'])->getStatusCode());
    }

    public function testAnUnavailableDatabaseIsReportedAsATemporaryFailureForEveryRead(): void
    {
        $this->authorizationFailure = new \RuntimeException('policy tables unavailable');
        self::assertSame(502, $this->request('GET', '/data-collection/queries/actions/delete?ids[]=8')->getStatusCode());
        $this->authorizationFailure = null;
        foreach ([
            ['findQueries', 'GET', '/data-collection/queries/actions/delete?ids[]=8'],
            ['graphs', 'GET', '/data-collection/queries/7/graphs'],
            ['graphsUsing', 'GET', '/data-collection/queries/7/graphs/5/delete'],
            ['suggestions', 'GET', '/data-collection/queries/7/graphs/5/edit'],
        ] as [$read, $method, $uri]) {
            $this->failingReads = [$read];
            $response = $this->request($method, $uri);
            self::assertSame(502, $response->getStatusCode(), $uri);
            self::assertStringNotContainsString('database unavailable', (string) $response->getContent());
        }
        $this->failingReads = [];
        self::assertSame([], $this->writes);
    }

    public function testWriteFailuresAreReportedWithoutLeakingTheirCause(): void
    {
        $token = ['_token' => 'csrf-token'];
        $this->failure = new \RuntimeException('lost connection to the database');
        $duplicate = $this->post('/data-collection/queries/actions/duplicate?ids[]=8', 'data_query_action', ['selection' => '[8]', 'revisions' => '{"8":"r8"}', 'name_format' => '<dataquery_name> copy'] + $token);
        self::assertSame(502, $duplicate->getStatusCode());
        self::assertStringContainsString('Duplicate outcome is uncertain', (string) $duplicate->getContent());
        $delete = $this->post('/data-collection/queries/7/graphs/5/delete', 'data_query_change', ['revision' => 'x'] + $token);
        self::assertSame(502, $delete->getStatusCode());
        self::assertStringContainsString('Delete outcome is uncertain', (string) $delete->getContent());
        $add = $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/0/new', 'suggestion_graph', ['field' => 'title', 'text' => 'x'] + $token);
        self::assertStringContainsString('Save outcome is uncertain', (string) $add->getContent());
        self::assertSame(502, $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/1/up', 'data_query_change', $token)->getStatusCode());
        foreach ([$delete, $add] as $response) {
            self::assertStringNotContainsString('lost connection', (string) $response->getContent());
        }

        $this->failure = new DataQueryTemplateAccessDenied(false);
        self::assertSame(403, $this->post('/data-collection/queries/7/graphs/5/delete', 'data_query_change', ['revision' => 'x'] + $token)->getStatusCode());
        self::assertSame(403, $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/0/new', 'suggestion_graph', ['field' => 'title', 'text' => 'x'] + $token)->getStatusCode());
        self::assertSame(403, $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/1/up', 'data_query_change', $token)->getStatusCode());

        $this->failure = new \InvalidArgumentException('Enter a valid suggested value.');
        $refused = $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/0/new', 'suggestion_graph', ['field' => 'title', 'text' => 'x'] + $token);
        self::assertStringContainsString('Enter a valid suggested value.', (string) $refused->getContent());
        $this->failure = null;
        $extra = $this->post('/data-collection/queries/7/graphs/5/suggestions/graph/0/new', 'suggestion_graph', ['field' => 'title', 'text' => 'x', 'surprise' => '1'] + $token);
        self::assertStringContainsString('Unexpected fields were submitted.', (string) $extra->getContent());
        self::assertSame([], $this->writes);
    }

    public function testLegacyUrlsRedirectAndOldFormsWriteNothing(): void
    {
        foreach ([
            '' => '/data-collection/queries', '?filter=a&rows=25&sort_column=name' => '/data-collection/queries?filter=a&rows=25&sort_column=name',
            '?action=actions' => '/data-collection/queries', '?action=edit&id=7' => '/data-collection/queries/7/graphs', '?action=edit' => '/data-collection/queries/new',
            '?action=item_edit&id=5&snmp_query_id=7' => '/data-collection/queries/7/graphs/5/edit', '?action=item_edit&snmp_query_id=7' => '/data-collection/queries/7/graphs/new',
            '?action=item_remove_confirm&id=5&snmp_query_id=7' => '/data-collection/queries/7/graphs/5/delete',
        ] as $query => $location) {
            $response = $this->request('GET', '/data-collection/queries/legacy' . $query);
            self::assertSame(302, $response->getStatusCode(), $query);
            self::assertSame($location, $response->headers->get('Location'), $query);
        }
        foreach (['?action=item_edit' => 400, '?action=edit&id=x' => 400, '?action[]=edit' => 400, '?action=item_remove_dssv&id=1' => 405, '?action=remove&id=1' => 405] as $query => $status) {
            self::assertSame($status, $this->request('GET', '/data-collection/queries/legacy' . $query)->getStatusCode(), $query);
        }
        self::assertSame(409, $this->request('POST', '/data-collection/queries/legacy?action=actions')->getStatusCode());
        self::assertSame([], $this->writes);
    }

    private function store(): DataQueryTemplateStore
    {
        $store = $this->createMock(DataQueryTemplateStore::class);
        $record = function (string $method, array $arguments, mixed $result = null): mixed {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->writes[] = [$method, $arguments];
            return $result;
        };
        $read = function (string $method, mixed $result): mixed {
            if (in_array($method, $this->failingReads, true)) {
                throw new \RuntimeException('database unavailable');
            }
            return $result;
        };
        $store->method('findQueries')->willReturnCallback(function (array $ids) use ($read): array {
            $this->reads++;
            $read('findQueries', null);
            $known = [7 => new DataQueryRecord(7, 'Interfaces <b>', 2, 'r7'), 8 => new DataQueryRecord(8, 'Unused', 0, 'r8')];
            return array_intersect_key($known, array_flip($ids));
        });
        $store->method('findQuery')->willReturnCallback(function (int $id): ?array {
            $this->reads++;
            return $id === 7 ? ['id' => 7, 'name' => 'Interfaces <b>', 'description' => 'Stored <i>', 'xml_path' => 'x.xml', 'data_input_name' => null] : null;
        });
        $store->method('graphs')->willReturnCallback(fn(): array => $read('graphs', [['id' => 5, 'name' => 'In/Out <b>', 'graph_template_name' => 'Traffic', 'graphs' => 3], ['id' => 6, 'name' => 'Errors', 'graph_template_name' => null, 'graphs' => 0]]));
        $store->method('graphTemplateChoices')->willReturn([10 => 'Interface - Traffic']);
        $store->method('findGraph')->willReturnCallback(fn(int $query, int $graph): ?DataQueryGraph => $query === 7 && $graph === 5 ? $this->graph : null);
        $store->method('graphsUsing')->willReturnCallback(fn(): int => $read('graphsUsing', 0));
        $store->method('dataTemplates')->willReturn([['id' => 20, 'name' => 'Interface <Traffic>', 'sources' => [['id' => 200, 'name' => 'traffic_in'], ['id' => 201, 'name' => 'ifOutOctets']]]]);
        $store->method('suggestions')->willReturnCallback(fn(): array => $read('suggestions', ['graph' => [new Suggestion(1, 'title', '|host_description| <Title>', 1), new Suggestion(2, 'title', 'Second', 2)], 'data' => []]));
        $store->method('deleteQueries')->willReturnCallback(fn(...$arguments) => $record('deleteQueries', $arguments));
        $store->method('duplicateQueries')->willReturnCallback(fn(...$arguments): array => $record('duplicateQueries', $arguments, [9]));
        $store->method('saveGraph')->willReturnCallback(fn(...$arguments): int => $record('saveGraph', $arguments, $arguments[2] ?? 12));
        $store->method('deleteGraph')->willReturnCallback(fn(...$arguments) => $record('deleteGraph', $arguments));
        $store->method('addSuggestion')->willReturnCallback(fn(...$arguments) => $record('addSuggestion', $arguments));
        $store->method('moveSuggestion')->willReturnCallback(fn(...$arguments) => $record('moveSuggestion', $arguments));
        $store->method('deleteSuggestion')->willReturnCallback(fn(...$arguments) => $record('deleteSuggestion', $arguments));
        return $store;
    }

    private function request(string $method, string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri, $method, server: ['HTTP_ORIGIN' => 'http://localhost']));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, string $form, array $fields): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', [$form => $fields], server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
