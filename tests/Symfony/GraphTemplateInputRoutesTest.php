<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateInputRoutes;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateInputCatalog;
use Kadupul\Graphing\Application\Port\GraphTemplateInputEditor;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateInput;
use Kadupul\Graphing\Domain\GraphTemplateInputItem;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->offline = false;
    $this->emptyTemplate = false;
    $this->urlPath = '/cacti/';
    $this->accessFailure = null;
    $this->editorFailure = null;
    $this->writes = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(GraphTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => $this->accessFailure !== null ? throw $this->accessFailure : ($this->denied ? throw new GraphTemplateAccessDenied(false) : $this->actor));
    $container->set(GraphTemplateAccess::class, $access);
    $this->input = new GraphTemplateInput(5, 1, 'Legend <b>', 'Shown <i>', 'text_format', [11]);
    $this->catalog = $this->createMock(GraphTemplateInputCatalog::class);
    $this->catalog->method('templateName')->willReturnCallback(fn(int $id): ?string => $this->offline ? throw new \RuntimeException('SQLSTATE[HY000] [2002] secret host') : ($id === 1 ? 'Traffic <script>' : null));
    $this->catalog->method('find')->willReturnCallback(fn(int $template, int $id): ?GraphTemplateInput => $template === 1 && $id === 5 ? $this->input : null);
    $this->catalog->method('items')->willReturnCallback(fn(int $template, ?int $input): array => $this->emptyTemplate ? [] : [
        new GraphTemplateInputItem(11, 1, 4, 1, $input === 5),
        new GraphTemplateInputItem(12, 2, 9, 4, false),
        new GraphTemplateInputItem(13, 3, 99, 7, false),
    ]);
    $container->set(GraphTemplateInputCatalog::class, $this->catalog);
    $this->editor = $this->createMock(GraphTemplateInputEditor::class);
    foreach (['save', 'remove'] as $method) {
        $this->editor->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method): int {
            if ($this->editorFailure !== null) {
                throw ($this->editorFailure)($arguments);
            }
            $text = json_encode($arguments, JSON_THROW_ON_ERROR);
            if (str_contains($text, '"stale"')) {
                throw new \InvalidArgumentException(GraphTemplateInputEditor::STALE);
            }
            if (str_contains($text, '"Broken"')) {
                throw new \RuntimeException('database gone');
            }
            $this->writes[] = [$method, $arguments];
            return 5;
        });
    }
    $container->set(GraphTemplateInputEditor::class, $this->editor);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => 1, 'url_path' => $this->urlPath]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('the editor keeps the legacy fields choices and item labels', function (): void {
    $response = get('/graphing/graph-templates/1/inputs/5/edit');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'))->toBeTrue();
    $xpath = xpath($response);
    expect($xpath->query('//h1')->item(0)->textContent)->toContain('Graph Item Inputs [edit graph: Traffic <script>]')
        ->and($xpath->query('//input[@name="graph_template_input[name]"]')->item(0)->getAttribute('value'))->toBe('Legend <b>');
    // graph_template_input.name is varchar(255): the browser limit matches the server's.
    expect($xpath->query('//input[@name="graph_template_input[name]"]')->item(0)->getAttribute('maxlength'))->toBe('255')
        ->and($xpath->query('//textarea[@name="graph_template_input[description]"]')->item(0)->textContent)->toBe('Shown <i>');
    // The option order and labels of the recorded legacy golden.
    expect(options($xpath))->toBe([
        'graph_type_id' => 'Graph Item Type', 'task_item_id' => 'Data Source', 'color_id' => 'Color', 'alpha' => 'Opacity/Alpha Channel',
        'consolidation_function_id' => 'Consolidation Function', 'cdef_id' => 'CDEF Function', 'vdef_id' => 'VDEF Function', 'shift' => 'Shift Data',
        'value' => 'Value', 'gprint_id' => 'GPRINT Type', 'textalign' => 'Text Alignment (TEXTALIGN)', 'text_format' => 'Text Format',
        'hard_return' => 'Insert Hard Return', 'line_width' => 'Line Width', 'dashes' => 'Dashes (dashes[=on_s[,off_s[,on_s,off_s]...]])',
        'dash_offset' => 'Dash Offset (dash-offset=offset)', 'sequence' => 'Sequence',
    ])
        ->and($xpath->query('//select[@name="graph_template_input[column_name]"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('text_format');
    $labels = [];
    foreach ($xpath->query('//input[@name="graph_template_input[items][]"]') as $box) {
        $label = $xpath->query('//label[@for="' . $box->getAttribute('id') . '"]')->item(0);
        $labels[] = [$box->getAttribute('value'), $box->hasAttribute('checked'), trim($label->textContent), $xpath->query('strong', $label)->length];
    }
    expect($labels)->toBe([['11', true, 'Item #1: LINE1 (AVERAGE)', 1], ['12', false, 'Item #2: GPRINT (LAST)', 0], ['13', false, 'Item #3: 99 (7)', 1]])
        ->and($xpath->query('//main//a[last()]')->item(0)->getAttribute('href'))->toBe('/cacti/graph_templates.php?action=template_edit&id=1')
        ->and($xpath->query('//@*[starts-with(name(), "on")]')->length)->toBe(0, 'no inline handlers')
        ->and($xpath->query('//script[not(@src)]')->length)->toBe(0)
        ->and((string) $response->getContent())->not->toContain('<script>')
        ->and($this->kernel->handle(Request::create('/graphing/graph-templates/1/inputs/5/edit', 'HEAD'))->getContent())->toBe('');
});

test('a new input starts empty and an empty template says so', function (): void {
    $xpath = xpath(get('/graphing/graph-templates/1/inputs/new'));
    expect($xpath->query('//input[@name="graph_template_input[name]"]')->item(0)->getAttribute('value'))->toBe('')
        ->and($xpath->query('//select[@name="graph_template_input[column_name]"]/option[@selected]')->item(0)?->getAttribute('value') ?? 'graph_type_id')->toBe('graph_type_id')
        ->and($xpath->query('//input[@checked]')->length)->toBe(0)
        ->and(trim($xpath->query('//button[@type="submit"]')->item(0)->textContent))->toBe('Create');

    $this->emptyTemplate = true;
    expect((string) get('/graphing/graph-templates/1/inputs/new')->getContent())->toContain('<em>No Items</em>');
});

test('saving passes the submitted values and returns to the template below url path', function (): void {
    $response = postForm('/graphing/graph-templates/1/inputs/5/edit', 'graph_template_input', ['name' => 'Renamed', 'description' => '', 'column_name' => 'color_id', 'items' => ['12', '11'], 'revision' => $this->input->revision]);
    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe('/cacti/graph_templates.php?action=template_edit&id=1')
        ->and($this->writes)->toBe([['save', [42, 1, 5, 'Renamed', '', 'color_id', [11, 12], $this->input->revision]]]);

    $this->writes = [];
    expect(postForm('/graphing/graph-templates/1/inputs/new', 'graph_template_input', ['name' => 'New', 'column_name' => 'text_format'])->getStatusCode())->toBe(303)
        ->and($this->writes)->toBe([['save', [42, 1, null, 'New', '', 'text_format', [], null]]]);
});

test('an unusable url path falls back to the root', function (): void {
    foreach (['//evil.example/', 'https://evil.example/', "/x\n", null] as $path) {
        $this->urlPath = $path;
        $response = postForm('/graphing/graph-templates/1/inputs/new', 'graph_template_input', ['name' => 'New', 'column_name' => 'text_format']);
        expect($response->headers->get('Location'))->toBe('/graph_templates.php?action=template_edit&id=1', var_export($path, true));
    }
});

test('malformed forms are refused before the editor', function (): void {
    foreach ([
        ['name' => ['x'], 'column_name' => 'text_format'],
        ['name' => 'N', 'column_name' => ['text_format']],
        ['name' => 'N', 'column_name' => 'local_graph_id'],
        ['name' => 'N', 'column_name' => 'text_format, sleep(1)'],
        ['name' => 'N', 'column_name' => 'text_format', 'items' => ['21']],
        ['name' => 'N', 'column_name' => 'text_format', 'items' => '11'],
        ['name' => 'N', 'column_name' => 'text_format', 'items' => [['11']]],
        ['name' => 'N', 'column_name' => 'text_format', 'save_component_input' => '1'],
    ] as $fields) {
        expect(postForm('/graphing/graph-templates/1/inputs/5/edit', 'graph_template_input', $fields + ['revision' => $this->input->revision])->getStatusCode())->toBe(422, json_encode($fields));
    }
    $response = $this->kernel->handle(Request::create('/graphing/graph-templates/1/inputs/5/edit', 'POST', ['graph_template_input' => ['name' => 'N', 'column_name' => 'text_format']]));
    expect($response->getStatusCode())->toBe(422, 'a form without CSRF evidence is refused');
    $legacyShape = $this->kernel->handle(Request::create('/graphing/graph-templates/1/inputs/5/edit', 'POST', ['action' => 'save', 'name' => 'N', 'column_name' => 'text_format', 'i_11' => 'on'], server: ['HTTP_ORIGIN' => 'http://localhost']));
    expect($legacyShape->getStatusCode())->toBe(422, 'the legacy field names are not accepted')
        ->and($this->writes)->toBe([]);
});

test('refused and uncertain saves keep the form with their status', function (): void {
    $stale = postForm('/graphing/graph-templates/1/inputs/5/edit', 'graph_template_input', ['name' => 'N', 'column_name' => 'text_format', 'items' => ['12'], 'revision' => 'stale']);
    expect($stale->getStatusCode())->toBe(409);
    $xpath = xpath($stale);
    expect((string) $stale->getContent())->toContain('The Graph Item Input changed since you opened this form. Reload before saving.')
        ->and(array_map(static fn(\DOMElement $box): string => $box->getAttribute('value'), iterator_to_array($xpath->query('//input[@name="graph_template_input[items][]"][@checked]'))))->toBe(['12'], 'the refused form keeps the submitted items')
        ->and($xpath->query('//input[@name="graph_template_input[items][]"]')->length)->toBe(3);
    $response = postForm('/graphing/graph-templates/1/inputs/5/edit', 'graph_template_input', ['name' => 'Broken', 'column_name' => 'text_format', 'revision' => $this->input->revision]);
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->toContain('Save outcome is uncertain')
        ->and((string) $response->getContent())->not->toContain('database gone');
    $this->editorFailure = static fn(array $arguments): \Throwable => match ($arguments[3]) {
        'Denied' => new GraphTemplateAccessDenied(false),
        'Foreign' => new \InvalidArgumentException(GraphTemplateInputEditor::RELATIONSHIP),
        default => new \InvalidArgumentException('Enter a name of 1 to 255 characters.'),
    };
    foreach (['Denied' => 403, 'Foreign' => 409, 'Other' => 422] as $name => $status) {
        expect(postForm('/graphing/graph-templates/1/inputs/new', 'graph_template_input', ['name' => $name, 'column_name' => 'text_format'])->getStatusCode())->toBe($status, $name);
    }
});

test('removal is a confirmed post that carries the revision', function (): void {
    $page = get('/graphing/graph-templates/1/inputs/5/delete');
    expect($page->getStatusCode())->toBe(200)
        ->and((string) $page->getContent())->toContain('Graph Item Input: Legend &lt;b&gt;')
        ->and($this->writes)->toBe([], 'GET never deletes')
        ->and($this->kernel->handle(Request::create('/graphing/graph-templates/1/inputs/5/delete', 'POST', ['graph_template_input_delete' => ['revision' => $this->input->revision]]))->getStatusCode())->toBe(422)
        ->and(postForm('/graphing/graph-templates/1/inputs/5/delete', 'graph_template_input_delete', ['revision' => 'stale'])->getStatusCode())->toBe(409)
        ->and($this->writes)->toBe([]);
    $response = postForm('/graphing/graph-templates/1/inputs/5/delete', 'graph_template_input_delete', ['revision' => $this->input->revision]);
    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/cacti/graph_templates.php?action=template_edit&id=1')
        ->and($this->writes)->toBe([['remove', [42, 1, 5, $this->input->revision]]]);

    $this->editorFailure = static fn(array $arguments): \Throwable => $arguments[3] === 'x' ? new GraphTemplateAccessDenied(false) : new \RuntimeException('gone');
    expect(postForm('/graphing/graph-templates/1/inputs/5/delete', 'graph_template_input_delete', ['revision' => 'x'])->getStatusCode())->toBe(403);
    $uncertain = postForm('/graphing/graph-templates/1/inputs/5/delete', 'graph_template_input_delete', ['revision' => 'y']);
    expect($uncertain->getStatusCode())->toBe(502)
        ->and((string) $uncertain->getContent())->toContain('Delete outcome is uncertain')
        ->and($this->kernel->handle(Request::create('/graphing/graph-templates/1/inputs/5/delete', 'HEAD'))->getContent())->toBe('');
});

test('missing templates inputs and out of range ids are not found', function (): void {
    foreach (['/graphing/graph-templates/9/inputs/new', '/graphing/graph-templates/1/inputs/6/edit', '/graphing/graph-templates/2/inputs/5/edit',
        '/graphing/graph-templates/1/inputs/6/delete', '/graphing/graph-templates/16777216/inputs/new', '/graphing/graph-templates/1/inputs/16777216/edit',
        '/graphing/graph-templates/0/inputs/new', '/graphing/graph-templates/01/inputs/new', '/graphing/graph-templates/1/inputs/1e2/edit'] as $uri) {
        expect(get($uri)->getStatusCode())->toBe(404, $uri);
    }
    expect($this->writes)->toBe([]);
});

test('anonymous and unauthorized requests stop before any read', function (): void {
    $this->catalog->expects($this->never())->method('templateName');
    $this->catalog->expects($this->never())->method('find');
    $this->catalog->expects($this->never())->method('items');
    $paths = ['/graphing/graph-templates/1/inputs/new', '/graphing/graph-templates/1/inputs/5/edit', '/graphing/graph-templates/1/inputs/5/delete', '/graphing/graph-templates/inputs/legacy?action=input_edit&graph_template_id=1'];
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach ($paths as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path)
                ->and($this->kernel->handle(Request::create($path, 'POST', server: ['HTTP_ORIGIN' => 'http://localhost']))->getStatusCode())->toBe($status, 'POST ' . $path);
        }
    }
    expect($this->writes)->toBe([]);
});

test('an unreachable database is a controlled service unavailable', function (): void {
    $this->offline = true;
    foreach (['/graphing/graph-templates/1/inputs/new', '/graphing/graph-templates/1/inputs/5/delete'] as $path) {
        $response = get($path);
        expect($response->getStatusCode())->toBe(503, $path)
            ->and($response->getContent())->toBe('Graph Item Inputs are unavailable. Reload before retrying.')
            ->and($response->headers->get('Retry-After'))->toBe('30');
    }
    $this->accessFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
    foreach (['/graphing/graph-templates/1/inputs/new', '/graphing/graph-templates/1/inputs/5/edit', '/graphing/graph-templates/1/inputs/5/delete', '/graphing/graph-templates/inputs/legacy?graph_template_id=1'] as $path) {
        $response = get($path);
        expect($response->getStatusCode())->toBe(503, $path)
            ->and((string) $response->getContent())->not->toContain('secret');
    }
});

test('legacy urls redirect safe navigation and expire posted forms', function (): void {
    $locations = [
        '?action=input_edit&graph_template_id=1' => '/graphing/graph-templates/1/inputs/new',
        '?graph_template_id=1' => '/graphing/graph-templates/1/inputs/new',
        '?action=&graph_template_id=1&id=0' => '/graphing/graph-templates/1/inputs/new',
        '?action=input_edit&id=5&graph_template_id=1&header=false' => '/graphing/graph-templates/1/inputs/5/edit',
        '?action=input_remove&id=5&graph_template_id=1&nostate=true' => '/graphing/graph-templates/1/inputs/5/delete',
    ];
    foreach ($locations as $query => $location) {
        $response = get('/graphing/graph-templates/inputs/legacy' . $query);
        expect($response->getStatusCode())->toBe(302, $query)
            ->and($response->headers->get('Location'))->toBe($location, $query);
    }
    expect(get('/graphing/graph-templates/inputs/legacy?action=save&graph_template_id=1')->getStatusCode())->toBe(405);
    $posted = $this->kernel->handle(Request::create('/graphing/graph-templates/inputs/legacy?action=input_remove&id=5&graph_template_id=1', 'POST', ['__csrf_magic' => 'sid:x,1']));
    expect($posted->getStatusCode())->toBe(409);
    foreach (['?action[]=input_edit&graph_template_id=1', '?action=input_edit', '?action=input_edit&graph_template_id=1e2', '?action=input_edit&graph_template_id=01',
        '?action=input_edit&graph_template_id=16777216', '?action=input_edit&graph_template_id[]=1', '?action=input_edit&graph_template_id=1&id=-1',
        '?action=input_remove&graph_template_id=1', '?action=input_remove&graph_template_id=1&id=0', '?action=purge&graph_template_id=1'] as $query) {
        expect(get('/graphing/graph-templates/inputs/legacy' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->writes)->toBe([]);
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
    foreach (['/graphing/graph-templates/1/inputs/5/edit' => ['Type de champ', 'Élément n° 1: LINE1 (AVERAGE)', 'Couleur'], '/graphing/graph-templates/1/inputs/5/delete' => ['Supprimer l\'entrée d\'élément de graphique']] as $path => $texts) {
        $request = Request::create($path, cookies: ['Cacti' => 'fixture']);
        $html = html_entity_decode((string) $this->kernel->handle($request)->getContent(), ENT_QUOTES);
        expect($request->getLocale())->toBe('fr', $path)
            ->and($html)->toInclude('<html lang="fr">', $path);
        foreach ($texts as $text) {
            expect($html)->toInclude($text, $path);
        }
        expect($html)->toInclude('Legend <b>', 'stored text is not translated');
    }
    $legacy = Request::create('/graphing/graph-templates/inputs/legacy?action=purge&graph_template_id=1', cookies: ['Cacti' => 'fixture']);
    expect($this->kernel->handle($legacy)->getContent())->toBe('Requête d\'entrée d\'élément de graphique non valide.');
});

test('german keeps the legacy translations from the user preference', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $preference = $this->createStub(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn('de-DE');
    $container->set(LocalePreference::class, $preference);
    $request = Request::create('/graphing/graph-templates/1/inputs/5/edit', cookies: ['Cacti' => 'fixture']);
    $html = html_entity_decode((string) $this->kernel->handle($request)->getContent(), ENT_QUOTES);

    expect($request->getLocale())->toBe('de_DE');
    // The legend's msgid is no longer in the shipped .po files, so only
    // graph_template_input.de_DE.yaml can supply this legacy translation.
    expect($html)->toContain('<legend>Zugeordnete Diagramm Elemente</legend>')
        ->toContain('Element #1: LINE1 (AVERAGE)')
        ->not->toContain('Associated Graph Items');
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

function xpath(Response $response): \DOMXPath
{
    $document = new \DOMDocument();
    expect(@$document->loadHTML('<?xml encoding="UTF-8">' . (string) $response->getContent()))->toBeTrue();
    return new \DOMXPath($document);
}

/** @return array<string, string> */
function options(\DOMXPath $xpath): array
{
    $options = [];
    foreach ($xpath->query('//select[@name="graph_template_input[column_name]"]/option') as $option) {
        $options[$option->getAttribute('value')] = $option->textContent;
    }
    return $options;
}

/** @param array<string, mixed> $fields */
function postForm(string $uri, string $prefix, array $fields): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', [$prefix => $fields + ['_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost']));
}
