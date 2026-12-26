<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AggregateGraphRoutes;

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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->conflict = false;
    $this->regenerationFails = false;
    $this->migrationNotice = null;
    $this->accessFailure = null;
    $this->failure = null;
    $this->applyFailure = null;
    $this->snapshot = [];
    $this->settings = ['graph_type' => 50, 'total' => 2, 'total_type' => 1, 'order_type' => 1];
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
            'revision' => REVISION,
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
            $graphs[] = ['id' => $gid, 'title' => 'Graph #' . $gid . ' <x>', 'revision' => REVISION];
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
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests are refused', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        expect(get('/graphing/aggregates')->getStatusCode())->toBe($status)
            ->and(get('/graphing/aggregates/42/edit')->getStatusCode())->toBe($status)
            ->and(get('/graphing/aggregates/actions/delete?ids[]=42')->getStatusCode())->toBe($status)
            ->and(get('/management/aggregate-graphs/legacy')->getStatusCode())->toBe($status);
    }
});

test('list and editor tabs escape output and validate filters', function (): void {
    $list = get('/graphing/aggregates?template_id=2&rows=25');
    expect($list->getStatusCode())->toBe(200);
    $listHtml = (string) $list->getContent();
    expect($listHtml)->toContain('Core Aggregate &lt;script&gt;')
        ->toContain('Traffic &lt;x&gt;')
        ->not->toContain('<script>')
        ->and(get('/graphing/aggregates?rows=999')->getStatusCode())->toBe(400);

    // Details tab
    $details = get('/graphing/aggregates/42/edit?saved=1');
    expect($details->getStatusCode())->toBe(200);
    $detailsHtml = (string) $details->getContent();
    expect($detailsHtml)->toContain('<output>Aggregate Graph saved.</output>')
        ->and((string) get('/graphing/aggregates/42/edit?saved=unchanged')->getContent())->toContain('<output>Nothing changed, so nothing was saved.</output>')
        ->and($detailsHtml)->toContain('Inbound &lt;in&gt;');

    // Items tab escapes hostile rfilter attribute and member titles (GHSA-cfhh / GHSA-fwh3)
    $hostileFilter = '"><script>alert(1)</script>';
    $items = get('/graphing/aggregates/42/edit?tab=items&matching=0&rfilter=' . rawurlencode($hostileFilter));
    expect($items->getStatusCode())->toBe(200);
    $itemsHtml = (string) $items->getContent();
    expect($itemsHtml)->toContain('sw01 - Gi0/1 &lt;b&gt;')
        ->not->toContain('<script>alert(1)</script>');
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML($itemsHtml))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($xpath->query('//input[@id="rfilter"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue)->toBe($hostileFilter)
        ->and($xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length)->toBe(0);

    // The worker decides which expression it can search for, so an escaped slash gets there.
    expect(get('/graphing/aggregates/42/edit?tab=items&rfilter=' . rawurlencode('a\/b'))->getStatusCode())->toBe(200);
    // The worker refuses the first; the page refuses the second without asking it.
    foreach (['a*{*', "a\0"] as $search) {
        $refused = get('/graphing/aggregates/42/edit?tab=items&rfilter=' . rawurlencode($search));
        expect([$refused->getStatusCode(), $refused->getContent()])->toBe([400, 'Invalid list filters.'], $search);
    }

    // Preview tab with debug output
    $preview = get('/graphing/aggregates/42/edit?tab=preview&debug=1');
    expect($preview->getStatusCode())->toBe(200)
        ->and((string) $preview->getContent())->toContain('/usr/bin/rrdtool graph -')
        ->and((string) $preview->getContent())->toContain('graph_image.php?action=edit&amp;disable_cache=1&amp;local_graph_id=42');

    // Permission and not-found checks
    expect(get('/graphing/aggregates/403/edit')->getStatusCode())->toBe(403)
        ->and(get('/graphing/aggregates/999/edit')->getStatusCode())->toBe(404)
        ->and(get('/graphing/aggregates/42/edit?tab=unknown')->getStatusCode())->toBe(400)
        ->and(post('/graphing/aggregates/42/edit?tab=items', [])->getStatusCode())->toBe(405);
});

test('saving details validates items staleness and regeneration failure', function (): void {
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
            'revision' => REVISION,
            '_token' => 'csrf-token',
        ],
    ];

    $saved = post('/graphing/aggregates/42/edit', $validPayload);
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/graphing/aggregates/42/edit?saved=1')
        ->and($this->saves)->toHaveCount(1)
        ->and($this->saves[0][1]->titleFormat)->toBe('Updated Aggregate');

    // Both skip and total ticked -> 422
    $bothTicked = $validPayload;
    $bothTicked['aggregate_graph_edit']['items']['70']['skip'] = '1';
    expect(post('/graphing/aggregates/42/edit', $bothTicked)->getStatusCode())->toBe(422);

    // Stale revision -> 409
    $this->conflict = true;
    expect(post('/graphing/aggregates/42/edit', $validPayload)->getStatusCode())->toBe(409);
    $this->conflict = false;

    // Regeneration failure -> 502
    $this->regenerationFails = true;
    $failed = post('/graphing/aggregates/42/edit', $validPayload);
    expect($failed->getStatusCode())->toBe(502)
        ->and((string) $failed->getContent())->toContain('could not be regenerated, so nothing was saved');
    $this->regenerationFails = false;
});

test('bulk and member actions confirm and apply', function (): void {
    expect(get('/graphing/aggregates/actions/delete')->getStatusCode())->toBe(400)
        ->and(get('/graphing/aggregates/actions/associate?ids[]=101')->getStatusCode())->toBe(400)
        ->and(get('/graphing/aggregates/actions/associate?ids[]=101&aggregate_id=bad')->getStatusCode())->toBe(400)
        ->and(get('/graphing/aggregates/actions/delete?ids[]=403')->getStatusCode())->toBe(403)
        ->and(get('/graphing/aggregates/actions/delete?ids[]=999')->getStatusCode())->toBe(404);

    // Confirmation page escapes graph titles
    $confirm = get('/graphing/aggregates/actions/place-on-tree?ids[]=42');
    expect($confirm->getStatusCode())->toBe(200)
        ->and((string) $confirm->getContent())->toContain('Graph #42 &lt;x&gt;')
        ->and((string) $confirm->getContent())->toContain('Core Tree: - Branch');

    // Blocked migration hides Continue button and rejects POST
    $this->migrationNotice = 'The selected Aggregate Graphs represent elements from more than one Graph Template.';
    $blocked = get('/graphing/aggregates/actions/migrate-template?ids[]=42');
    expect($blocked->getStatusCode())->toBe(200)
        ->and((string) $blocked->getContent())->not->toContain('<button type="submit">Continue</button>');
    $this->migrationNotice = null;

    // Apply delete -> redirects to list
    $deleted = post('/graphing/aggregates/actions/delete?ids[]=42', [
        'aggregate_graph_action' => [
            'selection' => '[42]',
            'revisions' => json_encode(['42' => REVISION], JSON_THROW_ON_ERROR),
            '_token' => 'csrf-token',
        ],
    ]);
    expect($deleted->getStatusCode())->toBe(303)
        ->and($deleted->headers->get('Location'))->toBe('/graphing/aggregates');

    // Apply associate -> redirects to aggregate's items tab
    $associated = post('/graphing/aggregates/actions/associate?ids[]=102&aggregate_id=42', [
        'aggregate_graph_action' => [
            'selection' => '[102]',
            'revisions' => json_encode(['102' => REVISION], JSON_THROW_ON_ERROR),
            '_token' => 'csrf-token',
        ],
    ]);
    expect($associated->getStatusCode())->toBe(303)
        ->and($associated->headers->get('Location'))->toBe('/graphing/aggregates/42/edit?tab=items')
        ->and($this->applied[1][0])->toBe('associate')
        ->and($this->applied[1][2]['aggregate_id'])->toBe(42);
});

test('legacy aggregate graphs endpoint redirects gets and expires posts', function (): void {
    expect(get('/management/aggregate-graphs/legacy?filter=core&template_id=2&rows=50')->headers->get('Location'))->toBe('/graphing/aggregates?filter=core&template_id=2&rows=50')
        ->and(get('/management/aggregate-graphs/legacy?clear=1&filter=core')->headers->get('Location'))->toBe('/graphing/aggregates')
        ->and(get('/management/aggregate-graphs/legacy?action=edit&id=42&tab=items')->headers->get('Location'))->toBe('/graphing/aggregates/42/edit?tab=items')
        ->and(get('/management/aggregate-graphs/legacy?action=edit')->getStatusCode())->toBe(400)
        ->and(get('/management/aggregate-graphs/legacy?action=actions')->getStatusCode())->toBe(405)
        ->and(post('/management/aggregate-graphs/legacy', ['action' => 'save'])->getStatusCode())->toBe(409);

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
});

dataset('changes', function (): iterable {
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
        'revision' => REVISION,
    ]];
    yield 'bulk action' => ['/graphing/aggregates/actions/delete?ids[]=42', 'aggregate_graph_action', [
        'selection' => '[42]',
        'revisions' => '{"42":"' . REVISION . '"}',
    ]];
});

test('a change with a missing or wrong token is refused', function (string $path, string $form, array $fields): void {
    foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
        expect(post($path, [$form => $fields + $token])->getStatusCode())->toBe(422, $case)
            ->and(count($this->saves) + count($this->applied))->toBe(0, $case);
    }
    // With its token the same request is a change, so the token alone was refused above.
    expect(post($path, [$form => $fields + ['_token' => 'csrf-token']])->getStatusCode())->toBe(303)
        ->and(count($this->saves) + count($this->applied))->toBe(1);
})->with('changes');

dataset('editor refusals', function (): iterable {
    yield 'session ended' => [new AggregateTemplateAccessDenied(true), 401];
    yield 'not permitted' => [new AggregateTemplateAccessDenied(false), 403];
    yield 'permission check unavailable' => [new \RuntimeException('private database detail'), 503];
});

test('the editors own permission check stops every page', function (\Throwable $refusal, int $status): void {
    $this->accessFailure = $refusal;

    foreach (['/graphing/aggregates', '/graphing/aggregates/42/edit', '/graphing/aggregates/actions/delete?ids[]=42'] as $path) {
        $response = get($path);
        expect($response->getStatusCode())->toBe($status, $path)
            ->and((string) $response->getContent())->not->toInclude('private database detail', $path)
            ->and((string) $response->getContent())->not->toInclude('Core Aggregate', $path);
    }
})->with('editor refusals');

test('a list that cannot be read is reported as unavailable', function (): void {
    $this->failure = new \RuntimeException('private database detail');

    $response = get('/graphing/aggregates');

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('30')
        ->and($response->getContent())->toBe('Unable to load Aggregate Graphs. Reload before retrying.');
});

dataset('refused editor requests', function (): iterable {
    yield 'id beyond the column' => ['/graphing/aggregates/4294967296/edit', 404, 'Aggregate Graph not found.'];
    yield 'debug switch' => ['/graphing/aggregates/42/edit?debug=2', 400, 'Invalid Aggregate Graph request.'];
    yield 'item filter' => ['/graphing/aggregates/42/edit?tab=items&matching=perhaps', 400, 'Invalid list filters.'];
    yield 'item sort' => ['/graphing/aggregates/42/edit?tab=items&sort_column=password', 400, 'Invalid list filters.'];
});

test('the editor refuses a query it did not offer', function (string $path, int $status, string $message): void {
    $response = get($path);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getContent())->toBe($message);
})->with('refused editor requests');

test('a setting no longer offered stays selected', function (): void {
    $this->settings['graph_type'] = 99;

    $editor = xpath(get('/graphing/aggregates/42/edit'));

    expect($editor->evaluate('string(//select[@name="aggregate_graph_edit[graph_type]"]/option[@selected]/@value)'))->toBe('99');
});

test('a selection the gateway cannot use is not confirmed', function (): void {
    $this->failure = new \InvalidArgumentException('private detail');
    $invalid = get('/graphing/aggregates/actions/delete?ids[]=42');
    expect($invalid->getStatusCode())->toBe(400)
        ->and($invalid->getContent())->toBe('Invalid graph selection.');

    // Fewer graphs came back than were selected, so the confirmation would name the wrong set.
    $this->failure = null;
    $this->snapshot = ['graphs' => [['id' => 42, 'title' => 'Only one', 'revision' => REVISION]]];
    expect(get('/graphing/aggregates/actions/delete?ids[]=42&ids[]=43')->getStatusCode())->toBe(503);
});

dataset('blocked actions', function (): iterable {
    yield 'no reports' => ['add-to-report', ['reports' => []], 'You currently have no reports defined.'];
    yield 'no trees' => ['place-on-tree', ['trees' => []], 'No permitted trees are available.'];
    yield 'mixed templates' => ['migrate-template', ['aggregate_templates' => [], 'migration_notice' => 'More than one Graph Template.'], 'More than one Graph Template.'];
});

test('an action with nothing to act on is explained and not applied', function (string $operation, array $snapshot, string $message): void {
    $this->snapshot = $snapshot;
    $path = '/graphing/aggregates/actions/' . $operation . '?ids[]=42';

    $shown = get($path);
    expect($shown->getStatusCode())->toBe(200)
        ->and((string) $shown->getContent())->toContain($message)
        ->and(xpath($shown)->query('//button[@type="submit"]')->length)->toBe(0);

    $posted = confirm($path, [42]);
    expect($posted->getStatusCode())->toBe(422)
        ->and((string) $posted->getContent())->toContain($message)
        ->and($this->applied)->toBe([]);
})->with('blocked actions');

test('confirmations start from the offered defaults', function (): void {
    $combine = xpath(get('/graphing/aggregates/actions/combine?ids[]=42'));
    expect($combine->evaluate('string(//input[@name="aggregate_graph_action[aggregate_name]"]/@value)'))->toBe('New Aggregate');

    $this->snapshot = ['timespans' => [['value' => '1', 'label' => 'Last Hour'], ['value' => '9', 'label' => 'Last Week']], 'default_timespan' => '9'];
    $report = xpath(get('/graphing/aggregates/actions/add-to-report?ids[]=42'));
    expect($report->evaluate('string(//select[@name="aggregate_graph_action[timespan]"]/option[@selected]/@value)'))->toBe('9');

    // A row the gateway could not describe is left out rather than offered.
    $this->snapshot = ['trees' => [
        'not a tree',
        ['id' => 6, 'name' => 'Core Tree', 'branches' => [['id' => 0, 'label' => '[Root]']]],
        ['id' => 7, 'name' => 'Edge Tree', 'branches' => [['id' => 0, 'label' => '[Root]']]],
    ]];
    foreach (['' => '6', '&tree_id=7' => '7'] as $query => $tree) {
        $page = xpath(get('/graphing/aggregates/actions/place-on-tree?ids[]=42' . $query));
        expect($page->query('//select[@name="aggregate_graph_action[tree_id]"]/option')->length)->toBe(2, $query)
            ->and($page->evaluate('string(//select[@name="aggregate_graph_action[tree_id]"]/option[@selected]/@value)'))->toBe($tree, $query)
            ->and($page->evaluate('string(//select[@name="aggregate_graph_action[tree_item_id]"]/option[@selected]/@value)'))->toBe($tree . ':0', $query);
    }

    $associate = xpath(get('/graphing/aggregates/actions/associate?ids[]=102&aggregate_id=42'));
    expect($associate->query('//a[@href="/graphing/aggregates/42/edit?tab=items"]')->length)->toBe(1);
});

dataset('confirmed actions', function (): iterable {
    yield 'combine' => ['combine', ['aggregate_name' => 'All uplinks'], ['aggregate_name' => 'All uplinks']];
    yield 'migrate' => ['migrate-template', ['aggregate_template_id' => '2'], ['aggregate_template_id' => 2]];
    yield 'report' => ['add-to-report', ['report_id' => '4', 'timespan' => '7', 'align' => '1'], ['report_id' => 4, 'timespan' => 7, 'align' => 1]];
    // The branch names its own tree, which wins over a tree chosen before the branch.
    yield 'tree' => ['place-on-tree', ['tree_id' => '6', 'tree_item_id' => '7:8'], ['tree_id' => 7, 'tree_item_id' => 8]];
});

test('a confirmed action sends the chosen values', function (string $operation, array $fields, array $options): void {
    $this->snapshot = ['trees' => [
        ['id' => 6, 'name' => 'Core Tree', 'branches' => [['id' => 0, 'label' => '[Root]']]],
        ['id' => 7, 'name' => 'Edge Tree', 'branches' => [['id' => 8, 'label' => '- Branch']]],
    ]];

    $response = confirm('/graphing/aggregates/actions/' . $operation . '?ids[]=42', [42], $fields);

    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe('/graphing/aggregates')
        ->and($this->applied)->toBe([[$operation, [42 => REVISION], ['aggregate_id' => 0] + $options]]);
})->with('confirmed actions');

dataset('refused actions', function (): iterable {
    yield 'regeneration failed' => [new AggregateTemplateRegenerationFailed(), 502, 'Aggregate graph regeneration failed, so no changes were saved. Try again.'];
    yield 'changed since shown' => [new \InvalidArgumentException('One or more selected graphs changed since you opened this confirmation. Review the selection again.'), 409, 'changed since you opened this confirmation'];
    yield 'not applicable' => [new \InvalidArgumentException('Select at least one graph.'), 422, 'Select at least one graph.'];
    yield 'refused by a rule' => [new \Kadupul\Graphing\Domain\AggregateTemplateRejected('Choose one of the offered values.'), 422, 'Choose one of the offered values.'];
    yield 'conflict' => [new AggregateTemplateConflict(), 409, 'changed since you opened this confirmation'];
    yield 'unknown outcome' => [new \RuntimeException('private detail'), 502, 'Operation outcome is uncertain. Reload before retrying.'];
});

test('a refused action keeps the confirmation and says why', function (\Throwable $failure, int $status, string $message): void {
    // The selection is still read for the page; only the change fails.
    $response = confirm('/graphing/aggregates/actions/delete?ids[]=42', [42], [], $failure);

    expect($response->getStatusCode())->toBe($status)
        ->and((string) $response->getContent())->toContain($message)
        ->and((string) $response->getContent())->toContain('Graph #42')
        ->and((string) $response->getContent())->not->toContain('private detail')
        ->and($response->headers->get('Location'))->toBeNull();
})->with('refused actions');

/**
 * @param list<int> $ids
 * @param array<string, string> $fields
 */
function confirm(string $path, array $ids, array $fields = [], ?\Throwable $applyFails = null): Response
{
    test()->applyFailure = $applyFails;

    return post($path, ['aggregate_graph_action' => $fields + [
        'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
        'revisions' => json_encode(array_fill_keys($ids, REVISION), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        '_token' => 'csrf-token',
    ]]);
}

function xpath(Response $response): \DOMXPath
{
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) $response->getContent()))->toBeTrue();

    return new \DOMXPath($dom);
}

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $body */
function post(string $uri, array $body): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $body, server: ['HTTP_ORIGIN' => 'http://localhost']));
}
