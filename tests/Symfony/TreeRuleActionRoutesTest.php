<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TreeRuleActionRoutes;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\TreeRuleStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\TreeRule;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// The Tree Rule list's Delete, Duplicate, Enable and Disable confirmations and writes.

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->authorizationFails = false;
    $this->readFails = false;
    $this->reads = 0;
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

    $store = $this->createMock(TreeRuleStore::class);
    $rules = [3 => new TreeRule(3, 'Disks <i>', 3, 0, 1, 1, false, REVISION), 7 => new TreeRule(7, 'Traffic <b>', 1, 0, 1, 1, true, REVISION)];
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
                in_array('stale', $revisions, true) => throw new \InvalidArgumentException('The tree rule changed since you opened this form. Reload before saving.'),
                in_array('gone', $revisions, true) => throw new \InvalidArgumentException('One or more selected Tree Rules no longer exist.'),
                in_array('revoked', $revisions, true) => throw new AutomationTemplateAccessDenied(false),
                in_array('remote', $revisions, true) => throw new \RuntimeException('Tree Rules must be changed on the primary collector.'),
                ($arguments[3] ?? null) === '' => throw new \InvalidArgumentException('The name format must give every copy a name of 1 to 255 characters.'),
                default => $this->bulk[] = [$method, $arguments],
            };
        });
    }
    $container->set(TreeRuleStore::class, $store);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['delete', 'duplicate', 'enable', 'disable'] as $operation) {
            $path = '/automation/tree-rules/actions/' . $operation . '?ids[]=7';
            expect(get($path)->getStatusCode())->toBe($status, $path)
                ->and(submit($path, ['automation_tree_rule_action' => action([7])])->getStatusCode())->toBe($status, $path);
        }
    }
    expect($this->reads)->toBe(0)
        ->and($this->bulk)->toBe([]);
});

test('bulk confirmation lists the selection and refuses malformed ones before reading', function (): void {
    $action = '/automation/tree-rules/actions/';
    $response = get($action . 'delete?ids[]=7&ids[]=3&ids[]=7');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $page = (string) $response->getContent();
    expect($page)->toContain('Click Continue to delete the following Tree Rules with their Object Selection and Tree Creation Criteria.')
        ->toContain('<li>Disks &lt;i&gt;</li>')
        ->toContain('<li>Traffic &lt;b&gt;</li>')
        ->toContain('name="automation_tree_rule_action[selection]" value="[3,7]"')
        ->toContain('action="/automation/tree-rules/actions/delete?ids%5B0%5D=3&amp;ids%5B1%5D=7"')
        ->toContain('href="/automation/tree-rules"')
        ->not->toContain('name_format');
    // CSP: the page carries no inline script or handler.
    expect($page)->not->toMatch('/<script(?![^>]*\bsrc=)|\son[a-z]+=/i')
        ->and($this->kernel->handle(Request::create($action . 'delete?ids[]=7', 'HEAD'))->getContent())->toBe('');

    foreach (['enable' => 'Click Continue to enable the following Tree Rules. Make sure that they have been tested successfully.',
        'disable' => 'Click Continue to disable the following Tree Rules.'] as $operation => $intro) {
        $confirmation = (string) get($action . $operation . '?ids[]=7')->getContent();
        expect($confirmation)->toInclude($intro, $operation)
            ->not->toInclude('name_format', $operation);
    }
    $duplicate = (string) get($action . 'duplicate?ids[]=7')->getContent();
    expect($duplicate)->toContain('name="automation_tree_rule_action[name_format]"')
        ->toContain('value="&lt;rule_name&gt; (1)"')
        ->toContain('maxlength="255"')
        ->toContain('Title Format');

    $reads = $this->reads;
    expect((string) get($action . 'delete')->getContent())->toContain('Select at least one Tree Rule.')
        ->and((string) get($action . 'enable?' . http_build_query(['ids' => array_map('strval', range(1, 101))]))->getContent())->toContain('Select at most 100 Tree Rules at a time.');
    foreach (['', 'ids=7', 'ids[]=x', 'ids[]=0', 'ids[]=07', 'ids[]=1e2', 'ids[]=-7', 'ids[]=7.0', 'ids[]=16777216', 'ids[]=999999999', 'ids[a]=7', 'ids[][]=7', 'ids[]=7&ids[]=',
        http_build_query(['ids' => array_map('strval', range(1, 101))])] as $query) {
        foreach (['delete', 'duplicate', 'enable', 'disable'] as $operation) {
            expect(get($action . $operation . '?' . $query)->getStatusCode())->toBe(400, $query)
                ->and(submit($action . $operation . '?' . $query, ['automation_tree_rule_action' => action([7])])->getStatusCode())->toBe(400, $query);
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
    $delete = '/automation/tree-rules/actions/delete?ids[]=3&ids[]=7';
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
        expect(submit($delete, ['automation_tree_rule_action' => $body])->getStatusCode())->toBe(422, $case);
    }
    expect(submit($delete, ['automation_tree_rule_action' => $fields], 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and($this->bulk)->toBe([]);

    foreach (['stale' => 409, 'gone' => 404, 'remote' => 502] as $revision => $status) {
        $refused = submit($delete, ['automation_tree_rule_action' => ['revisions' => json_encode(['3' => REVISION, '7' => $revision])] + $fields]);
        expect($refused->getStatusCode())->toBe($status, $revision)
            ->and((string) $refused->getContent())->not->toContain('primary collector');
    }
    foreach (['delete' => 'Delete', 'duplicate' => 'Duplicate', 'enable' => 'Enable', 'disable' => 'Disable'] as $operation => $label) {
        $uri = '/automation/tree-rules/actions/' . $operation . '?ids[]=3&ids[]=7';
        $extra = $operation === 'duplicate' ? ['name_format' => TreeRule::NAME_FORMAT] : [];
        $uncertain = submit($uri, ['automation_tree_rule_action' => ['revisions' => json_encode(['3' => REVISION, '7' => 'remote'])] + $extra + $fields]);
        expect($uncertain->getStatusCode())->toBe(502, $operation)
            ->and((string) $uncertain->getContent())->toInclude($label . ' outcome is uncertain. Check the Tree Rule list before retrying.', $operation);
        // Access revoked while the write runs is a denial, not an uncertain outcome.
        $revoked = submit($uri, ['automation_tree_rule_action' => ['revisions' => json_encode(['3' => REVISION, '7' => 'revoked'])] + $extra + $fields]);
        expect($revoked->getStatusCode())->toBe(403, $operation)
            ->and((string) $revoked->getContent())->toInclude('Access denied.', $operation);
    }
    expect($this->bulk)->toBe([]);

    $deleted = submit($delete, ['automation_tree_rule_action' => $fields]);
    expect($deleted->getStatusCode())->toBe(303)
        ->and($deleted->headers->get('Location'))->toBe('/automation/tree-rules')
        ->and((string) $deleted->headers->get('Cache-Control'))->toContain('no-store');
    $revisions = [3 => REVISION, 7 => REVISION];
    expect($this->bulk)->toBe([['deleteRules', [42, [3, 7], $revisions]]]);
    foreach (['enable' => true, 'disable' => false] as $operation => $enabled) {
        expect(submit('/automation/tree-rules/actions/' . $operation . '?ids[]=3&ids[]=7', ['automation_tree_rule_action' => $fields])->getStatusCode())->toBe(303)
            ->and($this->bulk[array_key_last($this->bulk)])->toBe(['setEnabled', [42, [3, 7], $revisions, $enabled]]);
    }

    $duplicate = '/automation/tree-rules/actions/duplicate?ids[]=7';
    $one = ['name_format' => ' <rule_name> copy '] + action([7]);
    expect(submit($duplicate, ['automation_tree_rule_action' => ['name_format' => ''] + $one])->getStatusCode())->toBe(422)
        ->and(submit($duplicate, ['automation_tree_rule_action' => ['name_format' => ['<rule_name>']] + $one])->getStatusCode())->toBe(422)
        ->and($this->bulk)->toHaveCount(3)
        ->and(submit($duplicate, ['automation_tree_rule_action' => $one])->getStatusCode())->toBe(303);
    // The format is passed as typed; legacy did not trim it either.
    expect($this->bulk[3])->toBe(['duplicateRules', [42, [7], [7 => REVISION], ' <rule_name> copy ']]);
});

test('bulk backend failures become bad gateway without writing', function (): void {
    $action = '/automation/tree-rules/actions/enable?ids[]=7';
    $this->authorizationFails = true;
    $response = get($action);
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->toContain('Unable to load Tree Rules. Reload before retrying.')
        ->and(submit($action, ['automation_tree_rule_action' => action([7])])->getStatusCode())->toBe(502)
        ->and($this->reads)->toBe(0);

    $this->authorizationFails = false;
    $this->readFails = true;
    $response = get($action);
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->toContain('Unable to load Tree Rules. Reload before retrying.')
        ->and($this->reads)->toBe(1)
        ->and($this->bulk)->toBe([]);
});

test('bulk pages keep every link and redirect below a subdirectory', function (): void {
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/automation/tree-rules/actions/duplicate?ids[]=7', server: $server))->getContent();
    expect($page)->toContain('action="/cacti/app.php/automation/tree-rules/actions/duplicate?ids%5B0%5D=7"')
        ->toContain('href="/cacti/app.php/automation/tree-rules"');
    $disabled = $this->kernel->handle(Request::create('/cacti/app.php/automation/tree-rules/actions/disable?ids[]=7', 'POST', ['automation_tree_rule_action' => action([7])], server: $server));
    expect($disabled->headers->get('Location'))->toBe('/cacti/app.php/automation/tree-rules');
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

/** @param array<string, mixed> $body */
function submit(string $uri, array $body, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $body, server: ['HTTP_ORIGIN' => $origin]));
}
