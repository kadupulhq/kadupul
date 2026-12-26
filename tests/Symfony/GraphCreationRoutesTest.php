<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphCreationRoutes;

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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const POSTS = [
    'create' => ['/graphing/create', 'graph_creation_create', ['host_id' => '12', 'templates' => ['5']]],
    'reload' => ['/graphing/create/reload', 'graph_creation_reload', ['host_id' => '12', 'query_id' => '1']],
    'preference' => ['/graphing/create/preferences', 'graph_creation_preference', ['host_id' => '12', 'rows' => '25', 'graph_type' => '-1']],
];

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->requirePrompt = false;
    $this->creations = [];
    $this->reloads = [];
    $this->preferences = [];
    $this->accessFailure = null;
    $this->catalogFailure = null;
    $this->writeFailure = null;
    $this->reloading = true;
    $this->catalogReads = [];
    $this->sessionReads = PHP_INT_MAX;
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
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('catalog escapes content and supports two step creation reload and preferences', function (): void {
    $get = request('GET', '/graphing/create?host_id=12');
    expect($get->getStatusCode())->toBe(200);
    $html = (string) $get->getContent();
    expect($html)->toContain('Core &lt;script&gt;')
        ->toContain('eth0 &lt;b&gt;');
    foreach (['created=2' => 'Created 2 Graph(s).', 'reloaded=1' => 'Data Query reloaded.', 'saved=1' => 'Default Settings Saved'] as $done => $message) {
        expect((string) request('GET', '/graphing/create?host_id=12&' . $done)->getContent())->toContain('<p><output>' . $message . '</output></p>');
    }

    preg_match('/action="\/graphing\/create\?host_id=12">\s*<input type="hidden" name="_token" value="([^"]+)"/', $html, $createToken);
    expect($createToken[1] ?? '')->not->toBeEmpty();

    $this->requirePrompt = true;
    $step1 = request('POST', '/graphing/create?host_id=12', [
        '_token' => $createToken[1],
        'host_id' => '12',
        'cg_g' => '5',
        'queries' => ['1' => ['0123456789abcdef0123456789abcdef']],
        'sgg' => ['1' => '13'],
    ]);
    expect($step1->getStatusCode())->toBe(200);
    $form = \Dom\HTMLDocument::createFromString((string) $step1->getContent(), LIBXML_NOERROR)->querySelector('form');
    $sent = [];
    foreach ($form->querySelectorAll('[name^="overrides["]') as $control) {
        $sent[] = [$control->getAttribute('name'), $control->getAttribute('type') ?? 'select', $control->getAttribute('type') === null ? $control->querySelector('option[selected]')->textContent : $control->getAttribute('value'), $control->hasAttribute('checked')];
    }
    // A cleared box sends the empty value ahead of it, so the user can clear what the template has.
    expect($sent)->toBe([
        ['overrides[g_0_5_title]', 'text', 'Custom "Ping"', false],
        ['overrides[gi_0_5_8_color_id]', 'select', 'Red <b>', false],
        ['overrides[g_0_5_auto_scale]', 'hidden', '', false], ['overrides[g_0_5_auto_scale]', 'checkbox', 'on', true],
        ['overrides[d_0_5_3_active]', 'hidden', '', false], ['overrides[d_0_5_3_active]', 'checkbox', 'on', false],
        ['overrides[c_0_5_3_6]', 'password', null, false], ['overrides[c_0_5_3_7]', 'password', null, false],
    ]);
    // Only the credential that the template has can be kept.
    expect(array_column(array_map(static fn(\Dom\Element $hint): array => [$hint->id, $hint->textContent], iterator_to_array($form->querySelectorAll('small'))), 1, 0))->toBe(['stored_c_0_5_3_6' => 'Leave blank to keep the stored value.'])
        ->and($form->querySelector('#override_c_0_5_3_6')->getAttribute('aria-describedby'))->toBe('stored_c_0_5_3_6')
        ->and($form->querySelector('#override_g_0_5_title')->getAttribute('maxlength'))->toBe('255');

    $step2 = request('POST', '/graphing/create', [
        '_token' => $createToken[1],
        'host_id' => '12',
        'overrides_submitted' => '1',
        'templates' => ['5'],
        'overrides' => ['g_0_5_title' => 'Ping Router'],
    ]);
    expect($step2->getStatusCode())->toBe(303)
        ->and($step2->headers->get('Location'))->toBe('/graphing/create?host_id=12&created=2');

    preg_match('/action="\/graphing\/create\/reload"[^>]*>\s*<input type="hidden" name="_token" value="([^"]+)"/', $html, $reloadToken);
    $reload = request('POST', '/graphing/create/reload', [
        '_token' => $reloadToken[1],
        'host_id' => '12',
        'query_id' => '1',
    ]);
    expect([$reload->getStatusCode(), $reload->headers->get('Location')])->toBe([303, '/graphing/create?host_id=12&reloaded=1'])
        ->and($this->reloads)->toBe([[12, 1]]);
    // A device that is down or disabled is not asked, and nothing says that it was.
    $this->reloading = false;
    expect(submit('reload')->headers->get('Location'))->toBe('/graphing/create?host_id=12');

    preg_match('/action="\/graphing\/create\/preferences"[^>]*>\s*<input type="hidden" name="_token" value="([^"]+)"/', $html, $prefToken);
    $pref = request('POST', '/graphing/create/preferences', [
        '_token' => $prefToken[1],
        'host_id' => '12',
        'rows' => '25',
        'graph_type' => '-1',
    ]);
    expect($pref->getStatusCode())->toBe(303)
        ->and(array_column($this->preferences, 'settings'))->toBe([['num_rows_table' => 25, 'graph_type' => -1]]);
    // The page size of the installation is chosen by the worker, which knows it.
    expect(request('POST', '/graphing/create/preferences', ['_token' => $prefToken[1], 'host_id' => '12', 'rows' => '-1', 'graph_type' => '1'])->getStatusCode())->toBe(303)
        ->and([$this->preferences[1]->settings, $this->preferences[1]->query, $this->preferences[1]->item])->toBe([['num_rows_table' => -1, 'graph_type' => 1], 1, null]);
    foreach ([['rows' => '24', 'graph_type' => '-1'], ['rows' => '25', 'graph_type' => '0'], ['rows' => ['25'], 'graph_type' => '-1']] as $invalid) {
        expect(request('POST', '/graphing/create/preferences', $invalid + ['_token' => $prefToken[1], 'host_id' => '12'])->getStatusCode())->toBe(422);
    }
    expect($this->preferences)->toHaveCount(2);
});

test('an unknown parameter is ignored whatever its name', function (): void {
    foreach (['1=x', '1[]=x', 'other=x', 'page=x', 'page0=1'] as $parameter) {
        expect(request('GET', "/graphing/create?host_id=12&$parameter")->getStatusCode())->toBe(200, $parameter);
    }
});

test('each page of a data query is reached and keeps the filters', function (): void {
    $page = \Dom\HTMLDocument::createFromString((string) request('GET', '/graphing/create?host_id=12&page1=2')->getContent(), LIBXML_NOERROR);
    $links = [];
    foreach ($page->querySelectorAll('nav a[rel]') as $link) {
        parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $links[$link->getAttribute('rel')]);
    }
    $filters = ['host_id' => '12', 'graph_type' => '-2', 'filter' => '', 'rows' => '-1'];
    expect($links)->toBe(['prev' => $filters + ['page1' => '1'], 'next' => $filters + ['page1' => '3']])
        ->and(request('GET', '/graphing/create?' . http_build_query($links['next']))->getStatusCode())->toBe(200);
});

test('the graph type selected for a data query becomes its default', function (): void {
    $page = \Dom\HTMLDocument::createFromString((string) request('GET', '/graphing/create?host_id=12')->getContent(), LIBXML_NOERROR);
    $button = $page->querySelector('button[name=default_query]');
    $form = $button->closest('form');
    $select = $form->querySelector('select[name="sgg[1]"]');
    expect([$button->getAttribute('value'), $form->getAttribute('method'), $select->querySelector('option[selected]')->getAttribute('value')])->toBe(['1', 'post', '13']);

    // The Enter key uses the first button of a form.
    expect($form->querySelector('button')->hasAttribute('name'))->toBeFalse();

    $send = fn(array $post): Response => request('POST', $form->getAttribute('action'), $post + ['_token' => $form->querySelector('[name=_token]')->getAttribute('value'), 'host_id' => '12', 'queries' => ['1' => ['0123456789abcdef0123456789abcdef']]]);
    $saved = $send(['default_query' => '1', 'sgg' => ['1' => '14']]);
    expect([$saved->getStatusCode(), $saved->headers->get('Location')])->toBe([303, '/graphing/create?host_id=12&saved=1'])
        ->and([$this->preferences[0]->settings, $this->preferences[0]->query, $this->preferences[0]->item])->toBe([['default_sgg_1' => 14], 1, 14]);
    foreach ([['default_query' => '1'], ['default_query' => ['1'], 'sgg' => ['1' => '14']], ['default_query' => '2', 'sgg' => ['1' => '14']], ['default_query' => '1', 'sgg' => '14']] as $invalid) {
        expect($send($invalid)->getStatusCode())->toBe(422);
    }
    expect($this->preferences)->toHaveCount(1);
    // The button creates nothing, whatever is ticked.
    expect($this->creations)->toBe([]);
});

test('a refused device falls back to the default and a missing one creates nothing', function (): void {
    $refused = request('GET', '/graphing/create?host_id=13');
    expect($refused->getStatusCode())->toBe(200)
        ->and((string) $refused->getContent())->toContain('Access denied.')
        ->and((string) $refused->getContent())->toContain('Core &lt;script&gt;');

    preg_match('/action="\/graphing\/create(?:\?host_id=12)?">\s*<input type="hidden" name="_token" value="([^"]+)"/', (string) $refused->getContent(), $token);
    $omitted = request('POST', '/graphing/create', ['_token' => $token[1], 'templates' => ['5']]);
    expect($omitted->getStatusCode())->toBe(422)
        ->and($this->creations)->toBe([]);
});

test('legacy graphs new redirects get and refuses post with 409', function (): void {
    $redir = request('GET', '/graphing/create/legacy?host_id=12&graph_type=-1');
    expect($redir->getStatusCode())->toBe(302)
        ->and($redir->headers->get('Location'))->toBe('/graphing/create?host_id=12&graph_type=-1');

    $clear = request('GET', '/graphing/create/legacy?clear=true&filter=eth');
    expect($clear->getStatusCode())->toBe(302)
        ->and($clear->headers->get('Location'))->toBe('/graphing/create');

    expect(request('POST', '/graphing/create/legacy')->getStatusCode())->toBe(409);
});

dataset('page refusals', function (): iterable {
    yield 'session ended' => [new AggregateTemplateAccessDenied(true), PHP_INT_MAX, 401];
    yield 'not permitted' => [new AggregateTemplateAccessDenied(false), PHP_INT_MAX, 403];
    yield 'permission check unavailable' => [new \RuntimeException('private database detail'), PHP_INT_MAX, 503];
    // The route's realm check saw the session; the page no longer does.
    yield 'session gone after the route check' => [null, 1, 401];
});

test('the pages own permission check stops reads and changes', function (?\Throwable $refusal, int $sessionReads, int $status): void {
    $this->accessFailure = $refusal;

    foreach (['page' => ['/graphing/create', null, []]] + POSTS as $case => [$path, $token, $fields]) {
        $this->sessionReads = $sessionReads;
        $response = $token === null ? request('GET', $path) : submit($case);
        expect($response->getStatusCode())->toBe($status, $case)
            ->and((string) $response->getContent())->not->toInclude('private database detail', $case);
    }
    expect([$this->catalogReads, $this->creations, $this->reloads, $this->preferences])->toBe([[], [], [], []]);
})->with('page refusals');

dataset('malformed queries', function (): iterable {
    yield 'device' => ['host_id=abc'];
    yield 'graph type' => ['graph_type=abc'];
    yield 'graph type beyond the column' => ['graph_type=9999999999'];
    yield 'search' => ['filter[]=eth'];
    yield 'page size' => ['rows=17'];
    yield 'query page' => ['page1=0'];
});

test('a malformed catalog query is refused before anything is read', function (string $query): void {
    $response = request('GET', '/graphing/create?' . $query);

    expect($response->getStatusCode())->toBe(400)
        ->and($response->getContent())->toBe('Invalid New Graphs request.')
        ->and($this->catalogReads)->toBe([]);
})->with('malformed queries');

test('numbers that arrive as numbers are read like their text', function (): void {
    $request = Request::create('/graphing/create');
    $request->query->add(['host_id' => 12, 'graph_type' => -1, 'rows' => 25, 'page1' => 2]);

    expect($this->kernel->handle($request)->getStatusCode())->toBe(200)
        ->and($this->catalogReads)->toBe([[12, -1, '', 25, [1 => 2]]]);
});

test('a catalog that cannot be read is not shown', function (): void {
    foreach ([
        [new \RuntimeException('private database detail'), '?host_id=12', 503],
        [new AggregateTemplateAccessDenied(true), '?host_id=12', 401],
        // With no device asked for there is nothing to fall back to.
        [new AggregateTemplateAccessDenied(false), '', 403],
    ] as [$failure, $query, $status]) {
        $this->catalogFailure = $failure;
        $response = request('GET', '/graphing/create' . $query);
        expect($response->getStatusCode())->toBe($status, $query)
            ->and((string) $response->getContent())->not->toContain('private database detail')
            ->and($response->headers->get('Retry-After'))->toBe($status === 503 ? '30' : null);
    }
});

test('only complete selections reach the worker', function (): void {
    $index = '0123456789abcdef0123456789abcdef';
    $response = submit('create', [
        'templates' => ['5', '0', 'x'],
        'queries' => ['1' => [$index, 'not an index'], '2' => 'not a list', 'x' => [$index], '3' => [$index], '4' => ['short']],
        'sgg' => ['1' => 13, '2' => '13', '4' => '13'],
    ]);

    expect($response->getStatusCode())->toBe(303)
        ->and($this->creations)->toBe([[12, [5], [1 => ['graph_type_id' => 13, 'indexes' => [$index]]], [], false]]);
});

test('refused values are asked for again with the answers', function (): void {
    $this->writeFailure = new GraphValuesRejected('Unable to create Graphs with the submitted values.', array_map(static fn(array $prompt): array => $prompt + ['choices' => [], 'max_length' => null, 'stored' => false], [
        ['key' => 'g_0_5_title', 'label' => 'Graph Title', 'kind' => 'text', 'value' => 'Chosen'],
        ['key' => 'c_0_5_3_4', 'label' => 'Path <b>', 'kind' => 'text', 'value' => 'no path'],
        ['key' => 'c_0_5_3_6', 'label' => 'Community', 'kind' => 'credential', 'value' => '', 'stored' => true],
        ['key' => 'c_0_5_3_7', 'label' => 'Password', 'kind' => 'credential', 'value' => '', 'stored' => true],
    ]), ['c_0_5_3_4'], ['c_0_5_3_6']);

    $response = submit('create', ['overrides_submitted' => '1', 'templates' => ['5'], 'overrides' => ['c_0_5_3_4' => 'no path', 'c_0_5_3_6' => 'SECRET 1']]);

    expect($response->getStatusCode())->toBe(422)
        ->and((string) $response->getContent())->not->toContain('SECRET');
    $page = \Dom\HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
    expect($page->querySelector('[role="alert"]')->textContent)->toBe('Unable to create Graphs with the submitted values.Path <b>')
        ->and(array_map(
            static fn(\Dom\Element $field): array => [$field->id, $field->getAttribute('value'), $field->getAttribute('aria-invalid')],
            iterator_to_array($page->querySelectorAll('[id^="override_"]')),
        ))->toBe([['override_g_0_5_title', 'Chosen', null], ['override_c_0_5_3_4', 'no path', 'true'], ['override_c_0_5_3_6', null, null], ['override_c_0_5_3_7', null, null]]);
    // The credential that was typed cannot be left blank now, which would keep the one of the template.
    expect([
        array_map(static fn(\Dom\Element $field): string => $field->id, iterator_to_array($page->querySelectorAll('[id^="override_"][required]'))),
        array_map(static fn(\Dom\Element $hint): string => $hint->id, iterator_to_array($page->querySelectorAll('[id^="stored_"]'))),
    ])->toBe([['override_c_0_5_3_6'], ['stored_c_0_5_3_7']]);
    // The form creates the same selection once the values are right.
    expect(array_map(static fn(\Dom\Element $field): ?string => $field->getAttribute('value'), iterator_to_array($page->querySelectorAll('[name="templates[]"]'))))->toBe(['5']);
});

dataset('refused changes', function (): iterable {
    $broken = new \RuntimeException('private database detail');
    foreach (array_keys(POSTS) as $change) {
        yield "$change: session ended" => [$change, new AggregateTemplateAccessDenied(true), 401, 'Access denied.'];
        yield "$change: not permitted" => [$change, new AggregateTemplateAccessDenied(false), 403, 'Access denied.'];
    }
    yield 'create: refused' => ['create', new GraphRejected('Choose one of the offered values.'), 422, 'Choose one of the offered values.'];
    yield 'create: unknown outcome' => ['create', $broken, 502, 'Graph creation outcome is uncertain. Reload before retrying.'];
    yield 'reload: unknown query' => ['reload', new GraphNotFound('Data Query not found.'), 404, 'Data Query not found.'];
    yield 'reload: unknown outcome' => ['reload', $broken, 502, 'Action outcome is uncertain. Reload before retrying.'];
    yield 'preference: refused' => ['preference', new GraphRejected('Choose one of the offered values.'), 422, 'Choose one of the offered values.'];
    yield 'preference: unknown outcome' => ['preference', $broken, 502, 'Save outcome is uncertain. Reload before retrying.'];
});

test('a refused or failed change says why', function (string $change, \Throwable $failure, int $status, string $message): void {
    $this->writeFailure = $failure;

    $response = submit($change);

    expect($response->getStatusCode())->toBe($status)
        ->and((string) $response->getContent())->toContain($message)
        ->and((string) $response->getContent())->not->toContain('private database detail')
        ->and($response->headers->get('Location'))->toBeNull();
})->with('refused changes');

dataset('malformed changes', function (): iterable {
    yield 'create without a token' => ['create', ['_token' => null]];
    yield 'reload without a device' => ['reload', ['host_id' => '0']];
    yield 'reload of no query' => ['reload', ['query_id' => 'x']];
    yield 'preference without a token' => ['preference', ['_token' => 'forged']];
    yield 'default graph type of no query' => ['create', ['default_query' => 'x', 'sgg' => ['1' => '14']]];
    yield 'preference page size' => ['preference', ['rows' => 'many']];
});

test('a malformed change is not made', function (string $change, array $fields): void {
    $response = submit($change, $fields);

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getContent())->toBe('Invalid New Graphs request.')
        ->and([$this->creations, $this->reloads, $this->preferences])->toBe([[], [], []]);
})->with('malformed changes');

test('a query graph type choice is saved for that query', function (): void {
    $response = submit('create', ['default_query' => 1, 'sgg' => [1 => '14']]);

    expect($response->headers->get('Location'))->toBe('/graphing/create?host_id=12&saved=1')
        ->and($this->preferences)->toEqual([GraphCreationPreference::query(1, 14)]);
});

/** @param array<string, mixed> $fields replaces the fields of a valid change */
function submit(string $change, array $fields = []): Response
{
    [$path, $token, $valid] = POSTS[$change];

    return request('POST', $path, $fields + ['_token' => 'csrf-token'] + $valid);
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
