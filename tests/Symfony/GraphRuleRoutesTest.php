<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphRuleRoutes;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\GraphRuleStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\GraphRule;
use Kadupul\Automation\Domain\GraphRuleChange;
use Kadupul\Automation\Domain\GraphRuleRejected;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
/** The browser submission of the stored rule; an unchecked box is absent. */
const FIELDS = ['name' => 'Traffic <b>', 'snmp_query_id' => '1', 'graph_type_id' => '12', 'enabled' => '1', 'revision' => REVISION, '_token' => 'csrf-token'];

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->authorizationFails = false;
    $this->readFails = false;
    $this->reads = 0;
    $this->reject = null;
    $this->configuration = ['collector_id' => 1];
    $this->writes = [];
    $this->bulk = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
        $this->denied => throw new AutomationTemplateAccessDenied(false),
        $this->authorizationFails => throw new \RuntimeException('authorization backend down'),
        default => $this->actor,
    });
    $container->set(AutomationTemplateAccess::class, $access);

    $store = $this->createMock(GraphRuleStore::class);
    $store->method('choices')->willReturnCallback(function (): array {
        $this->reads++;
        return ['queries' => [3 => 'Disks <i>', 1 => 'Interfaces'], 'graphTypes' => [2 => ['query' => 1, 'name' => 'Bits'], 12 => ['query' => 1, 'name' => 'Bits (64-bit)'],
            17 => ['query' => 3, 'name' => 'Used <u>']]];
    });
    $store->method('find')->willReturnCallback(function (int $id): ?GraphRule {
        $this->reads++;
        return $id === 7 ? new GraphRule(7, 'Traffic <b>', 1, 12, true, REVISION) : null;
    });
    $store->method('save')->willReturnCallback(function (int $actor, ?int $id, GraphRuleChange $change, ?string $revision): int {
        if ($this->reject !== null) {
            throw $this->reject;
        }
        if ($revision === 'stale') {
            throw new \InvalidArgumentException('The graph rule changed since you opened this form. Reload before saving.');
        }
        $this->writes[] = [$actor, $id, $change, $revision];
        return $id ?? 8;
    });
    $rules = [3 => new GraphRule(3, 'Disks <i>', 3, 17, false, REVISION), 7 => new GraphRule(7, 'Traffic <b>', 1, 12, true, REVISION)];
    $store->method('findRules')->willReturnCallback(function (array $ids) use ($rules): array {
        $this->reads++;
        if ($this->readFails) {
            throw new \RuntimeException('database unavailable');
        }
        return array_intersect_key($rules, array_flip($ids));
    });
    foreach (['deleteRules', 'duplicateRules', 'setEnabled'] as $method) {
        $store->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method): void {
            $revisions = is_array($arguments[2]) ? $arguments[2] : [];
            match (true) {
                in_array('stale', $revisions, true) => throw new \InvalidArgumentException('The graph rule changed since you opened this form. Reload before saving.'),
                in_array('gone', $revisions, true) => throw new \InvalidArgumentException('One or more selected Graph Rules no longer exist.'),
                in_array('revoked', $revisions, true) => throw new AutomationTemplateAccessDenied(false),
                in_array('remote', $revisions, true) => throw new \RuntimeException('Graph Rules must be changed on the primary collector.'),
                ($arguments[3] ?? null) === '' => throw new \InvalidArgumentException('The name format must give every copy a name of 1 to 255 characters.'),
                default => $this->bulk[] = [$method, $arguments],
            };
        });
    }
    $container->set(GraphRuleStore::class, $store);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => $this->configuration);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['/automation/graph-rules/new', '/automation/graph-rules/7/edit', '/automation/graph-rules/actions/delete?ids[]=7', '/automation/graph-rules/actions/duplicate?ids[]=7',
            '/automation/graph-rules/actions/enable?ids[]=7', '/automation/graph-rules/actions/disable?ids[]=7'] as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path)
                ->and(post($path, FIELDS)->getStatusCode())->toBe($status, $path)
                ->and(submit($path, ['automation_graph_rule_action' => action([7])])->getStatusCode())->toBe($status, $path);
        }
    }
    expect($this->reads)->toBe(0)
        ->and($this->writes)->toBe([])
        ->and($this->bulk)->toBe([]);
});

test('editor escapes stored text and groups graph types by data query', function (): void {
    $response = get('/automation/graph-rules/7/edit');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $page = (string) $response->getContent();
    foreach (['Rule Selection [edit: Traffic &lt;b&gt;]', 'Disks &lt;i&gt;', 'Used &lt;u&gt;', '/automation/graph-rules/7/criteria"'] as $text) {
        expect($page)->toContain($text);
    }
    expect($page)->not->toContain('Traffic <b>')
        ->toMatch('/<optgroup label="Interfaces">\s*<option value="2">Bits<\/option>\s*<option value="12" selected="selected">Bits \(64-bit\)<\/option>/')
        ->toMatch('/<input type="checkbox"[^>]*name="graph_rule\[enabled\]"[^>]*checked="checked"/');
    foreach (['/automation/graph-rules/9/edit', '/automation/graph-rules/0/edit', '/automation/graph-rules/99999999999/edit'] as $missing) {
        expect(get($missing)->getStatusCode())->toBe(404, $missing);
    }
    $new = (string) get('/automation/graph-rules/new')->getContent();
    expect($new)->toContain('Rule Selection [new]');
    // The first Data Query by name is preselected, as legacy's drop-down showed it.
    expect($new)->toMatch('/<option value="3" selected="selected">Disks &lt;i&gt;<\/option>/')
        ->not->toContain('/criteria')
        ->and(get('/automation/graph-rules/7/edit?saved[]=1')->getStatusCode())->toBe(200)
        ->and((string) get('/automation/graph-rules/7/edit?saved=1')->getContent())->toContain('Graph rule saved.');
});

test('invalid submissions are refused before the store', function (): void {
    $cases = [
        'missing token' => array_diff_key(FIELDS, ['_token' => true]),
        'extra field' => ['extra' => '1'] + FIELDS,
        'empty name' => ['name' => ' '] + FIELDS,
        'multi-line name' => ['name' => "a\nb"] + FIELDS,
        'unlisted Data Query' => ['snmp_query_id' => '2'] + FIELDS,
        'unlisted Graph Type' => ['graph_type_id' => '99<script>'] + FIELDS,
        'no Graph Type' => ['graph_type_id' => ''] + FIELDS,
        'array where a scalar is expected' => ['name' => ['x']] + FIELDS,
    ];
    foreach ($cases as $name => $fields) {
        $response = post('/automation/graph-rules/7/edit', $fields);
        expect($response->getStatusCode())->toBe(422, $name)
            ->and((string) $response->getContent())->not->toInclude('<script>', $name);
    }
    expect($this->writes)->toBe([])
        ->and(post('/automation/graph-rules/7/edit', ['revision' => 'stale'] + FIELDS)->getStatusCode())->toBe(409);
    // A Graph Type of another Data Query passes the form and is refused by the store on its field.
    $this->reject = new GraphRuleRejected('Choose a Graph Type of the selected Data Query.', [], 'graph_type_id');
    $rejected = post('/automation/graph-rules/7/edit', ['graph_type_id' => '17'] + FIELDS);
    expect($rejected->getStatusCode())->toBe(422)
        ->and((string) $rejected->getContent())->toContain('Choose a Graph Type of the selected Data Query.');
});

test('valid submissions save through the store', function (): void {
    $saved = post('/automation/graph-rules/7/edit', array_diff_key(['name' => ' Traffic '] + FIELDS, ['enabled' => true]));
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/automation/graph-rules/7/edit?saved=1');
    [$actor, $id, $change, $revision] = $this->writes[0];
    expect([$actor, $id, $revision])->toBe([42, 7, REVISION])
        ->and($change->columns())->toBe(['name' => 'Traffic', 'snmp_query_id' => 1, 'graph_type_id' => 12, 'enabled' => '']);

    $created = post('/automation/graph-rules/new', ['snmp_query_id' => '3', 'graph_type_id' => '17', 'revision' => ''] + FIELDS);
    expect($created->headers->get('Location'))->toBe('/automation/graph-rules/8/edit?saved=1')
        ->and([$this->writes[1][1], $this->writes[1][3], $this->writes[1][2]->snmpQueryId, $this->writes[1][2]->graphTypeId])->toBe([null, null, 3, 17]);
});

test('the editor renders in the configured locale', function (): void {
    // The locale subscriber selects the forced installation locale for a signed-in browser, as production does.
    $this->configuration['forced_locale'] = 'fr-FR';
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $container->set(LocalePreference::class, $this->createMock(LocalePreference::class));
    $page = (string) $this->kernel->handle(Request::create('/automation/graph-rules/7/edit', 'GET', [], ['Cacti' => 'fixture']))->getContent();
    expect($page)->toContain('<html lang="fr">');
    foreach (['Sélection de règle [modifier : Traffic &lt;b&gt;]', 'Requête de données', 'Type de graphique', 'Activer la règle'] as $text) {
        expect($page)->toContain($text);
    }
});

test('bulk confirmation lists the selection and refuses malformed ones before reading', function (): void {
    $action = '/automation/graph-rules/actions/';
    $response = get($action . 'delete?ids[]=7&ids[]=3&ids[]=7');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $page = (string) $response->getContent();
    expect($page)->toContain('Click Continue to delete the following Graph Rules with their Device Selection and Graph Creation Criteria.')
        ->toContain('<li>Disks &lt;i&gt;</li>')
        ->toContain('<li>Traffic &lt;b&gt;</li>')
        ->toContain('name="automation_graph_rule_action[selection]" value="[3,7]"')
        ->toContain('action="/automation/graph-rules/actions/delete?ids%5B0%5D=3&amp;ids%5B1%5D=7"')
        ->toContain('href="/automation/graph-rules"')
        ->not->toContain('name_format');
    // CSP: the page carries no inline script or handler.
    expect($page)->not->toMatch('/<script(?![^>]*\bsrc=)|\son[a-z]+=/i')
        ->and($this->kernel->handle(Request::create($action . 'delete?ids[]=7', 'HEAD'))->getContent())->toBe('');

    foreach (['enable' => 'Click Continue to enable the following Graph Rules. Make sure that they have been tested successfully.',
        'disable' => 'Click Continue to disable the following Graph Rules.'] as $operation => $intro) {
        $confirmation = (string) get($action . $operation . '?ids[]=7')->getContent();
        expect($confirmation)->toInclude($intro, $operation)
            ->not->toInclude('name_format', $operation);
    }
    $duplicate = (string) get($action . 'duplicate?ids[]=7')->getContent();
    expect($duplicate)->toContain('name="automation_graph_rule_action[name_format]"')
        ->toContain('value="&lt;rule_name&gt; (1)"')
        ->toContain('maxlength="255"')
        ->toContain('Title Format');

    $reads = $this->reads;
    expect((string) get($action . 'delete')->getContent())->toContain('Select at least one Graph Rule.')
        ->and((string) get($action . 'enable?' . http_build_query(['ids' => array_map('strval', range(1, 101))]))->getContent())->toContain('Select at most 100 Graph Rules at a time.');
    foreach (['', 'ids=7', 'ids[]=x', 'ids[]=0', 'ids[]=07', 'ids[]=1e2', 'ids[]=-7', 'ids[]=7.0', 'ids[]=16777216', 'ids[]=999999999', 'ids[a]=7', 'ids[][]=7', 'ids[]=7&ids[]=',
        http_build_query(['ids' => array_map('strval', range(1, 101))])] as $query) {
        foreach (['delete', 'duplicate', 'enable', 'disable'] as $operation) {
            expect(get($action . $operation . '?' . $query)->getStatusCode())->toBe(400, $query)
                ->and(submit($action . $operation . '?' . $query, ['automation_graph_rule_action' => action([7])])->getStatusCode())->toBe(400, $query);
        }
    }
    expect($this->reads)->toBe($reads)
        ->and(get($action . 'delete?ids[]=7&ids[]=9')->getStatusCode())->toBe(404)
        ->and(get($action . 'purge?ids[]=7')->getStatusCode())->toBe(404)
        ->and(get($action . 'delete?' . http_build_query(['ids' => array_fill(0, 100, '7')]))->getStatusCode())->toBe(200);
    // The largest ID the column holds passes the parser and is then looked up.
    expect(get($action . 'delete?ids[]=16777215&ids[]=7')->getStatusCode())->toBe(404)
        ->and($this->bulk)->toBe([]);
});

test('bulk actions write only from a post with the token selection and revisions', function (): void {
    $delete = '/automation/graph-rules/actions/delete?ids[]=3&ids[]=7';
    $fields = action([3, 7]);
    foreach ([
        'missing token' => array_diff_key($fields, ['_token' => true]),
        'extra field' => $fields + ['drp_action' => '99'],
        'name format on a delete' => $fields + ['name_format' => '<rule_name>'],
        'another selection' => ['selection' => '[7]'] + $fields,
        'text ids' => ['selection' => '["3","7"]'] + $fields,
        'malformed selection' => ['selection' => '['] + $fields,
        'array selection' => ['selection' => ['3', '7']] + $fields,
        'revisions for other rules' => ['revisions' => json_encode(['3' => REVISION, '5' => REVISION])] + $fields,
        'missing revision' => ['revisions' => json_encode(['3' => REVISION])] + $fields,
        'non-text revision' => ['revisions' => '{"3":1,"7":2}'] + $fields,
        'nested revisions' => ['revisions' => '{"3":{"a":"b"},"7":"x"}'] + $fields,
        'malformed revisions' => ['revisions' => 'null'] + $fields,
    ] as $case => $body) {
        expect(submit($delete, ['automation_graph_rule_action' => $body])->getStatusCode())->toBe(422, $case);
    }
    expect(submit($delete, ['automation_graph_rule_action' => $fields], 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and($this->bulk)->toBe([]);

    foreach (['stale' => 409, 'gone' => 404, 'remote' => 502] as $revision => $status) {
        $refused = submit($delete, ['automation_graph_rule_action' => ['revisions' => json_encode(['3' => REVISION, '7' => $revision])] + $fields]);
        expect($refused->getStatusCode())->toBe($status, $revision)
            ->and((string) $refused->getContent())->not->toContain('primary collector');
    }
    foreach (['delete' => 'Delete', 'duplicate' => 'Duplicate', 'enable' => 'Enable', 'disable' => 'Disable'] as $operation => $label) {
        $uri = '/automation/graph-rules/actions/' . $operation . '?ids[]=3&ids[]=7';
        $extra = $operation === 'duplicate' ? ['name_format' => GraphRule::NAME_FORMAT] : [];
        $uncertain = submit($uri, ['automation_graph_rule_action' => ['revisions' => json_encode(['3' => REVISION, '7' => 'remote'])] + $extra + $fields]);
        expect($uncertain->getStatusCode())->toBe(502, $operation)
            ->and((string) $uncertain->getContent())->toInclude($label . ' outcome is uncertain. Check the Graph Rule list before retrying.', $operation);
        // Access revoked while the write runs is a denial, not an uncertain outcome.
        $revoked = submit($uri, ['automation_graph_rule_action' => ['revisions' => json_encode(['3' => REVISION, '7' => 'revoked'])] + $extra + $fields]);
        expect($revoked->getStatusCode())->toBe(403, $operation)
            ->and((string) $revoked->getContent())->toInclude('Access denied.', $operation);
    }
    expect($this->bulk)->toBe([]);

    $deleted = submit($delete, ['automation_graph_rule_action' => $fields]);
    expect($deleted->getStatusCode())->toBe(303)
        ->and($deleted->headers->get('Location'))->toBe('/automation/graph-rules')
        ->and((string) $deleted->headers->get('Cache-Control'))->toContain('no-store');
    $revisions = [3 => REVISION, 7 => REVISION];
    expect($this->bulk)->toBe([['deleteRules', [42, [3, 7], $revisions]]]);
    foreach (['enable' => true, 'disable' => false] as $operation => $enabled) {
        expect(submit('/automation/graph-rules/actions/' . $operation . '?ids[]=3&ids[]=7', ['automation_graph_rule_action' => $fields])->getStatusCode())->toBe(303)
            ->and($this->bulk[array_key_last($this->bulk)])->toBe(['setEnabled', [42, [3, 7], $revisions, $enabled]]);
    }

    $duplicate = '/automation/graph-rules/actions/duplicate?ids[]=7';
    $one = ['name_format' => ' <rule_name> copy '] + action([7]);
    expect(submit($duplicate, ['automation_graph_rule_action' => ['name_format' => ''] + $one])->getStatusCode())->toBe(422)
        ->and(submit($duplicate, ['automation_graph_rule_action' => ['name_format' => ['<rule_name>']] + $one])->getStatusCode())->toBe(422)
        ->and($this->bulk)->toHaveCount(3)
        ->and(submit($duplicate, ['automation_graph_rule_action' => $one])->getStatusCode())->toBe(303);
    // The format is passed as typed; legacy did not trim it either.
    expect($this->bulk[3])->toBe(['duplicateRules', [42, [7], [7 => REVISION], ' <rule_name> copy ']]);
});

test('bulk backend failures become bad gateway without writing', function (): void {
    $action = '/automation/graph-rules/actions/enable?ids[]=7';
    $this->authorizationFails = true;
    $response = get($action);
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->toContain('Unable to load Graph Rules. Reload before retrying.')
        ->and(submit($action, ['automation_graph_rule_action' => action([7])])->getStatusCode())->toBe(502)
        ->and($this->reads)->toBe(0);

    $this->authorizationFails = false;
    $this->readFails = true;
    $response = get($action);
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->toContain('Unable to load Graph Rules. Reload before retrying.')
        ->and($this->reads)->toBe(1)
        ->and($this->bulk)->toBe([]);
});

test('bulk pages keep every link and redirect below a subdirectory', function (): void {
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/automation/graph-rules/actions/duplicate?ids[]=7', server: $server))->getContent();
    expect($page)->toContain('action="/cacti/app.php/automation/graph-rules/actions/duplicate?ids%5B0%5D=7"')
        ->toContain('href="/cacti/app.php/automation/graph-rules"');
    $disabled = $this->kernel->handle(Request::create('/cacti/app.php/automation/graph-rules/actions/disable?ids[]=7', 'POST', ['automation_graph_rule_action' => action([7])], server: $server));
    expect($disabled->headers->get('Location'))->toBe('/cacti/app.php/automation/graph-rules');
});

test('bulk pages render in the configured locale', function (): void {
    $this->configuration['forced_locale'] = 'fr-FR';
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $container->set(LocalePreference::class, $this->createMock(LocalePreference::class));
    $html = (string) $this->kernel->handle(Request::create('/automation/graph-rules/actions/duplicate?ids[]=7', 'GET', [], ['Cacti' => 'fixture']))->getContent();
    expect($html)->toContain('<html lang="fr">');
    foreach (['Dupliquer des règles de graphique', 'Format du titre', 'Continuer', 'Annuler', 'Traffic &lt;b&gt;', 'value="&lt;rule_name&gt; (1)"'] as $text) {
        expect($html)->toContain($text);
    }
});

test('an offline collector does not serve the bulk actions from local data', function (): void {
    $directory = sys_get_temp_dir() . '/graph-rules-offline-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n");
    try {
        $requests = new RequestStack();
        $request = Request::create('/automation/graph-rules/actions/delete');
        $request->attributes->set('_route', 'automation_graph_rule_action');
        $requests->push($request);
        expect(fn() => (new InstallationConfiguration($directory, $requests))->values())->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('requires the primary MySQL installation');
        }, message: 'An offline collector configured the Graph Rule bulk actions.');
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

/**
 * The confirmation form's fields for these rules, each at the fixture revision.
 *
 * @param list<int> $ids
 * @return array<string, string>
 */
function action(array $ids): array
{
    return ['selection' => json_encode($ids, JSON_THROW_ON_ERROR), 'revisions' => json_encode(array_fill_keys(array_map('strval', $ids), REVISION), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT), '_token' => 'csrf-token'];
}

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', ['graph_rule' => $fields], server: ['HTTP_ORIGIN' => 'http://localhost']));
}

/** @param array<string, mixed> $body */
function submit(string $uri, array $body, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $body, server: ['HTTP_ORIGIN' => $origin]));
}
