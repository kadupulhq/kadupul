<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\RuleCriteriaStore;
use Kadupul\Automation\Application\Port\RuleFieldChoices;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\RuleCriteria;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleCriterion;
use Kadupul\Automation\Domain\RuleCriterionChange;
use Kadupul\Automation\Domain\RuleSummary;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

final class RuleCriteriaRoutesTest extends TestCase
{
    private const string REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ORDER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string BASE = '/automation/graph-rules/3/criteria';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $authorizationFails = false;
    private bool $readFails = false;
    private bool $listFails = false;
    private bool $choicesFail = false;
    private string $urlPath = '/';
    private int $itemCount = 2;
    /** @var list<string> */
    private array $reads = [];
    /** @var list<array{string, list<mixed>}> */
    private array $writes = [];

    protected function setUp(): void
    {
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
                $items[] = new RuleCriterion($id, 3, $index, ['operation' => (string) ($index === 1 ? 0 : 1), 'field' => 'h.hostname', 'operator' => (string) ($index === 1 ? 0 : 1), 'pattern' => 'core <i>' . $index], self::REVISION);
            }
            return new RuleCriteria($items, self::ORDER);
        });
        $store->method('find')->willReturnCallback(function (RuleCriteriaKind $kind, int $rule, int $item): ?RuleCriterion {
            $this->reads[] = 'find';
            if ($this->readFails || $this->listFails) {
                throw new \RuntimeException('database unavailable');
            }
            return match ($item) {
                11 => new RuleCriterion(11, 3, 1, ['operation' => '1', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'core <i>'], self::REVISION),
                12 => new RuleCriterion(12, 3, 2, ['operation' => '0', 'field' => 'h.removed_column', 'operator' => '0', 'pattern' => ''], self::REVISION),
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
            return ['ht.name' => 'HT: name - string(64)', 'h.hostname' => 'H: hostname - string(100) <x>'];
        });
        $container->set(RuleFieldChoices::class, $choices);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => 1, 'url_path' => $this->urlPath]);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheStore(): void
    {
        $paths = [self::BASE, self::BASE . '/device/new', self::BASE . '/device/11/edit', self::BASE . '/device/11/delete'];
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            foreach ($paths as $path) {
                self::assertSame($status, $this->get($path)->getStatusCode(), $path);
                // The page lists only; a post to it is refused by the router before any check.
                self::assertSame($path === self::BASE ? 405 : $status, $this->post($path, [])->getStatusCode(), $path);
            }
            self::assertSame($status, $this->post(self::BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => self::ORDER, '_token' => 'csrf-token']])->getStatusCode());
        }
        self::assertSame([], $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testThePageListsBothTablesEscapesStoredTextAndLinksOnlyValidMoves(): void
    {
        $response = $this->get(self::BASE);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $page = (string) $response->getContent();
        self::assertStringContainsString('Rule criteria [edit: Traffic &lt;b&gt;]', $page);
        self::assertStringNotContainsString('Traffic <b>', $page);
        self::assertStringContainsString('core &lt;i&gt;2', $page);
        self::assertStringNotContainsString('core <i>', $page);
        // Device Selection is native: edit, add, delete and moves.
        self::assertStringContainsString(self::BASE . '/device/11/edit', $page);
        self::assertStringContainsString(self::BASE . '/device/new', $page);
        self::assertStringContainsString(self::BASE . '/device/11/delete', $page);
        self::assertStringContainsString(self::BASE . '/device/11/move/down', $page);
        self::assertStringNotContainsString(self::BASE . '/device/11/move/up', $page);
        self::assertStringContainsString(self::BASE . '/device/12/move/up', $page);
        self::assertStringNotContainsString(self::BASE . '/device/12/move/down', $page);
        // Graph Creation keeps its legacy screens for now and is never offered a native write.
        self::assertStringContainsString('automation_graph_rules.php?action=item_edit&amp;id=3&amp;item_id=21&amp;rule_type=2', $page);
        self::assertStringContainsString('automation_graph_rules.php?action=item_edit&amp;id=3&amp;rule_type=2', $page);
        self::assertStringContainsString('automation_graph_rules.php?action=edit&amp;id=3', $page);
        self::assertStringNotContainsString(self::BASE . '/graph/', $page);
        self::assertStringContainsString('/automation/graph-rules/3/edit', $page);
        // One move form per Device Selection row, none for Graph Creation; no inline script or handler.
        self::assertSame(2, substr_count($page, '<form name="automation_rule_criterion_order_device_'));
        self::assertStringNotContainsString('automation_rule_criterion_order_graph', $page);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)|\son[a-z]+=/i', $page);
        self::assertStringContainsString('<td>AND</td>', $page);
        self::assertSame('', $this->kernel->handle(Request::create(self::BASE, 'HEAD'))->getContent());
        self::assertSame(404, $this->get('/automation/graph-rules/9/criteria')->getStatusCode());
        self::assertSame(404, $this->get('/automation/graph-rules/0/criteria')->getStatusCode());
        self::assertSame(404, $this->get('/automation/graph-rules/99999999999/criteria')->getStatusCode());
        self::assertSame(405, $this->post(self::BASE, [])->getStatusCode());
    }

    public function testNoticesComeFromAKnownListAndArraysAreIgnored(): void
    {
        self::assertStringContainsString('Criterion saved.', (string) $this->get(self::BASE . '?criterion=saved')->getContent());
        self::assertStringContainsString('Criterion moved.', (string) $this->get(self::BASE . '?criterion=moved')->getContent());
        self::assertStringContainsString('Criterion deleted.', (string) $this->get(self::BASE . '?criterion=deleted')->getContent());
        foreach (['?criterion=other', '?criterion[]=saved', '?criterion='] as $query) {
            $response = $this->get(self::BASE . $query);
            self::assertSame(200, $response->getStatusCode(), $query);
            self::assertStringNotContainsString('<output>', (string) $response->getContent(), $query);
        }
    }

    public function testAnEmptyListSaysSoAndABusyOneStillCostsThreeReads(): void
    {
        $this->itemCount = 0;
        $page = (string) $this->get(self::BASE)->getContent();
        self::assertStringContainsString('No Device Selection Criteria', $page);
        self::assertStringContainsString('No Graph Creation Criteria', $page);

        // The page reads the rule and each list once, however many criteria there are.
        $this->itemCount = 60;
        $this->reads = [];
        self::assertSame(200, $this->get(self::BASE)->getStatusCode());
        self::assertSame(['rule', 'criteria', 'criteria'], $this->reads);
    }

    public function testTheEditorOffersOnlyTheStoredAndOfferedFieldsAndEscapesThem(): void
    {
        $new = (string) $this->get(self::BASE . '/device/new')->getContent();
        self::assertStringContainsString('Rule Item [new rule item for Device Match Rule: Traffic &lt;b&gt;]', $new);
        self::assertStringContainsString('H: hostname - string(100) &lt;x&gt;', $new);
        self::assertStringNotContainsString('<x>', $new);
        self::assertStringContainsString('action="' . self::BASE . '/device/new"', $new);
        self::assertStringNotContainsString('Sequence', $new);
        self::assertStringContainsString('<option value="1">contains</option>', $new);

        $edit = (string) $this->get(self::BASE . '/device/11/edit')->getContent();
        self::assertStringContainsString('Rule Item [edit rule item for Device Match Rule: Traffic &lt;b&gt;]', $edit);
        self::assertMatchesRegularExpression('/<option value="h.hostname" selected="selected">/', $edit);
        self::assertMatchesRegularExpression('/<option value="1" selected="selected">AND<\/option>/', $edit);
        self::assertStringContainsString('value="core &lt;i&gt;"', $edit);
        self::assertStringContainsString('Sequence: 1', $edit);

        // A stored field that is no longer offered stays selectable, labelled as unknown.
        $unknown = (string) $this->get(self::BASE . '/device/12/edit')->getContent();
        self::assertMatchesRegularExpression('/<option value="h.removed_column" selected="selected">Unknown: h.removed_column<\/option>/', $unknown);
        self::assertSame(404, $this->get(self::BASE . '/device/99/edit')->getStatusCode());
        self::assertSame(404, $this->get('/automation/graph-rules/9/criteria/device/11/edit')->getStatusCode());
        self::assertSame(404, $this->get(self::BASE . '/graph/11/edit')->getStatusCode());
        self::assertSame(404, $this->get(self::BASE . '/device/0/edit')->getStatusCode());
    }

    public function testASaveNeedsTheTokenOfferedFieldsAndValidValuesBeforeAnythingIsWritten(): void
    {
        $form = ['operation' => '1', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'edge', 'revision' => self::REVISION, '_token' => 'csrf-token'];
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
            self::assertSame(422, $this->post(self::BASE . '/device/new', ['rule_criterion' => $body])->getStatusCode(), $case);
            self::assertSame(422, $this->post(self::BASE . '/device/11/edit', ['rule_criterion' => $body])->getStatusCode(), $case);
        }
        self::assertSame(422, $this->post(self::BASE . '/device/new', ['rule_criterion' => $form], 'https://attacker.invalid')->getStatusCode());
        self::assertStringContainsString('Enter at most 255 characters.', (string) $this->post(self::BASE . '/device/new', ['rule_criterion' => ['pattern' => str_repeat('x', 256)] + $form])->getContent());
        self::assertSame([], $this->writes);
    }

    public function testAValidSaveGoesThroughTheStoreWithTheShownRevision(): void
    {
        $form = ['operation' => '1', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'edge', 'revision' => self::REVISION, '_token' => 'csrf-token'];
        $created = $this->post(self::BASE . '/device/new', ['rule_criterion' => $form]);
        self::assertSame(303, $created->getStatusCode());
        self::assertSame(self::BASE . '?criterion=saved', $created->headers->get('Location'));
        self::assertStringContainsString('no-store', (string) $created->headers->get('Cache-Control'));
        [$method, [$actor, $kind, $rule, $item, $change, $revision]] = $this->writes[0];
        self::assertSame(['save', 42, RuleCriteriaKind::DeviceMatch, 3, null, null], [$method, $actor, $kind, $rule, $item, $revision]);
        self::assertInstanceOf(RuleCriterionChange::class, $change);
        self::assertSame(['operation' => 1, 'field' => 'h.hostname', 'operator' => 1, 'pattern' => 'edge'], $change->columns());

        $this->post(self::BASE . '/device/11/edit', ['rule_criterion' => ['field' => '', 'operation' => '4'] + $form]);
        [, [, , , $item, $change, $revision]] = $this->writes[1];
        self::assertSame([11, self::REVISION], [$item, $revision]);
        // A right bracket carries no field, operator or pattern.
        self::assertSame(['operation' => 4, 'field' => '', 'operator' => 0, 'pattern' => ''], $change->columns());
        self::assertCount(2, $this->writes);
    }

    public function testAStoredFieldThatIsNoLongerOfferedSurvivesAnUnchangedSaveButNotAChange(): void
    {
        $form = ['operation' => '0', 'field' => 'h.removed_column', 'operator' => '0', 'pattern' => '', 'revision' => self::REVISION, '_token' => 'csrf-token'];
        // Re-saving the stored value as shown is accepted.
        $saved = $this->post(self::BASE . '/device/12/edit', ['rule_criterion' => $form]);
        self::assertSame(303, $saved->getStatusCode());
        self::assertSame('h.removed_column', $this->writes[0][1][4]->field());
        // Changing it to another value the page did not offer is refused, and so is the stored value on another criterion.
        self::assertSame(422, $this->post(self::BASE . '/device/12/edit', ['rule_criterion' => ['field' => 'h.other_removed'] + $form])->getStatusCode());
        self::assertSame(422, $this->post(self::BASE . '/device/11/edit', ['rule_criterion' => $form])->getStatusCode());
        self::assertSame(422, $this->post(self::BASE . '/device/new', ['rule_criterion' => ['revision' => ''] + $form])->getStatusCode());
        // Changing it to an offered value is accepted.
        self::assertSame(303, $this->post(self::BASE . '/device/12/edit', ['rule_criterion' => ['field' => 'ht.name'] + $form])->getStatusCode());
        self::assertCount(2, $this->writes);
    }

    public function testASaveTheStoreRefusesReportsTheReasonWithoutLosingTheForm(): void
    {
        $form = ['operation' => '1', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'edge', 'revision' => self::REVISION, '_token' => 'csrf-token'];
        $stale = $this->post(self::BASE . '/device/11/edit', ['rule_criterion' => ['revision' => 'stale'] + $form]);
        self::assertSame(409, $stale->getStatusCode());
        self::assertStringContainsString('The criterion changed since you opened this form.', (string) $stale->getContent());
        self::assertStringContainsString('value="edge"', (string) $stale->getContent());
        self::assertSame(404, $this->post(self::BASE . '/device/11/edit', ['rule_criterion' => ['revision' => 'gone'] + $form])->getStatusCode());
        self::assertSame(422, $this->post(self::BASE . '/device/11/edit', ['rule_criterion' => ['revision' => 'invalid'] + $form])->getStatusCode());
        $revoked = $this->post(self::BASE . '/device/11/edit', ['rule_criterion' => ['revision' => 'revoked'] + $form]);
        self::assertSame(403, $revoked->getStatusCode());
        self::assertStringNotContainsString('outcome is uncertain', (string) $revoked->getContent());
        $broken = $this->post(self::BASE . '/device/11/edit', ['rule_criterion' => ['revision' => 'broken'] + $form]);
        self::assertSame(502, $broken->getStatusCode());
        self::assertStringContainsString('Save outcome is uncertain.', (string) $broken->getContent());
        self::assertStringNotContainsString('primary collector', (string) $broken->getContent());
        self::assertSame([], $this->writes);
    }

    public function testDeleteNeedsAPostWithTheShownRevisionAndTheToken(): void
    {
        $confirmation = (string) $this->get(self::BASE . '/device/11/delete')->getContent();
        self::assertStringContainsString('Click Continue to delete the following criterion of the rule.', $confirmation);
        self::assertStringContainsString('Rule: Traffic &lt;b&gt;, Sequence 1, Field h.hostname, Pattern core &lt;i&gt;', $confirmation);
        self::assertSame(404, $this->get(self::BASE . '/device/99/delete')->getStatusCode());
        self::assertSame(422, $this->post(self::BASE . '/device/11/delete', ['rule_criterion_confirm' => ['revision' => self::REVISION]])->getStatusCode());
        self::assertSame(422, $this->post(self::BASE . '/device/11/delete', ['rule_criterion_confirm' => ['revision' => self::REVISION, 'other' => '1', '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame([], $this->writes);

        foreach (['stale' => 409, 'gone' => 404, 'invalid' => 422, 'revoked' => 403, 'broken' => 502] as $revision => $status) {
            $response = $this->post(self::BASE . '/device/11/delete', ['rule_criterion_confirm' => ['revision' => $revision, '_token' => 'csrf-token']]);
            self::assertSame($status, $response->getStatusCode(), $revision);
        }
        self::assertStringContainsString('Delete outcome is uncertain.', (string) $this->post(self::BASE . '/device/11/delete', ['rule_criterion_confirm' => ['revision' => 'broken', '_token' => 'csrf-token']])->getContent());
        self::assertSame([], $this->writes);

        $deleted = $this->post(self::BASE . '/device/11/delete', ['rule_criterion_confirm' => ['revision' => self::REVISION, '_token' => 'csrf-token']]);
        self::assertSame(303, $deleted->getStatusCode());
        self::assertSame(self::BASE . '?criterion=deleted', $deleted->headers->get('Location'));
        self::assertSame(['delete', [42, RuleCriteriaKind::DeviceMatch, 3, 11, self::REVISION]], $this->writes[0]);
    }

    public function testMovesNeedAPostWithTheTokenTheNamedFormAndTheShownOrder(): void
    {
        self::assertSame(405, $this->get(self::BASE . '/device/11/move/down')->getStatusCode());
        self::assertSame(404, $this->post(self::BASE . '/device/11/move/left', [])->getStatusCode());
        self::assertSame(404, $this->post('/automation/graph-rules/9/criteria/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => self::ORDER, '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame(404, $this->post(self::BASE . '/graph/21/move/down', [])->getStatusCode());
        self::assertSame(422, $this->post(self::BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => self::ORDER]])->getStatusCode());
        // A form built for another item cannot move this one.
        self::assertSame(422, $this->post(self::BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_12' => ['revision' => self::ORDER, '_token' => 'csrf-token']])->getStatusCode());
        self::assertSame([], $this->writes);

        foreach (['stale' => 409, 'gone' => 404, 'invalid' => 422, 'revoked' => 403, 'broken' => 502] as $revision => $status) {
            self::assertSame($status, $this->post(self::BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => $revision, '_token' => 'csrf-token']])->getStatusCode(), $revision);
        }
        self::assertStringContainsString('Move outcome is uncertain.', (string) $this->post(self::BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => 'broken', '_token' => 'csrf-token']])->getContent());

        $down = $this->post(self::BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => self::ORDER, '_token' => 'csrf-token']]);
        self::assertSame(self::BASE . '?criterion=moved', $down->headers->get('Location'));
        $this->post(self::BASE . '/device/12/move/up', ['automation_rule_criterion_order_device_12' => ['revision' => self::ORDER, '_token' => 'csrf-token']]);
        self::assertSame([['move', [42, RuleCriteriaKind::DeviceMatch, 3, 11, 1, self::ORDER]], ['move', [42, RuleCriteriaKind::DeviceMatch, 3, 12, -1, self::ORDER]]], $this->writes);
    }

    public function testBackendFailuresBecomeBadGatewayWithoutWriting(): void
    {
        $paths = [self::BASE, self::BASE . '/device/new', self::BASE . '/device/11/edit', self::BASE . '/device/11/delete'];
        $this->authorizationFails = true;
        foreach ($paths as $path) {
            $response = $this->get($path);
            self::assertSame(502, $response->getStatusCode(), $path);
            self::assertStringContainsString('Unable to load the rule. Reload before retrying.', (string) $response->getContent(), $path);
        }
        self::assertSame(502, $this->post(self::BASE . '/device/11/move/down', ['automation_rule_criterion_order_device_11' => ['revision' => self::ORDER, '_token' => 'csrf-token']])->getStatusCode());

        $this->authorizationFails = false;
        $this->readFails = true;
        foreach ($paths as $path) {
            self::assertSame(502, $this->get($path)->getStatusCode(), $path);
        }
        self::assertSame([], $this->writes);

        // The rule loads, but the page's own reads fail: the lists, the criterion and the editor's choices.
        $this->readFails = false;
        $this->listFails = true;
        foreach ([self::BASE, self::BASE . '/device/11/edit', self::BASE . '/device/11/delete'] as $path) {
            self::assertSame(502, $this->get($path)->getStatusCode(), $path);
        }
        $this->listFails = false;
        $this->choicesFail = true;
        self::assertSame(502, $this->get(self::BASE . '/device/new')->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testSubdirectoryInstallsKeepEveryLinkAndRedirectBelowTheirPath(): void
    {
        $this->urlPath = '/cacti/';
        $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/srv/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
        $page = (string) $this->kernel->handle(Request::create('/cacti/app.php' . self::BASE, server: $server))->getContent();
        foreach (['href="/cacti/app.php' . self::BASE . '/device/11/edit"', 'href="/cacti/app.php' . self::BASE . '/device/new"', 'formaction="/cacti/app.php' . self::BASE . '/device/11/move/down"',
            'href="/cacti/app.php/automation/graph-rules/3/edit"', 'href="/cacti/automation_graph_rules.php?action=edit&amp;id=3"'] as $link) {
            self::assertStringContainsString($link, $page);
        }
        $form = ['operation' => '0', 'field' => 'h.hostname', 'operator' => '1', 'pattern' => 'edge', 'revision' => '', '_token' => 'csrf-token'];
        $saved = $this->kernel->handle(Request::create('/cacti/app.php' . self::BASE . '/device/new', 'POST', ['rule_criterion' => $form], server: $server));
        self::assertSame('/cacti/app.php' . self::BASE . '?criterion=saved', $saved->headers->get('Location'));
        $edit = (string) $this->kernel->handle(Request::create('/cacti/app.php' . self::BASE . '/device/11/edit', server: $server))->getContent();
        self::assertStringContainsString('action="/cacti/app.php' . self::BASE . '/device/11/edit"', $edit);
        $deleted = $this->kernel->handle(Request::create('/cacti/app.php' . self::BASE . '/device/11/delete', 'POST', ['rule_criterion_confirm' => ['revision' => self::REVISION, '_token' => 'csrf-token']], server: $server));
        self::assertSame('/cacti/app.php' . self::BASE . '?criterion=deleted', $deleted->headers->get('Location'));
    }

    public function testPagesFollowTheUsersFrenchPreferenceButNotStoredText(): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $preference = $this->createMock(LocalePreference::class);
        $preference->method('preferredLocale')->willReturn('fr-FR');
        $container->set(LocalePreference::class, $preference);
        $request = Request::create(self::BASE, cookies: ['Cacti' => 'fixture']);
        $html = (string) $this->kernel->handle($request)->getContent();
        self::assertSame('fr', $request->getLocale());
        self::assertStringContainsString('<html lang="fr">', $html);
        self::assertStringContainsString('Critères de la règle [modifier : Traffic &lt;b&gt;]', $html);
        self::assertStringContainsString('Critères de sélection des équipements', $html);
        self::assertStringContainsString('Ajouter un critère', $html);
        self::assertStringContainsString('contient', $html);
        self::assertStringContainsString('core &lt;i&gt;2', $html);
        $edit = (string) $this->kernel->handle(Request::create(self::BASE . '/device/11/edit', cookies: ['Cacti' => 'fixture']))->getContent();
        self::assertStringContainsString('Motif de correspondance', $edit);
        self::assertStringContainsString('commence par', $edit);
        // The operations are logical operators, not words.
        self::assertStringContainsString('>AND</option>', $edit);
        self::assertStringContainsString('Supprimer le critère', (string) $this->kernel->handle(Request::create(self::BASE . '/device/11/delete', cookies: ['Cacti' => 'fixture']))->getContent());
        self::assertStringContainsString('Accès refusé.', (string) $this->deniedFrench());
    }

    public function testAnOfflineCollectorDoesNotServeTheCriteriaRoutesFromLocalData(): void
    {
        $directory = sys_get_temp_dir() . '/rule-criteria-offline-' . bin2hex(random_bytes(8));
        mkdir($directory . '/include', 0700, true);
        file_put_contents($directory . '/include/config.php', "<?php\n\$poller_id = 2;\n\$conn_mode = 'offline';\n");
        try {
            foreach (['automation_graph_rule_criteria', 'automation_graph_rule_criterion_create', 'automation_graph_rule_criterion_edit', 'automation_graph_rule_criterion_move', 'automation_graph_rule_criterion_delete'] as $route) {
                $requests = new RequestStack();
                $request = Request::create(self::BASE);
                $request->attributes->set('_route', $route);
                $requests->push($request);
                try {
                    (new InstallationConfiguration($directory, $requests))->values();
                    self::fail('An offline collector configured ' . $route);
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString('requires the primary MySQL installation', $error->getMessage());
                }
            }
        } finally {
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }

    private function deniedFrench(): string
    {
        $this->denied = true;
        return (string) $this->kernel->handle(Request::create(self::BASE, cookies: ['Cacti' => 'fixture']))->getContent();
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, array $fields, string $origin = 'http://localhost'): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => $origin]));
    }
}
