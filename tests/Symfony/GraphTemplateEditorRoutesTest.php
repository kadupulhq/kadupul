<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateEditorRoutes;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateSaved;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Tests\GraphTemplateSnapshot;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// The graph template editor and every refusal, through the real kernel with the
// gateway replaced by a recording double whose answers have the worker's shape.

const REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const FORM = 'graph_template_edit';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->malformed = false;
    $this->accessFailure = null;
    $this->tweak = null;
    $this->urlPath = '/';
    $this->reads = 0;
    $this->readFailure = null;
    $this->failure = null;
    $this->writes = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $this->saved = new GraphTemplateSaved(3, 2);
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(GraphTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->accessFailure !== null ? throw $this->accessFailure : ($this->denied ? throw new GraphTemplateAccessDenied(false) : $this->actor));
    $container->set(GraphTemplateAccess::class, $access);

    $gateway = $this->createMock(GraphTemplateEditorGateway::class);
    $gateway->method('find')->willReturnCallback(function (int $actor, int $id): array {
        $this->reads++;
        if ($this->readFailure !== null) {
            throw $this->readFailure;
        }
        if ($id > 0 && $id !== 3) {
            throw new GraphTemplateNotFound('Graph Template not found.');
        }

        return GraphTemplateSnapshot::find($id, REVISION, $this->malformed, $this->tweak);
    });
    $gateway->method('save')->willReturnCallback(function (int $actor, int $id, GraphTemplateEdit $edit, ?string $revision): GraphTemplateSaved {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->writes[] = [$actor, $id, $edit->toArray(), $revision];

        return $id === 0 ? new GraphTemplateSaved(9, 0) : $this->saved;
    });
    $container->set(GraphTemplateEditorGateway::class, $gateway);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => 1, 'url_path' => $this->urlPath]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the worker', function (): void {
    $paths = ['/templates/graphs/new', '/templates/graphs/3/edit'];
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach ($paths as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path)
                ->and(post($path, GraphTemplateSnapshot::posted(REVISION))->getStatusCode())->toBe($status, $path);
        }
    }
    expect([$this->reads, $this->writes])->toBe([0, []]);
});

test('a new template offers every field the worker defines and no items yet', function (): void {
    $response = get('/templates/graphs/new');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'))->toBeTrue();
    $page = (string) $response->getContent();
    foreach (['Graph Template [new]', 'action="/templates/graphs/new"', 'maxlength="255"', 'Multiple Instances', 'Test Data Sources', 'Title (--title)', 'Height (--height)', 'Image Format (--imgformat)',
        'Auto Scale Options', 'Slope Mode (--slope-mode)', 'Use --alt-autoscale (ignoring given limits)', 'name="graph_template_edit[parameters][height][override]"',
        'name="graph_template_edit[parameters][height][value]"', 'name="graph_template_edit[graph_template_graph_id]" value="0"', 'name="graph_template_edit[_token]"',
        'href="/templates/graphs"', 'Allow graphs to override'] as $text) {
        expect($page)->toInclude($text, $text);
    }
    // Items and inputs belong to a template that exists; the editor is one page with no script that resubmits it.
    foreach (['Graph Template Items', 'Graph Item Inputs', '<script', 'onchange', '<output>'] as $text) {
        expect($page)->not->toInclude($text, $text);
    }
    expect($page)->toMatch('/name="graph_template_edit\[parameters\]\[slope_mode\]\[value\]"[^>]*checked/')
        ->and($this->reads)->toBe(1, 'one worker read per page')
        ->and((string) $this->kernel->handle(Request::create('/templates/graphs/new', 'HEAD'))->getContent())->toBe('')
        ->and($this->writes)->toBe([]);
});

test('an existing template shows its values items and inputs escaped', function (): void {
    $page = (string) get('/templates/graphs/3/edit')->getContent();
    foreach (['Graph Template [edit: Edge &lt;i&gt;]', 'action="/templates/graphs/3/edit"', 'value="Edge &lt;i&gt;"', 'value="Edge &lt;t&gt;"', 'value="99"', 'value="600"', 'aria-label="Allow graphs to override Height (--height)"',
        'name="graph_template_edit[graph_template_graph_id]" value="31"', 'name="graph_template_edit[revision]" value="' . REVISION . '"',
        'Traffic &lt;b&gt; (traffic_in)', '&lt;HR&gt;', 'Item # 1', 'Item # 2', 'Graphs using it: 2', 'Allow graphs to override</label>', 'href="/graphing/graph-templates/3/inputs/new"', 'href="/graphing/graph-templates/3/inputs/7/delete"', 'aria-label="Delete Input &lt;one&gt;"', 'In &lt;i&gt;', '00FF00', 'Input &lt;one&gt;', 'href="/management/graph-template-inputs/3"', 'href="/graphing/graph-templates/3/inputs/7/edit"',
        'href="/templates/graphs/3/items/new"', 'href="/templates/graphs/3/items/11/edit"'] as $text) {
        expect($page)->toInclude($text, $text);
    }
    foreach (['Edge <i>', 'Edge <t>', 'Input <one>', 'Traffic <b>'] as $raw) {
        expect($page)->not->toInclude($raw, $raw);
    }
    expect($page)->toMatch('/name="graph_template_edit\[multiple\]"[^>]*checked/')
        ->not->toMatch('/name="graph_template_edit\[test_source\]"[^>]*checked/')
        ->toMatch('/name="graph_template_edit\[parameters\]\[height\]\[override\]"[^>]*checked/')
        ->not->toMatch('/name="graph_template_edit\[parameters\]\[width\]\[override\]"[^>]*checked/')
        ->toMatch('/name="graph_template_edit\[parameters\]\[auto_scale_opts\]\[value\]"[^>]*value="3"[^>]*checked/')
        ->not->toMatch('/name="graph_template_edit\[parameters\]\[auto_scale_opts\]\[value\]"[^>]*value="1"[^>]*checked/')
        ->and(get('/templates/graphs/3/edit?saved[]=1')->getStatusCode())->toBe(200)
        ->and((string) get('/templates/graphs/3/edit?saved=1')->getContent())->toContain('<output>Graph Template saved.</output>');
    expect((string) get('/templates/graphs/3/edit?item=saved')->getContent())->toContain('<output>Graph Template item saved.</output>')
        ->and((string) get('/templates/graphs/3/edit?saved=yes')->getContent())->not->toContain('<output>')
        ->and((string) $this->kernel->handle(Request::create('/templates/graphs/3/edit', 'HEAD'))->getContent())->toBe('');
});

test('the items table offers moves and removal through a form outside the editor', function (): void {
    $page = (string) get('/templates/graphs/3/edit')->getContent();
    // The buttons sit in the table, which is inside the editor's form, so they belong to a form of their own by its id.
    foreach (['<form id="graph-template-item-move" method="post" action="/templates/graphs/3/items/move">',
        'name="graph_template_item_move[revision]" value="' . GraphTemplateSnapshot::ITEMS_REVISION . '"', 'name="graph_template_item_move[_token]"',
        'form="graph-template-item-move" name="graph_template_item_move[moveDown]" value="11" aria-label="Move Item # 1 down"',
        'form="graph-template-item-move" name="graph_template_item_move[moveUp]" value="12" aria-label="Move Item # 2 up"',
        'href="/templates/graphs/3/items/11/remove" aria-label="Remove Item # 1"', 'href="/templates/graphs/3/items/12/remove" aria-label="Remove Item # 2"'] as $text) {
        expect($page)->toInclude($text, $text);
    }
    // The first item cannot move up and the last cannot move down: the old page did nothing for either.
    foreach (['moveUp]" value="11"', 'moveDown]" value="12"'] as $absent) {
        expect($page)->not->toInclude($absent, $absent);
    }
    // The move form is not nested in the editor's own form, which would make browsers drop it.
    expect(substr_count($page, '<form '))->toBe(2)
        ->and(strrpos(substr($page, 0, (int) strpos($page, '<form id="graph-template-item-move"')), '</form>'))->toBeLessThan(strpos($page, '<form id="graph-template-item-move"'));
    // A template without items has nothing to move, and a new template has no items at all.
    $this->tweak = static fn(array $snapshot): array => ['items' => []] + $snapshot;
    expect((string) get('/templates/graphs/3/edit')->getContent())->not->toContain('graph-template-item-move');
    $this->tweak = null;
    expect((string) get('/templates/graphs/new')->getContent())->not->toContain('graph-template-item-move');
});

test('the outcome of a move or removal is shown once and only for the known ones', function (): void {
    expect((string) get('/templates/graphs/3/edit?item=moved')->getContent())->toContain('<output>Graph Template item moved.</output>')
        ->and((string) get('/templates/graphs/3/edit?item=removed')->getContent())->toContain('<output>Graph Template item removed.</output>');
    foreach (['/templates/graphs/3/edit?item=gone', '/templates/graphs/3/edit?item[]=moved', '/templates/graphs/3/edit'] as $uri) {
        expect((string) get($uri)->getContent())->not->toInclude('<output>', $uri);
    }
});

test('a value the installation no longer offers stays selectable', function (): void {
    // A stored template can hold a choice that the installation no longer lists; the worker accepts it back.
    $this->tweak = static function (array $snapshot): array {
        $snapshot['fields'][4]['value'] = '7';

        return $snapshot;
    };
    expect((string) get('/templates/graphs/3/edit')->getContent())->toContain('<option value="7" selected="selected">7</option>');
    $posted = GraphTemplateSnapshot::posted(REVISION);
    $posted['parameters']['image_format_id'] = ['value' => '7'];
    expect(post('/templates/graphs/3/edit', $posted)->getStatusCode())->toBe(303)
        ->and($this->writes[0][2]['parameters']['image_format_id'])->toBe(['override' => false, 'value' => '7']);
});

test('missing templates and out of range ids answer 404 without a worker call where the column cannot hold them', function (): void {
    expect(get('/templates/graphs/9/edit')->getStatusCode())->toBe(404);
    $reads = $this->reads;
    foreach (['/templates/graphs/16777216/edit', '/templates/graphs/4294967296/edit', '/templates/graphs/9999999999/edit'] as $beyond) {
        expect(get($beyond)->getStatusCode())->toBe(404, $beyond)
            ->and(post($beyond, GraphTemplateSnapshot::posted(REVISION))->getStatusCode())->toBe(404, $beyond);
    }
    expect($this->reads)->toBe($reads, 'an id beyond the column range never reaches the worker');
    // A route that is not a decimal id without a leading zero is not the editor at all.
    foreach (['/templates/graphs/0/edit', '/templates/graphs/03/edit', '/templates/graphs/x/edit', '/templates/graphs/12345678901/edit'] as $malformed) {
        expect(get($malformed)->getStatusCode())->toBe(404, $malformed);
    }
    expect($this->reads)->toBe($reads)
        ->and($this->writes)->toBe([]);
});

test('a submission saves what the form posted through the worker', function (): void {
    $fields = GraphTemplateSnapshot::posted(REVISION);
    $fields['name'] = ' Edge ';
    unset($fields['multiple']);
    $fields['test_source'] = '1';
    $fields['parameters']['width'] = ['override' => '1', 'value' => '640'];
    $fields['parameters']['slope_mode'] = ['value' => '1'];
    $response = post('/templates/graphs/3/edit', $fields);
    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([303, '/templates/graphs/3/edit?saved=1']);
    [$actor, $id, $edit, $revision] = $this->writes[0];
    expect([$actor, $id, $revision])->toBe([42, 3, REVISION])
        ->and([$edit['name'], $edit['multiple'], $edit['test_source'], $edit['graph_template_graph_id']])->toBe(['Edge', false, true, 31]);
    // Every field is sent with its value, ticked or not: a graph template owns them all.
    expect($edit['parameters'])->toHaveCount(6)
        ->and($edit['parameters']['width'])->toBe(['override' => true, 'value' => '640'])
        ->and($edit['parameters']['height'])->toBe(['override' => true, 'value' => '99'])
        ->and($edit['parameters']['title'])->toBe(['override' => false, 'value' => 'Edge <t>'])
        ->and($edit['parameters']['slope_mode'])->toBe(['override' => false, 'value' => true])
        ->and($edit['parameters']['auto_scale_opts'])->toBe(['override' => true, 'value' => '3']);

    // A new template is saved without a revision, and the page returns to the editor of the template the worker made.
    $created = post('/templates/graphs/new', ['revision' => '', 'graph_template_graph_id' => '0'] + GraphTemplateSnapshot::posted(REVISION));
    expect($created->headers->get('Location'))->toBe('/templates/graphs/9/edit?saved=1')
        ->and([$this->writes[1][0], $this->writes[1][1], $this->writes[1][3], $this->writes[1][2]['graph_template_graph_id']])->toBe([42, 0, null, 0]);
});

test('a save no graph uses is a success like any other', function (): void {
    $this->saved = new GraphTemplateSaved(3, 0);
    $response = post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(REVISION));
    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([303, '/templates/graphs/3/edit?saved=1']);
});

test('a radio group with nothing checked is an empty value not a lost row', function (): void {
    $this->tweak = static function (array $snapshot): array {
        $snapshot['fields'][5]['value'] = '';

        return $snapshot;
    };
    $posted = GraphTemplateSnapshot::posted(REVISION);
    $posted['parameters']['auto_scale_opts'] = ['override' => '1'];
    expect(post('/templates/graphs/3/edit', $posted)->getStatusCode())->toBe(303)
        ->and($this->writes[0][2]['parameters']['auto_scale_opts'])->toBe(['override' => true, 'value' => '']);
});

test('invalid submissions are refused before any write', function (): void {
    $valid = GraphTemplateSnapshot::posted(REVISION);
    // Each case is refused by the guard it names: the page says which one.
    $cases = [
        'missing token' => [['_token' => null], 'The CSRF token is invalid'],
        'wrong token' => [['_token' => 'forged'], 'The CSRF token is invalid'],
        'extra field' => [['extra' => '1'], 'Unexpected fields were submitted.'],
        'extra parameter' => [['parameters' => $valid['parameters'] + ['nonsense' => ['override' => '1', 'value' => 'x']]], 'Unexpected fields were submitted.'],
        'extra key in a parameter' => [['parameters' => ['height' => ['override' => '1', 'value' => '9', 'more' => 'x']] + $valid['parameters']], 'Unexpected fields were submitted.'],
        'array where text is expected' => [['name' => ['x']], 'This value is not valid.'],
        'blank name' => [['name' => '  '], 'Enter a value.'],
        'multi-line name' => [['name' => "a\nb"], 'Enter single-line text.'],
        'name over the column' => [['name' => str_repeat('é', 256)], 'Enter at most 255 characters.'],
        'title over the column' => [['parameters' => ['title' => ['value' => str_repeat('t', 256)]] + $valid['parameters']], 'Enter at most 255 characters.'],
        'title with a control character' => [['parameters' => ['title' => ['value' => "a\x07b"]] + $valid['parameters']], 'Enter single-line text.'],
        'choice not offered' => [['parameters' => ['image_format_id' => ['value' => '99']] + $valid['parameters']], 'The selected choice is invalid.'],
        'radio not offered' => [['parameters' => ['auto_scale_opts' => ['override' => '1', 'value' => '9']] + $valid['parameters']], 'The selected choice is invalid.'],
        'array for a value' => [['parameters' => ['height' => ['override' => '1', 'value' => ['1']]] + $valid['parameters']], 'This value is not valid.'],
        'a row the form lost' => [['parameters' => array_diff_key($valid['parameters'], ['title' => 1])], 'Enter a value.'],
        'a text value the form lost' => [['parameters' => ['width' => ['override' => '1']] + $valid['parameters']], 'Enter a value.'],
        'row id the form lost' => [['graph_template_graph_id' => ''], 'Invalid command.'],
        'row id that is not a number' => [['graph_template_graph_id' => '3x'], 'Invalid command.'],
        'row id beyond the column' => [['graph_template_graph_id' => '4294967296'], 'Invalid command.'],
    ];
    foreach ($cases as $name => [$change, $message]) {
        foreach (['/templates/graphs/3/edit', '/templates/graphs/new'] as $path) {
            $response = post($path, array_replace($valid, $change));
            expect($response->getStatusCode())->toBe(422, $name . ' ' . $path)
                ->and(html_entity_decode((string) $response->getContent(), ENT_QUOTES | ENT_HTML5))->toInclude($message, $name . ' ' . $path)
                ->and((string) $response->getContent())->not->toInclude('<script>', $name);
        }
    }
    expect($this->writes)->toBe([]);
});

test('a number the column cannot hold is refused before the worker saves', function (): void {
    $valid = GraphTemplateSnapshot::posted(REVISION);
    foreach (['height', 'width'] as $field) {
        foreach (['8388608', '-8388609', '99999999999999999999'] as $value) {
            // Ticked or not, the value is the template's own and is stored.
            foreach (['1', null] as $override) {
                $fields = $valid;
                $fields['parameters'][$field] = ['override' => $override, 'value' => $value];
                $response = post('/templates/graphs/3/edit', $fields);
                expect($response->getStatusCode())->toBe(422, $field . ' ' . $value)
                    ->and((string) $response->getContent())->toInclude('Enter a whole number from -8388608 to 8388607.', $field . ' ' . $value);
            }
        }
    }
    // The message sits on the field it concerns.
    $fields = $valid;
    $fields['parameters']['width'] = ['override' => '1', 'value' => '8388608'];
    $page = (string) post('/templates/graphs/new', $fields)->getContent();
    expect(rowOf($page, 'graph_template_edit[parameters][width][value]'))->toContain('Enter a whole number from -8388608 to 8388607.')
        ->and(rowOf($page, 'graph_template_edit[parameters][height][value]'))->not->toContain('Enter a whole number')
        ->and($this->writes)->toBe([]);
    $this->reads = 0;
    // The bounds themselves are fine, and what is not a whole number stays with the worker and its legacy message.
    foreach (['8388607', '-8388608', '0', '', 'tall'] as $value) {
        $fields = $valid;
        $fields['parameters']['height'] = ['override' => '1', 'value' => $value];
        expect(post('/templates/graphs/3/edit', $fields)->getStatusCode())->toBe(303, $value);
    }
    expect($this->writes)->toHaveCount(5)
        ->and($this->reads)->toBe(5, 'one read per submission, the one that builds the form');
});

test('worker outcomes map to responses', function (): void {
    $cases = [
        'stale' => [new GraphTemplateConflict(), 409, 'The Graph Template changed since you opened this page. Reload before retrying.'],
        'rejected field' => [new GraphTemplateRejected('Enter a value.', [], 'name'), 422, 'Enter a value.'],
        'rejected value' => [new GraphTemplateRejected('Enter at most %count% characters.', ['%count%' => '5'], 'title'), 422, 'Enter at most 5 characters.'],
        'rejected legacy validation' => [new GraphTemplateRejected('Enter a valid value.', [], 'upper_limit'), 422, 'Enter a valid value.'],
        'rejected form' => [new GraphTemplateRejected('Invalid command.', [], 'graph_template_graph_id'), 422, 'Invalid command.'],
        'rejected without a field' => [new GraphTemplateRejected('Invalid command.'), 422, 'Invalid command.'],
        'rejected field the form lacks' => [new GraphTemplateRejected('Enter a valid value.', [], 'nonsense'), 422, 'Enter a valid value.'],
        'gone' => [new GraphTemplateNotFound('x'), 404, 'Graph Template not found.'],
        'denied at write time' => [new GraphTemplateAccessDenied(false), 403, 'Access denied.'],
        'unauthenticated at write time' => [new GraphTemplateAccessDenied(true), 401, 'Access denied.'],
        // The worker saves and pushes the change out in one transaction, so an unknown outcome is not known to have stored nothing.
        'unknown outcome' => [new \RuntimeException('SQLSTATE[HY000] secret host'), 502, 'Save outcome is uncertain.'],
    ];
    foreach ($cases as $name => [$failure, $status, $message]) {
        $this->failure = $failure;
        $response = post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(REVISION));
        expect($response->getStatusCode())->toBe($status, $name)
            ->and((string) $response->getContent())->toInclude($message, $name)
            ->and((string) $response->getContent())->not->toInclude('secret', $name);
    }
    expect($this->writes)->toBe([]);
    // A refusal the worker makes about a field is drawn on that field, and one about a field the form hides on the form.
    $this->failure = new GraphTemplateRejected('Enter at most %count% characters.', ['%count%' => '5'], 'title');
    $page = (string) post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(REVISION))->getContent();
    expect(rowOf($page, 'graph_template_edit[parameters][title][value]'))->toContain('Enter at most 5 characters.')
        ->and(rowOf($page, 'graph_template_edit[parameters][height][value]'))->not->toContain('Enter at most 5');
    $this->failure = new GraphTemplateRejected('Invalid command.', [], 'graph_template_graph_id');
    expect((string) post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(REVISION))->getContent())->toContain('Invalid command.');
    // The submitted values survive a refusal, so nothing typed is lost.
    $this->failure = new GraphTemplateConflict();
    expect((string) post('/templates/graphs/3/edit', ['name' => 'Typed <name>'] + GraphTemplateSnapshot::posted(REVISION))->getContent())->toContain('value="Typed &lt;name&gt;"');
});

test('a grant revoked before the read is refused at the read', function (): void {
    // The application authorizes again when it reads, so a grant revoked between the two checks still stops the page.
    foreach ([[false, 403], [true, 401]] as [$unauthenticated, $status]) {
        $this->readFailure = new GraphTemplateAccessDenied($unauthenticated);
        expect(get('/templates/graphs/3/edit')->getStatusCode())->toBe($status)
            ->and(post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(REVISION))->getStatusCode())->toBe($status);
    }
    expect($this->writes)->toBe([]);
});

test('an unreachable main database on a collector is a controlled service unavailable', function (): void {
    $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
    foreach (['/templates/graphs/new', '/templates/graphs/3/edit'] as $path) {
        $response = get($path);
        expect($response->getStatusCode())->toBe(503, $path)
            ->and($response->headers->get('Retry-After'))->toBe('30', $path)
            ->and((string) $response->getContent())->not->toInclude('secret', $path);
    }
    // The read that builds the form comes first, so a submission is refused the same way and writes nothing.
    expect(post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(REVISION))->getStatusCode())->toBe(503);
    // The grant cannot be read either: nothing is started, and the answer is the same.
    $this->readFailure = null;
    $this->accessFailure = new \RuntimeException('database down');
    $reads = $this->reads;
    expect(get('/templates/graphs/3/edit')->getStatusCode())->toBe(503)
        ->and(post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(REVISION))->getStatusCode())->toBe(503)
        ->and($this->reads)->toBe($reads);
    $this->accessFailure = null;
    // A worker that answered something the page cannot parse is the same unknown outcome.
    $this->malformed = true;
    expect(get('/templates/graphs/3/edit')->getStatusCode())->toBe(503)
        ->and($this->writes)->toBe([]);
});

test('redirects and forms stay below the installation directory', function (): void {
    $this->urlPath = '/cacti/';
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php'];
    $saved = $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/3/edit', 'POST', [FORM => GraphTemplateSnapshot::posted(REVISION) + ['_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost'] + $server));
    expect([$saved->getStatusCode(), $saved->headers->get('Location')])->toBe([303, '/cacti/app.php/templates/graphs/3/edit?saved=1']);
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/3/edit', server: $server))->getContent();
    foreach (['action="/cacti/app.php/templates/graphs/3/edit"', 'href="/cacti/app.php/templates/graphs"', 'href="/cacti/app.php/management/graph-template-inputs/3"', 'href="/cacti/app.php/graphing/graph-templates/3/inputs/7/edit"'] as $text) {
        expect($page)->toInclude($text, $text);
    }
    // The item editor is a Symfony route below the front controller.
    expect($page)->toMatch('#href="/cacti/app\.php/templates/graphs/3/items/new"#');
    $new = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/new', server: $server))->getContent();
    expect($new)->toContain('action="/cacti/app.php/templates/graphs/new"');
});

test('french is selected from the user preference', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $preference = $this->createStub(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn('fr-FR');
    $container->set(LocalePreference::class, $preference);
    $expected = [
        '/templates/graphs/new' => ['Modèle de graphique [nouveau]', 'Instances multiples', 'Titre (--title)', 'Hauteur (--height)', 'Autoriser les graphiques à remplacer</label>', 'aria-label="Autoriser les graphiques à remplacer Hauteur (--height)"', 'Enregistrer'],
        '/templates/graphs/3/edit' => ['Modèle de graphique [modifier : Edge &lt;i&gt;]', 'Éléments du modèle de graphique', 'Élément n° 1', 'Graphiques qui l’utilisent : 2', 'Ajouter une entrée d’élément de graphique', 'Supprimer', 'Entrées d’éléments de graphique', 'Gérer les entrées d’éléments de graphique', 'Enregistrer'],
    ];
    foreach ($expected as $path => $texts) {
        $request = Request::create($path, cookies: ['Cacti' => 'fixture']);
        $page = (string) $this->kernel->handle($request)->getContent();
        expect($request->getLocale())->toBe('fr', $path)
            ->and($page)->toInclude('<html lang="fr">', $path);
        foreach ($texts as $text) {
            expect($page)->toInclude($text, $path . ' ' . $text);
        }
    }
    $refusals = [
        [new GraphTemplateConflict(), 409, 'Le modèle de graphique a changé depuis l’ouverture de cette page.'],
        [new GraphTemplateRejected('Enter a whole number from %min% to %max%.', ['%min%' => '1', '%max%' => '5'], 'height'), 422, 'Saisissez un nombre entier de 1 à 5.'],
        [new GraphTemplateRejected('Invalid command.', [], 'graph_template_graph_id'), 422, 'Commande non valide.'],
        [new \RuntimeException(), 502, 'Le résultat de l’enregistrement est incertain. Rechargez la page avant de réessayer.'],
    ];
    foreach ($refusals as [$failure, $status, $message]) {
        $this->failure = $failure;
        $refused = $this->kernel->handle(Request::create('/templates/graphs/3/edit', 'POST', [FORM => GraphTemplateSnapshot::posted(REVISION) + ['_token' => 'csrf-token']], ['Cacti' => 'fixture'], server: ['HTTP_ORIGIN' => 'http://localhost']));
        expect($refused->getStatusCode())->toBe($status, $message)
            ->and((string) $refused->getContent())->toContain($message);
    }
    // A row the form lost is refused in the user's language too.
    $this->failure = null;
    $lost = GraphTemplateSnapshot::posted(REVISION);
    unset($lost['parameters']['title']);
    $refused = $this->kernel->handle(Request::create('/templates/graphs/3/edit', 'POST', [FORM => $lost + ['_token' => 'csrf-token']], ['Cacti' => 'fixture'], server: ['HTTP_ORIGIN' => 'http://localhost']));
    expect($refused->getStatusCode())->toBe(422)
        ->and((string) $refused->getContent())->toContain('Saisissez une valeur.');
});

test('a save costs two worker calls', function (): void {
    post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(REVISION));
    // The read that builds the form and checks the submission, then the save: the query budget of the page.
    expect([$this->reads, count($this->writes)])->toBe([1, 1]);
});

/** The text of the row that holds the control of the given name, errors included. */
function rowOf(string $page, string $name): string
{
    $document = new \DOMDocument();
    expect(@$document->loadHTML('<?xml encoding="utf-8"?>' . $page))->toBeTrue();
    $control = (new \DOMXPath($document))->query('//*[@name="' . $name . '"]')->item(0);
    expect($control)->not->toBeNull($name);

    return (string) $control->parentNode?->textContent;
}

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields): Response
{
    // A null field is left out of the request, as a browser leaves out what it does not submit.
    return test()->kernel->handle(Request::create($uri, 'POST', [FORM => withoutNulls($fields + ['_token' => 'csrf-token'])], server: ['HTTP_ORIGIN' => 'http://localhost']));
}

/**
 * @param array<mixed> $fields
 * @return array<mixed>
 */
function withoutNulls(array $fields): array
{
    return array_map(static fn(mixed $value): mixed => is_array($value) ? withoutNulls($value) : $value, array_filter($fields, static fn(mixed $value): bool => $value !== null));
}
