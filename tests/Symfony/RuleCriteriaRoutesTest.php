<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RuleCriteriaRoutes;

use Kadupul\Automation\Application\Port\AutomationRulePreview;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\RuleCriteriaStore;
use Kadupul\Automation\Application\Port\RuleFieldChoices;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\RuleCriteria;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleCriterion;
use Kadupul\Automation\Domain\RuleCriterionChange;
use Kadupul\Automation\Domain\RuleSummary;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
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
const ORDER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const BASE = '/automation/graph-rules/3/criteria';

beforeEach(function (): void {
    $this->actor = null;
    $this->sessionReads = PHP_INT_MAX;
    $this->denied = false;
    $this->authorizationFails = false;
    $this->readFails = false;
    $this->listFails = false;
    $this->choicesFail = false;
    $this->urlPath = '/';
    $this->preferredLocale = null;
    $this->itemCount = 2;
    $this->reads = [];
    $this->writes = [];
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
    // Both interfaces alias one native session service.
    $container->set(ConsoleAccess::class, $console);
    $realms = $this->createMock(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => $actor === 42 && in_array($realm, [8, 23], true));
    $container->set(RealmAccessChecker::class, $realms);
    $access = $this->createMock(AutomationTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
        $this->denied => throw new AutomationTemplateAccessDenied(false),
        $this->authorizationFails => throw new \RuntimeException('authorization backend down'),
        default => $this->actor,
    });
    $container->set(AutomationTemplateAccess::class, $access);

    $store = $this->createMock(RuleCriteriaStore::class);
    $store->method('rule')->willReturnCallback(function (RuleCriteriaKind $kind, int $id): ?RuleSummary {
        $this->reads[] = 'rule';
        if ($this->readFails) {
            throw new \RuntimeException('database unavailable');
        }
        return $id === 3 ? new RuleSummary(3, 'Traffic <b>') : null;
    });
    $store->method('criteria')->willReturnCallback(function (RuleCriteriaKind $kind): RuleCriteria {
        $this->reads[] = 'criteria';
        if ($this->readFails || $this->listFails) {
            throw new \RuntimeException('database unavailable');
        }
        $items = [];
        for ($index = 1; $index <= $this->itemCount; $index++) {
            $id = ($kind === RuleCriteriaKind::DeviceMatch ? 10 : 20) + $index;
            $items[] = new RuleCriterion($id, 3, $index, ['operation' => (string) ($index === 1 ? 0 : 1), 'field' => 'h.hostname', 'operator' => (string) ($index === 1 ? 0 : 1), 'pattern' => 'core <i>' . $index], REVISION);
        }
        return new RuleCriteria($items, ORDER);
    });
    $store->method('find')->willReturnCallback(function (RuleCriteriaKind $kind, int $rule, int $item): ?RuleCriterion {
        $this->reads[] = 'find';
        if ($this->readFails || $this->listFails) {
            throw new \RuntimeException('database unavailable');
        }
        return match ($item) {
            11 => new RuleCriterion(11, 3, 1, ['operation' => '1', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'core <i>'], REVISION),
            12 => new RuleCriterion(12, 3, 2, ['operation' => '0', 'field' => 'h.removed_column', 'operator' => '0', 'pattern' => ''], REVISION),
            default => null,
        };
    });
    foreach (['save', 'move', 'delete'] as $method) {
        $store->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method): int {
            $text = json_encode(array_filter($arguments, 'is_string'), JSON_THROW_ON_ERROR);
            match (true) {
                str_contains($text, 'stale') => throw new \InvalidArgumentException('The criterion changed since you opened this form. Reload before saving.'),
                str_contains($text, 'gone') => throw new \InvalidArgumentException('Criterion not found.'),
                str_contains($text, 'invalid') => throw new \InvalidArgumentException('Invalid criteria order.'),
                str_contains($text, 'revoked') => throw new AutomationTemplateAccessDenied(false),
                str_contains($text, 'broken') => throw new \RuntimeException('Rule criteria must be changed on the primary collector.'),
                default => $this->writes[] = [$method, $arguments],
            };
            return 11;
        });
    }
    $container->set(RuleCriteriaStore::class, $store);
    $choices = $this->createMock(RuleFieldChoices::class);
    $choices->method('choices')->willReturnCallback(function (): array {
        $this->reads[] = 'choices';
        if ($this->readFails || $this->choicesFail) {
            throw new \RuntimeException('database unavailable');
        }
        return [0 => 'Fixed String', 'ht.name' => 'HT: name - string(64)', 'h.hostname' => 'H: hostname - string(100) <x>'];
    });
    $container->set(RuleFieldChoices::class, $choices);
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => 1, 'url_path' => $this->urlPath]);
    $container->set(LegacyConfiguration::class, $configuration);

    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $pdo->exec('CREATE TABLE plugin_config(id INTEGER PRIMARY KEY, directory TEXT)');
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $preference = $this->createMock(LocalePreference::class);
    $preference->method('preferredLocale')->willReturnCallback(fn(): ?string => $this->preferredLocale);
    $container->set(LocalePreference::class, $preference);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before the store', function (): void {
    $paths = [BASE, BASE . '/device/new', BASE . '/device/11/edit', BASE . '/device/11/delete'];
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach ($paths as $path) {
            expect(get($path)->getStatusCode())->toBe($status, $path);
            // The page lists only; a post to it is refused by the router before any check.
            expect(post($path, [])->getStatusCode())->toBe($path === BASE ? 405 : $status, $path);
        }
        expect(post(BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => ORDER, '_token' => 'csrf-token']])->getStatusCode())->toBe($status);
    }
    expect($this->reads)->toBe([])
        ->and($this->writes)->toBe([]);
});

test('the page lists both tables escapes stored text and links only valid moves', function (): void {
    $response = get(BASE);
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $page = (string) $response->getContent();
    expect($page)->toContain('Rule criteria [edit: Traffic &lt;b&gt;]')
        ->not->toContain('Traffic <b>')
        ->toContain('core &lt;i&gt;2')
        ->not->toContain('core <i>');
    // Device Selection is native: edit, add, delete and moves.
    expect($page)->toContain(BASE . '/device/11/edit')
        ->toContain(BASE . '/device/new')
        ->toContain(BASE . '/device/11/delete')
        ->toContain(BASE . '/device/11/move/down')
        ->not->toContain(BASE . '/device/11/move/up')
        ->toContain(BASE . '/device/12/move/up')
        ->not->toContain(BASE . '/device/12/move/down');
    // Both lists expose scoped native editors and per-item ordering forms.
    expect($page)->toContain(BASE . '/graph/21/edit')
        ->toContain(BASE . '/graph/new')
        ->toContain('automation/graph-rules/3/preview/devices')
        ->toContain(BASE . '/graph/22/move/up')
        ->toContain('/automation/graph-rules/3/edit');
    // Each row has its own move form.
    expect(substr_count($page, '<form name="automation_rule_criterion_order_device_'))->toBe(2)
        ->and(substr_count($page, '<form name="automation_rule_criterion_order_graph_'))->toBe(2)
        ->and($page)->not->toMatch('/<script(?![^>]*\bsrc=)|\son[a-z]+=/i')
        ->toContain('<td>AND</td>')
        ->and($this->kernel->handle(Request::create(BASE, 'HEAD'))->getContent())->toBe('')
        ->and(get('/automation/graph-rules/9/criteria')->getStatusCode())->toBe(404)
        ->and(get('/automation/graph-rules/0/criteria')->getStatusCode())->toBe(404)
        ->and(get('/automation/graph-rules/99999999999/criteria')->getStatusCode())->toBe(404);
    expect(post(BASE, [])->getStatusCode())->toBe(405);
});

test('notices come from a known list and arrays are ignored', function (): void {
    expect((string) get(BASE . '?criterion=saved')->getContent())->toContain('Criterion saved.')
        ->and((string) get(BASE . '?criterion=moved')->getContent())->toContain('Criterion moved.')
        ->and((string) get(BASE . '?criterion=deleted')->getContent())->toContain('Criterion deleted.');
    foreach (['?criterion=other', '?criterion[]=saved', '?criterion='] as $query) {
        $response = get(BASE . $query);
        expect($response->getStatusCode())->toBe(200, $query)
            ->and((string) $response->getContent())->not->toInclude('<output>', $query);
    }
});

test('an empty list says so and a busy one still costs three reads', function (): void {
    $this->itemCount = 0;
    $page = (string) get(BASE)->getContent();
    expect($page)->toContain('No Device Selection Criteria')
        ->toContain('No Graph Creation Criteria');

    // The page reads the rule and each list once, however many criteria there are.
    $this->itemCount = 60;
    $this->reads = [];
    expect(get(BASE)->getStatusCode())->toBe(200)
        ->and($this->reads)->toBe(['rule', 'criteria', 'criteria']);
});

test('the editor offers only the stored and offered fields and escapes them', function (): void {
    $new = (string) get(BASE . '/device/new')->getContent();
    expect($new)->toContain('Rule Item [new rule item for Device Match Rule: Traffic &lt;b&gt;]')
        ->toContain('H: hostname - string(100) &lt;x&gt;')
        ->not->toContain('<x>')
        ->toContain('action="' . BASE . '/device/new"')
        ->not->toContain('Sequence')
        ->toContain('<option value="1">contains</option>');

    $edit = (string) get(BASE . '/device/11/edit')->getContent();
    expect($edit)->toContain('Rule Item [edit rule item for Device Match Rule: Traffic &lt;b&gt;]')
        ->toMatch('/<option value="h.hostname" selected="selected">/')
        ->toMatch('/<option value="1" selected="selected">AND<\/option>/')
        ->toContain('value="core &lt;i&gt;"')
        ->toContain('Sequence: 1');

    // A stored field that is no longer offered stays selectable, labelled as unknown.
    $unknown = (string) get(BASE . '/device/12/edit')->getContent();
    expect($unknown)->toMatch('/<option value="h.removed_column" selected="selected">Unknown: h.removed_column<\/option>/')
        ->and(get(BASE . '/device/99/edit')->getStatusCode())->toBe(404)
        ->and(get('/automation/graph-rules/9/criteria/device/11/edit')->getStatusCode())->toBe(404)
        ->and(get(BASE . '/object/11/edit')->getStatusCode())->toBe(404)
        ->and(get(BASE . '/device/0/edit')->getStatusCode())->toBe(404);
});

test('a save needs the token offered fields and valid values before anything is written', function (): void {
    $form = ['operation' => '1', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'edge', 'revision' => REVISION, '_token' => 'csrf-token'];
    foreach ([
        'missing token' => array_diff_key($form, ['_token' => true]),
        'extra field' => $form + ['sequence' => '9'],
        'unoffered field' => ['field' => 'h.snmp_sysDescr'] + $form,
        'unoffered operation' => ['operation' => '9'] + $form,
        'text operation' => ['operation' => 'AND'] + $form,
        'unoffered operator' => ['operator' => '19'] + $form,
        'array pattern' => ['pattern' => ['x']] + $form,
        'array field' => ['field' => ['h.hostname']] + $form,
        'pattern too long' => ['pattern' => str_repeat('x', 256)] + $form,
        'multi-line pattern' => ['pattern' => "a\nb"] + $form,
    ] as $case => $body) {
        expect(post(BASE . '/device/new', ['rule_criterion' => $body])->getStatusCode())->toBe(422, $case)
            ->and(post(BASE . '/device/11/edit', ['rule_criterion' => $body])->getStatusCode())->toBe(422, $case);
    }
    expect(post(BASE . '/device/new', ['rule_criterion' => $form], 'https://attacker.invalid')->getStatusCode())->toBe(422)
        ->and((string) post(BASE . '/device/new', ['rule_criterion' => ['pattern' => str_repeat('x', 256)] + $form])->getContent())->toContain('Enter at most 255 characters.')
        ->and($this->writes)->toBe([]);
});

test('untouched and incomplete forms never write', function (): void {
    $empty = ['operation' => '0', 'field' => '', 'operator' => '0', 'pattern' => '', '_token' => 'csrf-token'];
    $tree = '/automation/tree-rules/3/criteria';
    foreach ([BASE . '/graph/new', $tree . '/object/new', BASE . '/device/new'] as $url) {
        $response = post($url, ['rule_criterion' => $empty]);
        expect($response->getStatusCode())->toBe(422, $url)
            ->and((string) $response->getContent())->toContain('Enter a value.');
    }
    $header = ['sort_type' => '1', 'search_pattern' => 'North', '_token' => 'csrf-token'];
    expect(post($tree . '/tree/new', ['rule_criterion' => $header])->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([]);
    foreach (['3', '4'] as $group) {
        expect(post(BASE . '/graph/new', ['rule_criterion' => ['operation' => $group] + $empty])->getStatusCode())->toBe(303);
    }
});

test('preview denial at the worker is not a service failure', function (): void {
    $port = $this->createMock(\Kadupul\Automation\Application\Port\AutomationRulePreview::class);
    $port->expects($this->once())->method('read')->willThrowException(new \Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerDenied());
    $this->kernel->getContainer()->get('test.service_container')->set(\Kadupul\Automation\Application\Port\AutomationRulePreview::class, $port);
    expect(get('/automation/graph-rules/3/preview/devices')->getStatusCode())->toBe(403);
});

test('the graph and tree criteria use their own forms and bound rule kinds', function (): void {
    $tree = '/automation/tree-rules/3/criteria';
    $page = (string) get($tree)->getContent();
    foreach (['Object Selection Criteria', 'Tree Creation Criteria', $tree . '/object/new', $tree . '/tree/new'] as $text) {
        expect($page)->toContain($text);
    }
    expect(get($tree . '/device/new')->getStatusCode())->toBe(404);
    $form = ['field' => 'h.hostname', 'operation' => '1', 'operator' => '1', 'pattern' => 'router', '_token' => 'csrf-token'];
    foreach ([[BASE . '/graph/new', RuleCriteriaKind::GraphCreation], [$tree . '/object/new', RuleCriteriaKind::ObjectMatch]] as [$url, $kind]) {
        expect(post($url, ['rule_criterion' => $form])->getStatusCode())->toBe(303)
            ->and($this->writes[array_key_last($this->writes)][1][1])->toBe($kind);
    }
    $header = ['field' => '0', 'sort_type' => '4', 'propagate_changes' => '1', 'search_pattern' => 'Network', 'replace_pattern' => 'unused', '_token' => 'csrf-token'];
    expect(post($tree . '/tree/new', ['rule_criterion' => ['field' => 'unknown'] + $header])->getStatusCode())->toBe(422)
        ->and(post($tree . '/tree/new', ['rule_criterion' => $header])->getStatusCode())->toBe(303);
    $change = $this->writes[2][1][4];
    expect($change->columns())->toBe(['field' => '0', 'sort_type' => 4, 'propagate_changes' => 'on', 'search_pattern' => 'Network', 'replace_pattern' => '']);
});

test('a valid save goes through the store with the shown revision', function (): void {
    $form = ['operation' => '1', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'edge', 'revision' => REVISION, '_token' => 'csrf-token'];
    $created = post(BASE . '/device/new', ['rule_criterion' => $form]);
    expect($created->getStatusCode())->toBe(303)
        ->and($created->headers->get('Location'))->toBe(BASE . '?criterion=saved')
        ->and((string) $created->headers->get('Cache-Control'))->toContain('no-store');
    [$method, [$actor, $kind, $rule, $item, $change, $revision]] = $this->writes[0];
    expect([$method, $actor, $kind, $rule->id, $item, $revision])->toBe(['save', 42, RuleCriteriaKind::DeviceMatch, 3, null, null])
        ->and($change)->toBeInstanceOf(RuleCriterionChange::class)
        ->and($change->columns())->toBe(['operation' => 1, 'field' => 'h.hostname', 'operator' => 1, 'pattern' => 'edge']);

    post(BASE . '/device/11/edit', ['rule_criterion' => ['field' => '', 'operation' => '4'] + $form]);
    [, [, , , $item, $change, $revision]] = $this->writes[1];
    expect([$item, $revision])->toBe([11, REVISION]);
    // A right bracket carries no field, operator or pattern.
    expect($change->columns())->toBe(['operation' => 4, 'field' => '', 'operator' => 0, 'pattern' => ''])
        ->and($this->writes)->toHaveCount(2);
});

test('a stored field that is no longer offered survives an unchanged save but not a change', function (): void {
    $form = ['operation' => '0', 'field' => 'h.removed_column', 'operator' => '0', 'pattern' => '', 'revision' => REVISION, '_token' => 'csrf-token'];
    // Re-saving the stored value as shown is accepted.
    $saved = post(BASE . '/device/12/edit', ['rule_criterion' => $form]);
    expect($saved->getStatusCode())->toBe(303)
        ->and($this->writes[0][1][4]->field())->toBe('h.removed_column');
    // Changing it to another value the page did not offer is refused, and so is the stored value on another criterion.
    expect(post(BASE . '/device/12/edit', ['rule_criterion' => ['field' => 'h.other_removed'] + $form])->getStatusCode())->toBe(422)
        ->and(post(BASE . '/device/11/edit', ['rule_criterion' => $form])->getStatusCode())->toBe(422)
        ->and(post(BASE . '/device/new', ['rule_criterion' => ['revision' => ''] + $form])->getStatusCode())->toBe(422);
    // Changing it to an offered value is accepted.
    expect(post(BASE . '/device/12/edit', ['rule_criterion' => ['field' => 'ht.name'] + $form])->getStatusCode())->toBe(303)
        ->and($this->writes)->toHaveCount(2);
});

test('a save the store refuses reports the reason without losing the form', function (): void {
    $form = ['operation' => '1', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'edge', 'revision' => REVISION, '_token' => 'csrf-token'];
    $stale = post(BASE . '/device/11/edit', ['rule_criterion' => ['revision' => 'stale'] + $form]);
    expect($stale->getStatusCode())->toBe(409)
        ->and((string) $stale->getContent())->toContain('The criterion changed since you opened this form.')
        ->and((string) $stale->getContent())->toContain('value="edge"')
        ->and(post(BASE . '/device/11/edit', ['rule_criterion' => ['revision' => 'gone'] + $form])->getStatusCode())->toBe(404)
        ->and(post(BASE . '/device/11/edit', ['rule_criterion' => ['revision' => 'invalid'] + $form])->getStatusCode())->toBe(422);
    $revoked = post(BASE . '/device/11/edit', ['rule_criterion' => ['revision' => 'revoked'] + $form]);
    expect($revoked->getStatusCode())->toBe(403)
        ->and((string) $revoked->getContent())->not->toContain('outcome is uncertain');
    $broken = post(BASE . '/device/11/edit', ['rule_criterion' => ['revision' => 'broken'] + $form]);
    expect($broken->getStatusCode())->toBe(502)
        ->and((string) $broken->getContent())->toContain('Save outcome is uncertain.')
        ->and((string) $broken->getContent())->not->toContain('primary collector')
        ->and($this->writes)->toBe([]);
});

test('delete needs a post with the shown revision and the token', function (): void {
    $confirmation = (string) get(BASE . '/device/11/delete')->getContent();
    expect($confirmation)->toContain('Click Continue to delete the following criterion of the rule.')
        ->toContain('Rule: Traffic &lt;b&gt;, Sequence 1, Field h.hostname, Pattern core &lt;i&gt;')
        ->and(get(BASE . '/device/99/delete')->getStatusCode())->toBe(404)
        ->and(post(BASE . '/device/11/delete', ['rule_criterion_confirm' => ['revision' => REVISION]])->getStatusCode())->toBe(422)
        ->and(post(BASE . '/device/11/delete', ['rule_criterion_confirm' => ['revision' => REVISION, 'other' => '1', '_token' => 'csrf-token']])->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([]);

    foreach (['stale' => 409, 'gone' => 404, 'invalid' => 422, 'revoked' => 403, 'broken' => 502] as $revision => $status) {
        $response = post(BASE . '/device/11/delete', ['rule_criterion_confirm' => ['revision' => $revision, '_token' => 'csrf-token']]);
        expect($response->getStatusCode())->toBe($status, $revision);
    }
    expect((string) post(BASE . '/device/11/delete', ['rule_criterion_confirm' => ['revision' => 'broken', '_token' => 'csrf-token']])->getContent())->toContain('Delete outcome is uncertain.')
        ->and($this->writes)->toBe([]);

    $deleted = post(BASE . '/device/11/delete', ['rule_criterion_confirm' => ['revision' => REVISION, '_token' => 'csrf-token']]);
    expect($deleted->getStatusCode())->toBe(303)
        ->and($deleted->headers->get('Location'))->toBe(BASE . '?criterion=deleted')
        ->and($this->writes[0])->toBe(['delete', [42, RuleCriteriaKind::DeviceMatch, 3, 11, REVISION]]);
});

test('confirmations delete only the displayed kind and rule', function (): void {
    foreach ([RuleCriteriaKind::GraphCreation, RuleCriteriaKind::ObjectMatch, RuleCriteriaKind::TreeCreation] as $kind) {
        $base = $kind === RuleCriteriaKind::GraphCreation ? BASE : '/automation/tree-rules/3/criteria';
        $url = $base . '/' . $kind->value . '/11/delete';
        $page = get($url);
        expect($page->getStatusCode())->toBe(200)
            ->and((string) $page->getContent())->toContain('action="' . $url . '"')
            ->and(post($url, ['rule_criterion_confirm' => ['revision' => REVISION]])->getStatusCode())->toBe(422)
            ->and($this->writes)->toBe([]);
        $response = post($url, ['rule_criterion_confirm' => ['revision' => REVISION, '_token' => 'csrf-token']]);
        expect($response->getStatusCode())->toBe(303)
            ->and($response->headers->get('Location'))->toBe($base . '?criterion=deleted')
            ->and($this->writes)->toBe([['delete', [42, $kind, 3, 11, REVISION]]]);
        $this->writes = [];
    }
});

test('graph previews pass validated filters and escape matching rows', function (): void {
    $port = $this->createMock(\Kadupul\Automation\Application\Port\AutomationRulePreview::class);
    $text = str_repeat('é', 255);
    $panels = ['devices' => 'Matching Devices', 'graphs' => 'Matching Objects'];
    $seen = [];
    $port->expects($this->exactly(2))->method('read')->willReturnCallback(static function ($actor, $family, $rule, $panel, $filters) use (&$seen, $text): array {
        expect([$actor, $family, $rule, $filters->filter, $filters->rows])->toBe([42, 'graph', 3, $text, -1]);
        $seen[] = $panel;
        return ['columns' => ['Device'], 'rows' => [['Router <one>']], 'total' => 1, 'per_page' => 25, 'links' => [['device' => 6, 'graph' => 0]], 'choices' => []];
    });
    $this->kernel->getContainer()->get('test.service_container')->set(\Kadupul\Automation\Application\Port\AutomationRulePreview::class, $port);
    foreach ($panels as $panel => $heading) {
        $url = '/automation/graph-rules/3/preview/' . $panel;
        foreach (['?item=9', '?filter[]=a', '?filter=%FF', '?filter=' . urlencode($text . 'x')] as $query) {
            expect(get($url . $query)->getStatusCode())->toBe(400);
        }
        $response = get($url . '?filter=' . urlencode($text));
        expect($response->getStatusCode())->toBe(200)
            ->and((string) $response->getContent())->toContain('<h1>' . $heading . '</h1>')
            ->and((string) $response->getContent())->toContain('Router &lt;one&gt;');
    }
    expect($seen)->toBe(array_keys($panels));
});

test('moves need a post with the token the named form and the shown order', function (): void {
    expect(get(BASE . '/device/11/move/down')->getStatusCode())->toBe(405)
        ->and(post(BASE . '/device/11/move/left', [])->getStatusCode())->toBe(404)
        ->and(post('/automation/graph-rules/9/criteria/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => ORDER, '_token' => 'csrf-token']])->getStatusCode())->toBe(404)
        ->and(post(BASE . '/object/21/move/down', [])->getStatusCode())->toBe(404)
        ->and(post(BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => ORDER]])->getStatusCode())->toBe(422);
    // A form built for another item cannot move this one.
    expect(post(BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_12' => ['revision' => ORDER, '_token' => 'csrf-token']])->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([]);

    foreach (['stale' => 409, 'gone' => 404, 'invalid' => 422, 'revoked' => 403, 'broken' => 502] as $revision => $status) {
        expect(post(BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => $revision, '_token' => 'csrf-token']])->getStatusCode())->toBe($status, $revision);
    }
    expect((string) post(BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => 'broken', '_token' => 'csrf-token']])->getContent())->toContain('Move outcome is uncertain.');

    $down = post(BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => ORDER, '_token' => 'csrf-token']]);
    expect($down->headers->get('Location'))->toBe(BASE . '?criterion=moved');
    post(BASE . '/device/12/move/up', ['automation_rule_criterion_order_device_12' => ['revision' => ORDER, '_token' => 'csrf-token']]);
    expect($this->writes)->toBe([['move', [42, RuleCriteriaKind::DeviceMatch, 3, 11, 1, ORDER]], ['move', [42, RuleCriteriaKind::DeviceMatch, 3, 12, -1, ORDER]]]);
});

test('backend failures become bad gateway without writing', function (): void {
    $paths = [BASE, BASE . '/device/new', BASE . '/device/11/edit', BASE . '/device/11/delete'];
    $this->authorizationFails = true;
    foreach ($paths as $path) {
        $response = get($path);
        expect($response->getStatusCode())->toBe(502, $path)
            ->and((string) $response->getContent())->toInclude('Unable to load the rule. Reload before retrying.', $path);
    }
    expect(post(BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => ORDER, '_token' => 'csrf-token']])->getStatusCode())->toBe(502);

    $this->authorizationFails = false;
    $this->readFails = true;
    foreach ($paths as $path) {
        expect(get($path)->getStatusCode())->toBe(502, $path);
    }
    expect($this->writes)->toBe([]);

    // The rule loads, but the page's own reads fail: the lists, the criterion and the editor's choices.
    $this->readFails = false;
    $this->listFails = true;
    foreach ([BASE, BASE . '/device/11/edit', BASE . '/device/11/delete'] as $path) {
        expect(get($path)->getStatusCode())->toBe(502, $path);
    }
    $this->listFails = false;
    $this->choicesFail = true;
    expect(get(BASE . '/device/new')->getStatusCode())->toBe(502)
        ->and($this->writes)->toBe([]);
});

test('subdirectory installs keep every link and redirect below their path', function (): void {
    $this->urlPath = '/cacti/';
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php' . BASE, server: $server))->getContent();
    foreach (['href="/cacti/app.php' . BASE . '/device/11/edit"', 'href="/cacti/app.php' . BASE . '/device/new"', 'formaction="/cacti/app.php' . BASE . '/device/11/move/down"',
        'href="/cacti/app.php/automation/graph-rules/3/edit"', 'href="/cacti/app.php/automation/graph-rules/3/preview/devices"'] as $link) {
        expect($page)->toContain($link);
    }
    $form = ['operation' => '0', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'edge', 'revision' => '', '_token' => 'csrf-token'];
    $saved = $this->kernel->handle(Request::create('/cacti/app.php' . BASE . '/device/new', 'POST', ['rule_criterion' => $form], server: $server));
    expect($saved->headers->get('Location'))->toBe('/cacti/app.php' . BASE . '?criterion=saved');
    $edit = (string) $this->kernel->handle(Request::create('/cacti/app.php' . BASE . '/device/11/edit', server: $server))->getContent();
    expect($edit)->toContain('action="/cacti/app.php' . BASE . '/device/11/edit"');
    $deleted = $this->kernel->handle(Request::create('/cacti/app.php' . BASE . '/device/11/delete', 'POST', ['rule_criterion_confirm' => ['revision' => REVISION, '_token' => 'csrf-token']], server: $server));
    expect($deleted->headers->get('Location'))->toBe('/cacti/app.php' . BASE . '?criterion=deleted');
});

test('pages follow the users french preference but not stored text', function (): void {
    $this->preferredLocale = 'fr-FR';
    $request = Request::create(BASE, cookies: ['Cacti' => 'fixture']);
    $html = (string) $this->kernel->handle($request)->getContent();
    expect($request->getLocale())->toBe('fr')
        ->and($html)->toContain('<html lang="fr">')
        ->toContain('Critères de la règle [modifier : Traffic &lt;b&gt;]')
        ->toContain('Critères de sélection des équipements')
        ->toContain('Ajouter un critère')
        ->toContain('contient')
        ->toContain('core &lt;i&gt;2');
    $edit = (string) $this->kernel->handle(Request::create(BASE . '/device/11/edit', cookies: ['Cacti' => 'fixture']))->getContent();
    expect($edit)->toContain('Motif de correspondance')
        ->toContain('commence par');
    // The operations are logical operators, not words.
    expect($edit)->toContain('>AND</option>')
        ->and((string) $this->kernel->handle(Request::create(BASE . '/device/11/delete', cookies: ['Cacti' => 'fixture']))->getContent())->toContain('Supprimer le critère')
        ->and((string) deniedFrench())->toContain('Accès refusé.');
});

test('an offline collector does not serve the criteria routes from local data', function (): void {
    $directory = sys_get_temp_dir() . '/rule-criteria-offline-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n");
    try {
        foreach (['automation_graph_rule_criteria', 'automation_graph_rule_criterion_create', 'automation_graph_rule_criterion_edit', 'automation_graph_rule_criterion_move', 'automation_graph_rule_criterion_delete'] as $route) {
            $requests = new RequestStack();
            $request = Request::create(BASE);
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

test('matching panels validate inputs before starting an authorized worker', function (): void {
    $port = $this->createMock(\Kadupul\Automation\Application\Port\AutomationRulePreview::class);
    $port->expects($this->once())->method('read')->willReturnCallback(static function ($actor, $family, $rule, $panel, $filters): array {
        expect([$actor, $family, $rule, $panel, $filters->item, $filters->rows])->toBe([42, 'tree', 3, 'trees', 6, 10]);
        return ['columns' => ['Description', 'Resulting Branch'], 'rows' => [['<stored>', 'North / Edge']], 'total' => 12, 'per_page' => 10, 'links' => [['device' => 7, 'graph' => 0]],
            'choices' => ['host_template_id' => [3 => 'Device <template>']]];
    });
    $this->kernel->getContainer()->get('test.service_container')->set(\Kadupul\Automation\Application\Port\AutomationRulePreview::class, $port);
    $url = '/automation/tree-rules/3/preview/trees';
    foreach (['', '?item[]=3', '?item=6&rows=1000000', '?item=6&sort_column=invalid'] as $query) {
        expect(get($url . $query)->getStatusCode())->toBe(400);
    }
    expect(post($url, [])->getStatusCode())->toBe(405);
    $this->denied = true;
    expect(get($url . '?item=6')->getStatusCode())->toBe(403);
    $this->denied = false;
    $response = get($url . '?item=6&rows=10');
    expect($response->getStatusCode())->toBe(200);
    $html = (string) $response->getContent();
    foreach (['Created Trees', '&lt;stored&gt;', 'North / Edge', 'Device &lt;template&gt;', 'page=2', 'host.php?action=edit&amp;id=7'] as $value) {
        expect($html)->toContain($value);
    }
    expect($html)->not->toContain('<stored>');
});

test('eligible graph preview retains install prefixed device and graph links', function (): void {
    $this->urlPath = '/cacti/';
    $port = $this->createStub(\Kadupul\Automation\Application\Port\AutomationRulePreview::class);
    $port->method('read')->willReturn(['columns' => ['Device Description', 'Graph Title'], 'rows' => [['Switch <one>', 'Traffic & packets']],
        'total' => 1, 'per_page' => 25, 'links' => [['device' => 6, 'graph' => 9]], 'choices' => []]);
    $this->kernel->getContainer()->get('test.service_container')->set(\Kadupul\Automation\Application\Port\AutomationRulePreview::class, $port);
    $html = (string) get('/automation/tree-rules/3/preview/objects')->getContent();
    expect($html)->toContain('href="/cacti/host.php?action=edit&amp;id=6">Switch &lt;one&gt;</a>')
        ->toContain('href="/cacti/graphs.php?action=graph_edit&amp;id=9">Traffic &amp; packets</a>');
});

test('legacy match editor bookmarks open populated symfony forms', function (): void {
    foreach (['graph' => ['1', 'device'], 'tree' => ['3', 'object']] as $family => [$type, $kind]) {
        $base = '/automation/' . $family . '-rules';
        $response = get($base . '/legacy?action=item_edit&id=3&rule_type=' . $type);
        $destination = $base . '/3/criteria/' . $kind . '/new';
        expect($response->getStatusCode())->toBe(302)
            ->and($response->headers->get('Location'))->toBe($destination);
        $editor = get($destination);
        expect($editor->getStatusCode())->toBe(200);
        foreach (['operation', 'field', 'operator', 'pattern', '_token'] as $field) {
            expect((string) $editor->getContent())->toContain('name="rule_criterion[' . $field . ']"');
        }
    }
});

test('rule bookmarks preserve read workflows and expire every legacy write', function (): void {
    foreach (['graph', 'tree'] as $family) {
        $base = '/automation/' . $family . '-rules';
        $url = $base . '/legacy';
        $targets = [
            '' => $base,
            '?action=edit' => $base . '/new',
            '?action=edit&id=3' => $base . '/3/criteria',
            '?action=remove&id=3' => $base . '/actions/delete?ids%5B0%5D=3',
            '?action=item_edit&id=3&rule_type=' . ($family === 'graph' ? '2' : '4') . '&item_id=9' => $base . '/3/criteria/' . $family . '/9/edit',
            '?action=edit&id=3&show_hosts=1&paged=2' => $base . '/3/preview/' . ($family === 'graph' ? 'devices' : 'objects') . '?page=2',
        ];
        foreach ($targets as $query => $destination) {
            $response = get($url . $query);
            expect($response->getStatusCode())->toBe(302, $query)
                ->and($response->headers->get('Location'))->toBe($destination, $query);
        }
        foreach (['save', 'actions', 'item_moveup', 'item_movedown', 'item_remove', 'change_leaf', 'qedit', 'remove&id=3&confirm=1'] as $action) {
            expect(get($url . '?action=' . $action)->getStatusCode())->toBe(409)
                ->and(post($url, ['action' => $action])->getStatusCode())->toBe(409);
        }
        expect(get($url . '?action=item_edit&id[]=3')->getStatusCode())->toBe(400)
            ->and(get($url . '?action=unknown')->getStatusCode())->toBe(400);
        $this->denied = true;
        expect(get($url)->getStatusCode())->toBe(403);
        $this->denied = false;
    }
    expect($this->writes)->toBe([]);
});

test('a preview or bookmark is refused before the worker and never shown without a page', function (): void {
    $page = null;
    $asked = 0;
    $port = $this->createStub(AutomationRulePreview::class);
    $port->method('read')->willReturnCallback(static function () use (&$page, &$asked): ?array {
        $asked++;

        return $page instanceof \Throwable ? throw $page : $page;
    });
    $this->kernel->getContainer()->get('test.service_container')->set(AutomationRulePreview::class, $port);
    $paths = ['/automation/graph-rules/3/preview/devices', '/automation/tree-rules/3/preview/trees?item=9', '/automation/graph-rules/legacy', '/automation/tree-rules/legacy'];
    foreach ($paths as $path) {
        // Signed out before the request, and between the firewall and the page.
        foreach ([0, 1] as $reads) {
            $this->sessionReads = $reads;
            expect(get($path)->getStatusCode())->toBe(401, "$path, $reads");
        }
        $this->sessionReads = PHP_INT_MAX;
        $this->authorizationFails = true;
        $failed = get($path);
        expect([$failed->getStatusCode(), $failed->getContent()])->toBe([502, 'Unable to load the rule. Reload before retrying.'], $path);
        $this->authorizationFails = false;
    }
    expect($asked)->toBe(0);
    foreach (array_slice($paths, 0, 2) as $path) {
        $page = null;
        expect(get($path)->getStatusCode())->toBe(404, $path);
        $page = new \RuntimeException('SQLSTATE[HY000] at 10.0.0.5');
        $failed = get($path);
        expect($failed->getStatusCode())->toBe(502, $path)
            ->and((string) $failed->getContent())->not->toContain('SQLSTATE');
    }
});

test('a bookmark of a tree criterion opens its preview only where one was shown', function (): void {
    $url = '/automation/tree-rules/legacy?action=item_edit&id=3&rule_type=4';
    foreach ([
        '&item_id=9&show_trees=1' => '/automation/tree-rules/3/preview/trees?item=9',
        '&item_id=9&page=2&filter=core' => '/automation/tree-rules/3/preview/trees?item=9&page=2&filter=core',
        '&item_id=9&show_trees=0&page=2' => '/automation/tree-rules/3/criteria/tree/9/edit',
        // A criterion that is not stored yet has nothing to preview.
        '&show_trees=1' => '/automation/tree-rules/3/criteria/tree/new',
    ] as $query => $destination) {
        $response = get($url . $query);
        expect($response->getStatusCode())->toBe(302, $query);
        [$path, $parameters] = explode('?', (string) $response->headers->get('Location')) + [1 => ''];
        [$expectedPath, $expected] = explode('?', $destination) + [1 => ''];
        parse_str($parameters, $parameters);
        parse_str($expected, $expected);
        expect($path)->toBe($expectedPath, $query)
            ->and($parameters)->toEqual($expected, $query);
    }
    foreach (['graph' => ['', '3', '4'], 'tree' => ['', '1', '2']] as $family => $types) {
        foreach ($types as $type) {
            expect(get('/automation/' . $family . '-rules/legacy?action=item_edit&id=3&rule_type=' . $type)->getStatusCode())->toBe(400, $family . $type);
        }
    }
});

function deniedFrench(): string
{
    test()->denied = true;
    return (string) test()->kernel->handle(Request::create(BASE, cookies: ['Cacti' => 'fixture']))->getContent();
}

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields, string $origin = 'http://localhost'): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
}
