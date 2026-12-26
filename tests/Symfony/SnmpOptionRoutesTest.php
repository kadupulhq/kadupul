<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SnmpOptionRoutes;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\SnmpOptionStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\SnmpOptionEntries;
use Kadupul\Automation\Domain\SnmpOptionEntry;
use Kadupul\Automation\Domain\SnmpOptionEntryChange;
use Kadupul\Automation\Domain\SnmpOptionSet;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ORDER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const ENTRY = ['snmp_version' => '2', 'snmp_port' => '161', 'snmp_timeout' => '500', 'snmp_retries' => '3', 'max_oids' => '10', 'bulk_walk_size' => '-1',
    'snmp_auth_protocol' => '[None]', 'snmp_priv_protocol' => '[None]', 'snmp_context' => '', 'snmp_engine_id' => '',
    'snmp_community' => '', 'snmp_username' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => '', 'revision' => REVISION, '_token' => 'csrf-token'];

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->authorizationFails = false;
    $this->readFails = false;
    $this->reads = 0;
    $this->writes = [];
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

    $sets = [3 => new SnmpOptionSet(3, 'Core <b>', REVISION), 4 => new SnmpOptionSet(4, 'Edge', REVISION)];
    $entries = [
        5 => new SnmpOptionEntry(5, 3, 1, 3, 161, 500, 3, 10, -1, 'SHA', 'AES', 'ctx', '', REVISION),
        6 => new SnmpOptionEntry(6, 3, 2, 2, 1161, 900, 2, 20, 0, '[None]', '[None]', '', '', REVISION),
    ];
    $store = $this->createMock(SnmpOptionStore::class);
    $store->method('entryDefaults')->willReturn((new SnmpOptionEntry(0, 0, 0, 2, 161, 500, 3, 10, 0, '[None]', '[None]', '', '', ''))->settings());
    $store->method('findSet')->willReturnCallback(function (int $id) use ($sets): ?SnmpOptionSet {
        $this->reads++;
        return $sets[$id] ?? null;
    });
    $store->method('findSets')->willReturnCallback(function (array $ids) use ($sets): array {
        $this->reads++;
        if ($this->readFails) {
            throw new \RuntimeException('database unavailable');
        }
        return array_intersect_key($sets, array_flip($ids));
    });
    foreach (['deleteSets', 'duplicateSets'] as $method) {
        $store->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method): void {
            $revisions = is_array($arguments[2]) ? $arguments[2] : [];
            match (true) {
                in_array('stale', $revisions, true) => throw new \InvalidArgumentException('The SNMP Option Set changed since you opened this form. Reload before saving.'),
                in_array('gone', $revisions, true) => throw new \InvalidArgumentException('One or more selected SNMP Option Sets no longer exist.'),
                in_array('revoked', $revisions, true) => throw new AutomationTemplateAccessDenied(false),
                in_array('remote', $revisions, true) => throw new \RuntimeException('SNMP Option Sets must be changed on the primary collector.'),
                ($arguments[3] ?? null) === '' => throw new \InvalidArgumentException('The name format must give every copy a name of 1 to 100 characters.'),
                default => $this->writes[] = [$method, $arguments],
            };
        });
    }
    $store->method('entries')->willReturn(new SnmpOptionEntries(array_values($entries), ORDER));
    $store->method('findEntry')->willReturnCallback(fn(int $set, int $id): ?SnmpOptionEntry => $set === 3 ? ($entries[$id] ?? null) : null);
    foreach (['saveSet', 'saveEntry', 'deleteEntry', 'moveEntry'] as $method) {
        $store->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method): int {
            if (str_contains(json_encode(array_filter($arguments, 'is_string'), JSON_THROW_ON_ERROR), 'stale')) {
                throw new \InvalidArgumentException('The SNMP entry changed since you opened this form. Reload before saving.');
            }
            $this->writes[] = [$method, $arguments];
            return 3;
        });
    }
    $container->set(SnmpOptionStore::class, $store);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    $paths = ['/automation/snmp-options/new', '/automation/snmp-options/3/edit', '/automation/snmp-options/3/entries/new',
        '/automation/snmp-options/3/entries/5/edit', '/automation/snmp-options/3/entries/5/delete',
        '/automation/snmp-options/actions/delete?ids[]=3', '/automation/snmp-options/actions/duplicate?ids[]=3', '/automation/snmp-options/legacy?action=edit&id=3'];
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach ($paths as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path)
                ->and(post($path, [])->getStatusCode())->toBe($status, $path);
        }
        expect(post('/automation/snmp-options/3/entries/5/move/down', ['automation_snmp_entry_order_5' => ['revision' => ORDER, '_token' => 'csrf-token']])->getStatusCode())->toBe($status);
    }
    expect($this->reads)->toBe(0)
        ->and($this->writes)->toBe([]);
});

test('set page escapes the name lists entries and saves through the store', function (): void {
    $page = (string) get('/automation/snmp-options/3/edit')->getContent();
    expect($page)->toContain('Core &lt;b&gt;')
        ->not->toContain('Core <b>')
        ->toContain('/automation/snmp-options/3/entries/5/edit')
        ->toContain('/automation/snmp-options/3/entries/new');
    // Only the first entry moves down and only the last moves up.
    expect($page)->toContain('/automation/snmp-options/3/entries/5/move/down')
        ->not->toContain('/automation/snmp-options/3/entries/5/move/up')
        ->toContain('/automation/snmp-options/3/entries/6/move/up')
        ->and(get('/automation/snmp-options/9/edit')->getStatusCode())->toBe(404)
        ->and(get('/automation/snmp-options/9999999999/edit')->getStatusCode())->toBe(404);

    expect(post('/automation/snmp-options/3/edit', ['automation_snmp_option' => ['name' => 'Renamed', 'revision' => REVISION]])->getStatusCode())->toBe(422)
        ->and(post('/automation/snmp-options/3/edit', ['automation_snmp_option' => ['name' => 'Renamed', 'revision' => REVISION, 'extra' => '1', '_token' => 'csrf-token']])->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([])
        ->and(post('/automation/snmp-options/3/edit', ['automation_snmp_option' => ['name' => 'Renamed', 'revision' => 'stale', '_token' => 'csrf-token']])->getStatusCode())->toBe(409);
    $saved = post('/automation/snmp-options/3/edit', ['automation_snmp_option' => ['name' => 'Renamed', 'revision' => REVISION, '_token' => 'csrf-token']]);
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/automation/snmp-options/3/edit?saved=1')
        ->and($this->writes[0])->toBe(['saveSet', [42, 3, 'Renamed', REVISION]]);
    post('/automation/snmp-options/new', ['automation_snmp_option' => ['name' => 'New', '_token' => 'csrf-token']]);
    expect($this->writes[1])->toBe(['saveSet', [42, null, 'New', null]])
        ->and((string) get('/automation/snmp-options/3/edit?saved=1')->getContent())->toContain('SNMP Option Set saved.');
    // An array where a flag is expected is ignored rather than raising an error.
    expect(get('/automation/snmp-options/3/edit?saved[]=1&entry[]=saved')->getStatusCode())->toBe(200);
});

test('entry editor never renders credentials and requires an explicit choice', function (): void {
    $page = (string) get('/automation/snmp-options/3/entries/5/edit')->getContent();
    expect($page)->toContain('<option value="keep" selected="selected">');
    foreach (['snmp_community', 'snmp_username', 'snmp_password', 'snmp_priv_passphrase'] as $field) {
        expect($page)->toMatch('/<input type="password"[^>]*name="automation_snmp_entry\[' . $field . '\]"(?![^>]*value="[^"])/', $field);
    }
    expect(get('/automation/snmp-options/3/entries/9/edit')->getStatusCode())->toBe(404)
        ->and(get('/automation/snmp-options/9/entries/5/edit')->getStatusCode())->toBe(404);

    $keep = ['keep_credentials' => 'keep'] + ENTRY;
    expect(post('/automation/snmp-options/3/entries/6/edit', ['automation_snmp_entry' => ['snmp_password' => 'typed-anyway'] + $keep])->getStatusCode())->toBe(422)
        ->and(post('/automation/snmp-options/3/entries/6/edit', ['automation_snmp_entry' => ['snmp_port' => ''] + $keep])->getStatusCode())->toBe(422)
        ->and(post('/automation/snmp-options/3/entries/6/edit', ['automation_snmp_entry' => ['snmp_version' => '0'] + $keep])->getStatusCode())->toBe(422);
    $rejected = post('/automation/snmp-options/3/entries/6/edit', ['automation_snmp_entry' => ['snmp_password' => 'typed-anyway'] + $keep]);
    expect((string) $rejected->getContent())->not->toContain('typed-anyway')
        ->and($this->writes)->toBe([]);

    $saved = post('/automation/snmp-options/3/entries/6/edit', ['automation_snmp_entry' => ['snmp_port' => '1161'] + $keep]);
    expect($saved->getStatusCode())->toBe(303)
        ->and($saved->headers->get('Location'))->toBe('/automation/snmp-options/3/edit?entry=saved');
    [$method, [$actor, $set, $entry, $change, $revision]] = $this->writes[0];
    expect([$method, $actor, $set, $entry, $revision, $change->keepCredentials, $change->settings['snmp_port']])->toBe(['saveEntry', 42, 3, 6, REVISION, true, 1161])
        ->and($change)->toBeInstanceOf(SnmpOptionEntryChange::class);

    // A new entry has no stored credentials, so the choice is absent and they are required.
    $new = (string) get('/automation/snmp-options/3/entries/new')->getContent();
    expect($new)->not->toContain('keep_credentials')
        ->and(post('/automation/snmp-options/3/entries/new', ['automation_snmp_entry' => ENTRY])->getStatusCode())->toBe(422);
    post('/automation/snmp-options/3/entries/new', ['automation_snmp_entry' => ['snmp_community' => 'public'] + ENTRY]);
    expect([$this->writes[1][1][2], $this->writes[1][1][4], $this->writes[1][1][3]->keepCredentials])->toBe([null, null, false]);
});

test('delete and move need a post with the shown revision', function (): void {
    $confirmation = (string) get('/automation/snmp-options/3/entries/5/delete')->getContent();
    expect($confirmation)->toContain('Click Continue to delete the following SNMP Option item.')
        ->toContain('Core &lt;b&gt;')
        ->and(post('/automation/snmp-options/3/entries/5/delete', ['snmp_option_entry_confirm' => ['revision' => REVISION]])->getStatusCode())->toBe(422)
        ->and(post('/automation/snmp-options/3/entries/5/delete', ['automation_snmp_entry_confirm' => ['revision' => 'stale', '_token' => 'csrf-token']])->getStatusCode())->toBe(409);
    $deleted = post('/automation/snmp-options/3/entries/5/delete', ['automation_snmp_entry_confirm' => ['revision' => REVISION, '_token' => 'csrf-token']]);
    expect($deleted->headers->get('Location'))->toBe('/automation/snmp-options/3/edit?entry=deleted')
        ->and($this->writes[0])->toBe(['deleteEntry', [42, 3, 5, REVISION]]);

    expect(get('/automation/snmp-options/3/entries/5/move/up')->getStatusCode())->toBe(405)
        ->and(post('/automation/snmp-options/3/entries/5/move/up', ['automation_snmp_entry_order_5' => ['revision' => ORDER]])->getStatusCode())->toBe(422)
        ->and(post('/automation/snmp-options/3/entries/5/move/up', ['automation_snmp_entry_order_6' => ['revision' => ORDER, '_token' => 'csrf-token']])->getStatusCode())->toBe(422)
        ->and(post('/automation/snmp-options/3/entries/5/move/up', ['automation_snmp_entry_order_5' => ['revision' => 'stale', '_token' => 'csrf-token']])->getStatusCode())->toBe(409);
    $moved = post('/automation/snmp-options/3/entries/6/move/up', ['automation_snmp_entry_order_6' => ['revision' => ORDER, '_token' => 'csrf-token']]);
    expect($moved->headers->get('Location'))->toBe('/automation/snmp-options/3/edit?entry=moved')
        ->and($this->writes[1])->toBe(['moveEntry', [42, 3, 6, -1, ORDER]])
        ->and(post('/automation/snmp-options/3/entries/6/move/left', ['automation_snmp_entry_order_6' => ['revision' => ORDER, '_token' => 'csrf-token']])->getStatusCode())->toBe(404);
});

test('bulk confirmation lists the selection and refuses malformed ones before reading', function (): void {
    $action = '/automation/snmp-options/actions/';
    $response = get($action . 'delete?ids[]=4&ids[]=3&ids[]=4');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $page = (string) $response->getContent();
    expect($page)->toContain('Click Continue to delete the following SNMP Option Sets and all their entries.')
        ->toContain('<li>Core &lt;b&gt;</li>')
        ->toContain('<li>Edge</li>')
        ->toContain('name="automation_snmp_option_action[selection]" value="[3,4]"')
        ->toContain('action="/automation/snmp-options/actions/delete?ids%5B0%5D=3&amp;ids%5B1%5D=4"')
        ->toContain('href="/automation/snmp-options"')
        ->not->toContain('name_format');
    // CSP: the page carries no inline script or handler.
    expect($page)->not->toMatch('/<script(?![^>]*\bsrc=)|\son[a-z]+=/i')
        ->and($this->kernel->handle(Request::create($action . 'delete?ids[]=3', 'HEAD'))->getContent())->toBe('');

    $duplicate = (string) get($action . 'duplicate?ids[]=3')->getContent();
    expect($duplicate)->toContain('name="automation_snmp_option_action[name_format]"')
        ->toContain('value="&lt;name&gt; (1)"')
        ->toContain('maxlength="255"');

    $reads = $this->reads;
    expect((string) get($action . 'delete')->getContent())->toContain('Select at least one SNMP Option Set.')
        ->and((string) get($action . 'delete?' . http_build_query(['ids' => array_map('strval', range(1, 101))]))->getContent())->toContain('Select at most 100 SNMP Option Sets at a time.');
    foreach (['', 'ids=3', 'ids[]=x', 'ids[]=0', 'ids[]=03', 'ids[]=1e2', 'ids[]=-3', 'ids[]=3.0', 'ids[]=4294967296', 'ids[]=99999999999', 'ids[a]=3', 'ids[][]=3', 'ids[]=3&ids[]=',
        http_build_query(['ids' => array_map('strval', range(1, 101))])] as $query) {
        foreach (['delete', 'duplicate'] as $operation) {
            expect(get($action . $operation . '?' . $query)->getStatusCode())->toBe(400, $query)
                ->and(post($action . $operation . '?' . $query, ['automation_snmp_option_action' => ['selection' => '[3]', 'revisions' => '{"3":"x"}', '_token' => 'csrf-token']])->getStatusCode())->toBe(400, $query);
        }
    }
    expect($this->reads)->toBe($reads)
        ->and(get($action . 'delete?ids[]=3&ids[]=9')->getStatusCode())->toBe(404)
        ->and(get($action . 'purge?ids[]=3')->getStatusCode())->toBe(404)
        ->and(get($action . 'delete?' . http_build_query(['ids' => array_fill(0, 100, '3')]))->getStatusCode())->toBe(200)
        ->and($this->writes)->toBe([]);
});

test('bulk actions write only from a post with the token selection and revisions', function (): void {
    $delete = '/automation/snmp-options/actions/delete?ids[]=3&ids[]=4';
    $fields = ['selection' => '[3,4]', 'revisions' => json_encode(['3' => REVISION, '4' => REVISION]), '_token' => 'csrf-token'];
    foreach ([
        'missing token' => array_diff_key($fields, ['_token' => true]),
        'extra field' => $fields + ['drp_action' => '1'],
        'name format on a delete' => $fields + ['name_format' => '<name>'],
        'another selection' => ['selection' => '[3]'] + $fields,
        'text ids' => ['selection' => '["3","4"]'] + $fields,
        'malformed selection' => ['selection' => '['] + $fields,
        'array selection' => ['selection' => ['3', '4']] + $fields,
        'revisions for other sets' => ['revisions' => json_encode(['3' => REVISION, '5' => REVISION])] + $fields,
        'missing revision' => ['revisions' => json_encode(['3' => REVISION])] + $fields,
        'non-text revision' => ['revisions' => '{"3":1,"4":2}'] + $fields,
        'nested revisions' => ['revisions' => '{"3":{"a":"b"},"4":"x"}'] + $fields,
        'malformed revisions' => ['revisions' => 'null'] + $fields,
    ] as $case => $body) {
        expect(post($delete, ['automation_snmp_option_action' => $body])->getStatusCode())->toBe(422, $case);
    }
    expect(post($delete, ['automation_snmp_option_action' => $fields], 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([]);

    foreach (['stale' => 409, 'gone' => 404, 'remote' => 502] as $revision => $status) {
        $refused = post($delete, ['automation_snmp_option_action' => ['revisions' => json_encode(['3' => REVISION, '4' => $revision])] + $fields]);
        expect($refused->getStatusCode())->toBe($status, $revision)
            ->and((string) $refused->getContent())->not->toContain('primary collector');
    }
    expect((string) post($delete, ['automation_snmp_option_action' => ['revisions' => json_encode(['3' => REVISION, '4' => 'remote'])] + $fields])->getContent())->toContain('Delete outcome is uncertain.');
    // Access revoked while the write runs is a denial, not an uncertain outcome.
    foreach (['delete' => $delete, 'duplicate' => '/automation/snmp-options/actions/duplicate?ids[]=3&ids[]=4'] as $operation => $uri) {
        $revoked = post($uri, ['automation_snmp_option_action' => ['revisions' => json_encode(['3' => REVISION, '4' => 'revoked'])] + ($operation === 'duplicate' ? ['name_format' => '<name> (1)'] : []) + $fields]);
        expect($revoked->getStatusCode())->toBe(403, $operation)
            ->and((string) $revoked->getContent())->toInclude('Access denied.', $operation)
            ->and((string) $revoked->getContent())->not->toInclude('outcome is uncertain', $operation);
    }
    $uncertain = post('/automation/snmp-options/actions/duplicate?ids[]=3&ids[]=4', ['automation_snmp_option_action' => ['revisions' => json_encode(['3' => REVISION, '4' => 'remote']), 'name_format' => '<name> (1)'] + $fields]);
    expect($uncertain->getStatusCode())->toBe(502)
        ->and((string) $uncertain->getContent())->toContain('Duplicate outcome is uncertain.')
        ->and($this->writes)->toBe([]);

    $deleted = post($delete, ['automation_snmp_option_action' => $fields]);
    expect($deleted->getStatusCode())->toBe(303)
        ->and($deleted->headers->get('Location'))->toBe('/automation/snmp-options')
        ->and((string) $deleted->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->writes)->toBe([['deleteSets', [42, [3, 4], [3 => REVISION, 4 => REVISION]]]]);

    $duplicate = '/automation/snmp-options/actions/duplicate?ids[]=3';
    $one = ['selection' => '[3]', 'revisions' => json_encode(['3' => REVISION]), 'name_format' => ' <name> copy ', '_token' => 'csrf-token'];
    expect(post($duplicate, ['automation_snmp_option_action' => ['name_format' => ''] + $one])->getStatusCode())->toBe(422)
        ->and(post($duplicate, ['automation_snmp_option_action' => ['name_format' => ['<name>']] + $one])->getStatusCode())->toBe(422)
        ->and($this->writes)->toHaveCount(1)
        ->and(post($duplicate, ['automation_snmp_option_action' => $one])->getStatusCode())->toBe(303);
    // The format is passed as typed; legacy did not trim it either.
    expect($this->writes[1])->toBe(['duplicateSets', [42, [3], [3 => REVISION], ' <name> copy ']]);
});

test('legacy entry navigates and never reads or writes', function (): void {
    $legacy = '/automation/snmp-options/legacy';
    foreach ([
        ['action' => 'actions', 'drp_action' => '1', 'chk_3' => 'on'],
        ['action' => 'actions', 'drp_action' => '1', 'selected_items' => 'a:1:{i:0;s:1:"3";}'],
        ['action' => 'actions', 'drp_action' => '2', 'selected_items' => 'a:1:{i:0;s:1:"3";}', 'name_format' => '<name> (1)'],
        ['action' => 'save', 'id' => '3', 'name' => 'Replayed'],
        ['action' => 'ajax_dnd', 'snmp_item' => ['line5', 'line6']],
        ['action' => ['actions']],
        [],
    ] as $body) {
        $response = post($legacy, $body);
        expect($response->getStatusCode())->toBe(409)
            ->and((string) $response->getContent())->toContain('This SNMP Option Set form has expired.');
    }
    foreach ([
        '?action=edit&id=3' => '/automation/snmp-options/3/edit',
        '?action=edit' => '/automation/snmp-options/new',
        '?action=edit&id=0&header=false' => '/automation/snmp-options/new',
        '?action=item_edit&id=3&item_id=5' => '/automation/snmp-options/3/entries/5/edit',
        '?action=item_edit&id=3' => '/automation/snmp-options/3/entries/new',
        '?action=item_edit&item_id=5' => '/automation/snmp-options',
        '?action=actions&drp_action=1' => '/automation/snmp-options',
        '?header=false' => '/automation/snmp-options',
        '?clear=1&header=false&filter=old' => '/automation/snmp-options',
        '?filter=core&rows=-1&header=false' => '/automation/snmp-options?filter=core&rows=-1',
        '?sort_column=v3entries&sort_direction=DESC&page=2' => '/automation/snmp-options?page=2&sort_column=v3entries&sort_direction=DESC',
        '' => '/automation/snmp-options',
    ] as $query => $location) {
        $response = get($legacy . $query);
        expect($response->getStatusCode())->toBe(302, $query)
            ->and($response->headers->get('Location'))->toBe($location, $query)
            ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    }
    foreach (['save', 'ajax_dnd', 'item_movedown', 'item_moveup', 'item_remove_confirm', 'item_remove'] as $action) {
        expect(get($legacy . '?action=' . $action . '&id=3&item_id=5')->getStatusCode())->toBe(409, $action);
    }
    foreach (['action=edit&id=x', 'action=edit&id[]=3', 'action=edit&id=03', 'action=edit&id=99999999999', 'action=item_edit&id=3&item_id=1e1', 'action[]=edit', 'action=other',
        'clear=2', 'rows=0', 'page=0', 'sort_column=snmp_password', 'sort_direction=down', 'filter[]=x'] as $query) {
        expect(get($legacy . '?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->reads)->toBe(0)
        ->and($this->writes)->toBe([]);
});

test('backend failures become bad gateway without reading or writing', function (): void {
    $action = '/automation/snmp-options/actions/delete?ids[]=3';
    $this->authorizationFails = true;
    foreach (['/automation/snmp-options/legacy?action=edit&id=3', $action] as $uri) {
        $response = get($uri);
        expect($response->getStatusCode())->toBe(502, $uri)
            ->and((string) $response->getContent())->toInclude('Unable to load SNMP Option Sets. Reload before retrying.', $uri);
    }
    expect(post($action, ['automation_snmp_option_action' => ['selection' => '[3]', 'revisions' => '{"3":"x"}', '_token' => 'csrf-token']])->getStatusCode())->toBe(502)
        ->and($this->reads)->toBe(0);

    $this->authorizationFails = false;
    $this->readFails = true;
    $response = get($action);
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->toContain('Unable to load SNMP Option Sets. Reload before retrying.')
        ->and($this->reads)->toBe(1)
        ->and($this->writes)->toBe([]);
});

test('subdirectory installs keep every link and redirect below their path', function (): void {
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/automation/snmp-options/actions/duplicate?ids[]=3', server: $server))->getContent();
    expect($page)->toContain('action="/cacti/app.php/automation/snmp-options/actions/duplicate?ids%5B0%5D=3"')
        ->toContain('href="/cacti/app.php/automation/snmp-options"');
    $fields = ['selection' => '[3]', 'revisions' => json_encode(['3' => REVISION]), '_token' => 'csrf-token'];
    $deleted = $this->kernel->handle(Request::create('/cacti/app.php/automation/snmp-options/actions/delete?ids[]=3', 'POST', ['automation_snmp_option_action' => $fields], server: $server));
    expect($deleted->headers->get('Location'))->toBe('/cacti/app.php/automation/snmp-options');
    // automation_snmp.php in the same directory forwards with this script name.
    $forwarded = LegacyPageForwarder::request(Request::create('/cacti/automation_snmp.php?action=edit&id=3', server: ['SCRIPT_NAME' => '/cacti/automation_snmp.php', 'SCRIPT_FILENAME' => '/srv/cacti/automation_snmp.php']), '/srv/cacti', '/automation/snmp-options/legacy');
    expect($this->kernel->handle($forwarded)->headers->get('Location'))->toBe('/cacti/app.php/automation/snmp-options/3/edit');
});

test('bulk pages follow the users french preference but not stored text', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $preference = $this->createMock(LocalePreference::class);
    $preference->method('preferredLocale')->willReturn('fr-FR');
    $container->set(LocalePreference::class, $preference);
    $request = Request::create('/automation/snmp-options/actions/duplicate?ids[]=3', cookies: ['Cacti' => 'fixture']);
    $html = (string) $this->kernel->handle($request)->getContent();
    expect($request->getLocale())->toBe('fr')
        ->and($html)->toContain('<html lang="fr">')
        ->toContain('Dupliquer des ensembles d’options SNMP')
        ->toContain('Format de nom')
        ->toContain('Core &lt;b&gt;');
    // The token the server replaces is not translated.
    expect($html)->toContain('value="&lt;name&gt; (1)"');
    $expired = $this->kernel->handle(Request::create('/automation/snmp-options/legacy', 'POST', ['action' => 'save'], ['Cacti' => 'fixture'], server: ['HTTP_ORIGIN' => 'http://localhost']));
    expect((string) $expired->getContent())->toContain('Ce formulaire d’ensemble d’options SNMP a expiré.');
});

test('an offline collector does not serve the bulk or legacy routes from local data', function (): void {
    $directory = sys_get_temp_dir() . '/snmp-options-offline-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n");
    try {
        foreach (['automation_snmp_option_action', 'automation_snmp_options_legacy'] as $route) {
            $requests = new RequestStack();
            $request = Request::create('/automation/snmp-options/legacy');
            $request->attributes->set('_route', $route);
            $requests->push($request);
            expect(fn() => (new InstallationConfiguration($directory, $requests))->values())->toThrow(function (\RuntimeException $error): void {
                expect($error->getMessage())->toContain('requires the primary MySQL installation');
            }, message: 'An offline collector configured ' . $route);
        }
    } finally {
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
}
