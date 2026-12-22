<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The graph template editor and every refusal, through the real kernel with the
 * gateway replaced by a recording double whose answers have the worker's shape.
 */
final class GraphTemplateEditorRoutesTest extends TestCase
{
    private const string REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string FORM = 'graph_template_edit';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $malformed = false;
    private ?\Throwable $accessFailure = null;
    private ?\Closure $tweak = null;
    private string $urlPath = '/';
    private int $reads = 0;
    private ?\Throwable $readFailure = null;
    private ?\Throwable $failure = null;
    private GraphTemplateSaved $saved;
    /** @var list<array{int, int, array<string, mixed>, ?string}> */
    private array $writes = [];

    protected function setUp(): void
    {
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

            return GraphTemplateSnapshot::find($id, self::REVISION, $this->malformed, $this->tweak);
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
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheWorker(): void
    {
        $paths = ['/templates/graphs/new', '/templates/graphs/3/edit'];
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            foreach ($paths as $path) {
                self::assertSame($status, $this->get($path)->getStatusCode(), $path);
                self::assertSame($status, $this->post($path, GraphTemplateSnapshot::posted(self::REVISION))->getStatusCode(), $path);
            }
        }
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    public function testANewTemplateOffersEveryFieldTheWorkerDefinesAndNoItemsYet(): void
    {
        $response = $this->get('/templates/graphs/new');
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'));
        $page = (string) $response->getContent();
        foreach (['Graph Template [new]', 'action="/templates/graphs/new"', 'maxlength="255"', 'Multiple Instances', 'Test Data Sources', 'Title (--title)', 'Height (--height)', 'Image Format (--imgformat)',
            'Auto Scale Options', 'Slope Mode (--slope-mode)', 'Use --alt-autoscale (ignoring given limits)', 'name="graph_template_edit[parameters][height][override]"',
            'name="graph_template_edit[parameters][height][value]"', 'name="graph_template_edit[graph_template_graph_id]" value="0"', 'name="graph_template_edit[_token]"',
            'href="/templates/graphs"', 'Allow graphs to override'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        // Items and inputs belong to a template that exists; the editor is one page with no script that resubmits it.
        foreach (['Graph Template Items', 'Graph Item Inputs', '<script', 'onchange', '<output>'] as $text) {
            self::assertStringNotContainsString($text, $page, $text);
        }
        self::assertMatchesRegularExpression('/name="graph_template_edit\[parameters\]\[slope_mode\]\[value\]"[^>]*checked/', $page);
        self::assertSame(1, $this->reads, 'one worker read per page');
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/graphs/new', 'HEAD'))->getContent());
        self::assertSame([], $this->writes);
    }

    public function testAnExistingTemplateShowsItsValuesItemsAndInputsEscaped(): void
    {
        $page = (string) $this->get('/templates/graphs/3/edit')->getContent();
        foreach (['Graph Template [edit: Edge &lt;i&gt;]', 'action="/templates/graphs/3/edit"', 'value="Edge &lt;i&gt;"', 'value="Edge &lt;t&gt;"', 'value="99"', 'value="600"', 'aria-label="Allow graphs to override Height (--height)"',
            'name="graph_template_edit[graph_template_graph_id]" value="31"', 'name="graph_template_edit[revision]" value="' . self::REVISION . '"',
            'Traffic &lt;b&gt; (traffic_in)', '&lt;HR&gt;', 'Item # 1', 'Item # 2', 'Graphs using it: 2', 'Allow graphs to override</label>', 'href="/graphing/graph-templates/3/inputs/new"', 'href="/graphing/graph-templates/3/inputs/7/delete"', 'aria-label="Delete Input &lt;one&gt;"', 'In &lt;i&gt;', '00FF00', 'Input &lt;one&gt;', 'href="/management/graph-template-inputs/3"', 'href="/graphing/graph-templates/3/inputs/7/edit"',
            'href="/templates/graphs/3/items/new"', 'href="/templates/graphs/3/items/11/edit"'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        foreach (['Edge <i>', 'Edge <t>', 'Input <one>', 'Traffic <b>'] as $raw) {
            self::assertStringNotContainsString($raw, $page, $raw);
        }
        self::assertMatchesRegularExpression('/name="graph_template_edit\[multiple\]"[^>]*checked/', $page);
        self::assertDoesNotMatchRegularExpression('/name="graph_template_edit\[test_source\]"[^>]*checked/', $page);
        self::assertMatchesRegularExpression('/name="graph_template_edit\[parameters\]\[height\]\[override\]"[^>]*checked/', $page);
        self::assertDoesNotMatchRegularExpression('/name="graph_template_edit\[parameters\]\[width\]\[override\]"[^>]*checked/', $page);
        self::assertMatchesRegularExpression('/name="graph_template_edit\[parameters\]\[auto_scale_opts\]\[value\]"[^>]*value="3"[^>]*checked/', $page);
        self::assertDoesNotMatchRegularExpression('/name="graph_template_edit\[parameters\]\[auto_scale_opts\]\[value\]"[^>]*value="1"[^>]*checked/', $page);
        self::assertSame(200, $this->get('/templates/graphs/3/edit?saved[]=1')->getStatusCode());
        self::assertStringContainsString('<output>Graph Template saved.</output>', (string) $this->get('/templates/graphs/3/edit?saved=1')->getContent());
        self::assertStringContainsString('<output>Graph Template item saved.</output>', (string) $this->get('/templates/graphs/3/edit?item=saved')->getContent());
        self::assertStringNotContainsString('<output>', (string) $this->get('/templates/graphs/3/edit?saved=yes')->getContent());
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/graphs/3/edit', 'HEAD'))->getContent());
    }

    public function testTheItemsTableOffersMovesAndRemovalThroughAFormOutsideTheEditor(): void
    {
        $page = (string) $this->get('/templates/graphs/3/edit')->getContent();
        // The buttons sit in the table, which is inside the editor's form, so they belong to a form of their own by its id.
        foreach (['<form id="graph-template-item-move" method="post" action="/templates/graphs/3/items/move">',
            'name="graph_template_item_move[revision]" value="' . GraphTemplateSnapshot::ITEMS_REVISION . '"', 'name="graph_template_item_move[_token]"',
            'form="graph-template-item-move" name="graph_template_item_move[moveDown]" value="11" aria-label="Move Item # 1 down"',
            'form="graph-template-item-move" name="graph_template_item_move[moveUp]" value="12" aria-label="Move Item # 2 up"',
            'href="/templates/graphs/3/items/11/remove" aria-label="Remove Item # 1"', 'href="/templates/graphs/3/items/12/remove" aria-label="Remove Item # 2"'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        // The first item cannot move up and the last cannot move down: the old page did nothing for either.
        foreach (['moveUp]" value="11"', 'moveDown]" value="12"'] as $absent) {
            self::assertStringNotContainsString($absent, $page, $absent);
        }
        // The move form is not nested in the editor's own form, which would make browsers drop it.
        self::assertSame(2, substr_count($page, '<form '));
        self::assertLessThan(strpos($page, '<form id="graph-template-item-move"'), strrpos(substr($page, 0, (int) strpos($page, '<form id="graph-template-item-move"')), '</form>'));
        // A template without items has nothing to move, and a new template has no items at all.
        $this->tweak = static fn(array $snapshot): array => ['items' => []] + $snapshot;
        self::assertStringNotContainsString('graph-template-item-move', (string) $this->get('/templates/graphs/3/edit')->getContent());
        $this->tweak = null;
        self::assertStringNotContainsString('graph-template-item-move', (string) $this->get('/templates/graphs/new')->getContent());
    }

    public function testTheOutcomeOfAMoveOrRemovalIsShownOnceAndOnlyForTheKnownOnes(): void
    {
        self::assertStringContainsString('<output>Graph Template item moved.</output>', (string) $this->get('/templates/graphs/3/edit?item=moved')->getContent());
        self::assertStringContainsString('<output>Graph Template item removed.</output>', (string) $this->get('/templates/graphs/3/edit?item=removed')->getContent());
        foreach (['/templates/graphs/3/edit?item=gone', '/templates/graphs/3/edit?item[]=moved', '/templates/graphs/3/edit'] as $uri) {
            self::assertStringNotContainsString('<output>', (string) $this->get($uri)->getContent(), $uri);
        }
    }

    public function testAValueTheInstallationNoLongerOffersStaysSelectable(): void
    {
        // A stored template can hold a choice that the installation no longer lists; the worker accepts it back.
        $this->tweak = static function (array $snapshot): array {
            $snapshot['fields'][4]['value'] = '7';

            return $snapshot;
        };
        self::assertStringContainsString('<option value="7" selected="selected">7</option>', (string) $this->get('/templates/graphs/3/edit')->getContent());
        $posted = GraphTemplateSnapshot::posted(self::REVISION);
        $posted['parameters']['image_format_id'] = ['value' => '7'];
        self::assertSame(303, $this->post('/templates/graphs/3/edit', $posted)->getStatusCode());
        self::assertSame(['override' => false, 'value' => '7'], $this->writes[0][2]['parameters']['image_format_id']);
    }

    public function testMissingTemplatesAndOutOfRangeIdsAnswer404WithoutAWorkerCallWhereTheColumnCannotHoldThem(): void
    {
        self::assertSame(404, $this->get('/templates/graphs/9/edit')->getStatusCode());
        $reads = $this->reads;
        foreach (['/templates/graphs/16777216/edit', '/templates/graphs/4294967296/edit', '/templates/graphs/9999999999/edit'] as $beyond) {
            self::assertSame(404, $this->get($beyond)->getStatusCode(), $beyond);
            self::assertSame(404, $this->post($beyond, GraphTemplateSnapshot::posted(self::REVISION))->getStatusCode(), $beyond);
        }
        self::assertSame($reads, $this->reads, 'an id beyond the column range never reaches the worker');
        // A route that is not a decimal id without a leading zero is not the editor at all.
        foreach (['/templates/graphs/0/edit', '/templates/graphs/03/edit', '/templates/graphs/x/edit', '/templates/graphs/12345678901/edit'] as $malformed) {
            self::assertSame(404, $this->get($malformed)->getStatusCode(), $malformed);
        }
        self::assertSame($reads, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testASubmissionSavesWhatTheFormPostedThroughTheWorker(): void
    {
        $fields = GraphTemplateSnapshot::posted(self::REVISION);
        $fields['name'] = ' Edge ';
        unset($fields['multiple']);
        $fields['test_source'] = '1';
        $fields['parameters']['width'] = ['override' => '1', 'value' => '640'];
        $fields['parameters']['slope_mode'] = ['value' => '1'];
        $response = $this->post('/templates/graphs/3/edit', $fields);
        self::assertSame([303, '/templates/graphs/3/edit?saved=1'], [$response->getStatusCode(), $response->headers->get('Location')]);
        [$actor, $id, $edit, $revision] = $this->writes[0];
        self::assertSame([42, 3, self::REVISION], [$actor, $id, $revision]);
        self::assertSame(['Edge', false, true, 31], [$edit['name'], $edit['multiple'], $edit['test_source'], $edit['graph_template_graph_id']]);
        // Every field is sent with its value, ticked or not: a graph template owns them all.
        self::assertCount(6, $edit['parameters']);
        self::assertSame(['override' => true, 'value' => '640'], $edit['parameters']['width']);
        self::assertSame(['override' => true, 'value' => '99'], $edit['parameters']['height']);
        self::assertSame(['override' => false, 'value' => 'Edge <t>'], $edit['parameters']['title']);
        self::assertSame(['override' => false, 'value' => true], $edit['parameters']['slope_mode']);
        self::assertSame(['override' => true, 'value' => '3'], $edit['parameters']['auto_scale_opts']);

        // A new template is saved without a revision, and the page returns to the editor of the template the worker made.
        $created = $this->post('/templates/graphs/new', ['revision' => '', 'graph_template_graph_id' => '0'] + GraphTemplateSnapshot::posted(self::REVISION));
        self::assertSame('/templates/graphs/9/edit?saved=1', $created->headers->get('Location'));
        self::assertSame([42, 0, null, 0], [$this->writes[1][0], $this->writes[1][1], $this->writes[1][3], $this->writes[1][2]['graph_template_graph_id']]);
    }

    public function testASaveNoGraphUsesIsASuccessLikeAnyOther(): void
    {
        $this->saved = new GraphTemplateSaved(3, 0);
        $response = $this->post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(self::REVISION));
        self::assertSame([303, '/templates/graphs/3/edit?saved=1'], [$response->getStatusCode(), $response->headers->get('Location')]);
    }

    public function testARadioGroupWithNothingCheckedIsAnEmptyValueNotALostRow(): void
    {
        $this->tweak = static function (array $snapshot): array {
            $snapshot['fields'][5]['value'] = '';

            return $snapshot;
        };
        $posted = GraphTemplateSnapshot::posted(self::REVISION);
        $posted['parameters']['auto_scale_opts'] = ['override' => '1'];
        self::assertSame(303, $this->post('/templates/graphs/3/edit', $posted)->getStatusCode());
        self::assertSame(['override' => true, 'value' => ''], $this->writes[0][2]['parameters']['auto_scale_opts']);
    }

    public function testInvalidSubmissionsAreRefusedBeforeAnyWrite(): void
    {
        $valid = GraphTemplateSnapshot::posted(self::REVISION);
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
                $response = $this->post($path, array_replace($valid, $change));
                self::assertSame(422, $response->getStatusCode(), $name . ' ' . $path);
                self::assertStringContainsString($message, html_entity_decode((string) $response->getContent(), ENT_QUOTES | ENT_HTML5), $name . ' ' . $path);
                self::assertStringNotContainsString('<script>', (string) $response->getContent(), $name);
            }
        }
        self::assertSame([], $this->writes);
    }

    public function testANumberTheColumnCannotHoldIsRefusedBeforeTheWorkerSaves(): void
    {
        $valid = GraphTemplateSnapshot::posted(self::REVISION);
        foreach (['height', 'width'] as $field) {
            foreach (['8388608', '-8388609', '99999999999999999999'] as $value) {
                // Ticked or not, the value is the template's own and is stored.
                foreach (['1', null] as $override) {
                    $fields = $valid;
                    $fields['parameters'][$field] = ['override' => $override, 'value' => $value];
                    $response = $this->post('/templates/graphs/3/edit', $fields);
                    self::assertSame(422, $response->getStatusCode(), $field . ' ' . $value);
                    self::assertStringContainsString('Enter a whole number from -8388608 to 8388607.', (string) $response->getContent(), $field . ' ' . $value);
                }
            }
        }
        // The message sits on the field it concerns.
        $fields = $valid;
        $fields['parameters']['width'] = ['override' => '1', 'value' => '8388608'];
        $page = (string) $this->post('/templates/graphs/new', $fields)->getContent();
        self::assertStringContainsString('Enter a whole number from -8388608 to 8388607.', $this->rowOf($page, 'graph_template_edit[parameters][width][value]'));
        self::assertStringNotContainsString('Enter a whole number', $this->rowOf($page, 'graph_template_edit[parameters][height][value]'));
        self::assertSame([], $this->writes);
        $this->reads = 0;
        // The bounds themselves are fine, and what is not a whole number stays with the worker and its legacy message.
        foreach (['8388607', '-8388608', '0', '', 'tall'] as $value) {
            $fields = $valid;
            $fields['parameters']['height'] = ['override' => '1', 'value' => $value];
            self::assertSame(303, $this->post('/templates/graphs/3/edit', $fields)->getStatusCode(), $value);
        }
        self::assertCount(5, $this->writes);
        self::assertSame(5, $this->reads, 'one read per submission, the one that builds the form');
    }

    public function testWorkerOutcomesMapToResponses(): void
    {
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
            $response = $this->post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(self::REVISION));
            self::assertSame($status, $response->getStatusCode(), $name);
            self::assertStringContainsString($message, (string) $response->getContent(), $name);
            self::assertStringNotContainsString('secret', (string) $response->getContent(), $name);
        }
        self::assertSame([], $this->writes);
        // A refusal the worker makes about a field is drawn on that field, and one about a field the form hides on the form.
        $this->failure = new GraphTemplateRejected('Enter at most %count% characters.', ['%count%' => '5'], 'title');
        $page = (string) $this->post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(self::REVISION))->getContent();
        self::assertStringContainsString('Enter at most 5 characters.', $this->rowOf($page, 'graph_template_edit[parameters][title][value]'));
        self::assertStringNotContainsString('Enter at most 5', $this->rowOf($page, 'graph_template_edit[parameters][height][value]'));
        $this->failure = new GraphTemplateRejected('Invalid command.', [], 'graph_template_graph_id');
        self::assertStringContainsString('Invalid command.', (string) $this->post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(self::REVISION))->getContent());
        // The submitted values survive a refusal, so nothing typed is lost.
        $this->failure = new GraphTemplateConflict();
        self::assertStringContainsString('value="Typed &lt;name&gt;"', (string) $this->post('/templates/graphs/3/edit', ['name' => 'Typed <name>'] + GraphTemplateSnapshot::posted(self::REVISION))->getContent());
    }

    public function testAGrantRevokedBeforeTheReadIsRefusedAtTheRead(): void
    {
        // The application authorizes again when it reads, so a grant revoked between the two checks still stops the page.
        foreach ([[false, 403], [true, 401]] as [$unauthenticated, $status]) {
            $this->readFailure = new GraphTemplateAccessDenied($unauthenticated);
            self::assertSame($status, $this->get('/templates/graphs/3/edit')->getStatusCode());
            self::assertSame($status, $this->post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(self::REVISION))->getStatusCode());
        }
        self::assertSame([], $this->writes);
    }

    public function testAnUnreachableMainDatabaseOnACollectorIsAControlledServiceUnavailable(): void
    {
        $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
        foreach (['/templates/graphs/new', '/templates/graphs/3/edit'] as $path) {
            $response = $this->get($path);
            self::assertSame(503, $response->getStatusCode(), $path);
            self::assertSame('30', $response->headers->get('Retry-After'), $path);
            self::assertStringNotContainsString('secret', (string) $response->getContent(), $path);
        }
        // The read that builds the form comes first, so a submission is refused the same way and writes nothing.
        self::assertSame(503, $this->post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(self::REVISION))->getStatusCode());
        // The grant cannot be read either: nothing is started, and the answer is the same.
        $this->readFailure = null;
        $this->accessFailure = new \RuntimeException('database down');
        $reads = $this->reads;
        self::assertSame(503, $this->get('/templates/graphs/3/edit')->getStatusCode());
        self::assertSame(503, $this->post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(self::REVISION))->getStatusCode());
        self::assertSame($reads, $this->reads);
        $this->accessFailure = null;
        // A worker that answered something the page cannot parse is the same unknown outcome.
        $this->malformed = true;
        self::assertSame(503, $this->get('/templates/graphs/3/edit')->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testRedirectsAndFormsStayBelowTheInstallationDirectory(): void
    {
        $this->urlPath = '/cacti/';
        $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php'];
        $saved = $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/3/edit', 'POST', [self::FORM => GraphTemplateSnapshot::posted(self::REVISION) + ['_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost'] + $server));
        self::assertSame([303, '/cacti/app.php/templates/graphs/3/edit?saved=1'], [$saved->getStatusCode(), $saved->headers->get('Location')]);
        $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/3/edit', server: $server))->getContent();
        foreach (['action="/cacti/app.php/templates/graphs/3/edit"', 'href="/cacti/app.php/templates/graphs"', 'href="/cacti/app.php/management/graph-template-inputs/3"', 'href="/cacti/app.php/graphing/graph-templates/3/inputs/7/edit"'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        // The item editor is a Symfony route below the front controller.
        self::assertMatchesRegularExpression('#href="/cacti/app\.php/templates/graphs/3/items/new"#', $page);
        $new = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/new', server: $server))->getContent();
        self::assertStringContainsString('action="/cacti/app.php/templates/graphs/new"', $new);
    }

    public function testFrenchIsSelectedFromTheUserPreference(): void
    {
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
            self::assertSame('fr', $request->getLocale(), $path);
            self::assertStringContainsString('<html lang="fr">', $page, $path);
            foreach ($texts as $text) {
                self::assertStringContainsString($text, $page, $path . ' ' . $text);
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
            $refused = $this->kernel->handle(Request::create('/templates/graphs/3/edit', 'POST', [self::FORM => GraphTemplateSnapshot::posted(self::REVISION) + ['_token' => 'csrf-token']], ['Cacti' => 'fixture'], server: ['HTTP_ORIGIN' => 'http://localhost']));
            self::assertSame($status, $refused->getStatusCode(), $message);
            self::assertStringContainsString($message, (string) $refused->getContent());
        }
        // A row the form lost is refused in the user's language too.
        $this->failure = null;
        $lost = GraphTemplateSnapshot::posted(self::REVISION);
        unset($lost['parameters']['title']);
        $refused = $this->kernel->handle(Request::create('/templates/graphs/3/edit', 'POST', [self::FORM => $lost + ['_token' => 'csrf-token']], ['Cacti' => 'fixture'], server: ['HTTP_ORIGIN' => 'http://localhost']));
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('Saisissez une valeur.', (string) $refused->getContent());
    }

    public function testASaveCostsTwoWorkerCalls(): void
    {
        $this->post('/templates/graphs/3/edit', GraphTemplateSnapshot::posted(self::REVISION));
        // The read that builds the form and checks the submission, then the save: the query budget of the page.
        self::assertSame([1, 1], [$this->reads, count($this->writes)]);
    }

    /** The text of the row that holds the control of the given name, errors included. */
    private function rowOf(string $page, string $name): string
    {
        $document = new \DOMDocument();
        self::assertTrue(@$document->loadHTML('<?xml encoding="utf-8"?>' . $page));
        $control = (new \DOMXPath($document))->query('//*[@name="' . $name . '"]')->item(0);
        self::assertNotNull($control, $name);

        return (string) $control->parentNode?->textContent;
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, array $fields): Response
    {
        // A null field is left out of the request, as a browser leaves out what it does not submit.
        return $this->kernel->handle(Request::create($uri, 'POST', [self::FORM => self::withoutNulls($fields + ['_token' => 'csrf-token'])], server: ['HTTP_ORIGIN' => 'http://localhost']));
    }

    /**
     * @param array<mixed> $fields
     * @return array<mixed>
     */
    private static function withoutNulls(array $fields): array
    {
        return array_map(static fn(mixed $value): mixed => is_array($value) ? self::withoutNulls($value) : $value, array_filter($fields, static fn(mixed $value): bool => $value !== null));
    }
}
