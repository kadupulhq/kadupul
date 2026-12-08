<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Domain\AggregateTemplateSaved;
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
 * The aggregate template editor: two native steps for a new template, the
 * editor itself and every refusal, through the real kernel with the gateway
 * replaced by a recording double whose answers have the worker's shape.
 */
final class AggregateTemplateEditorRoutesTest extends TestCase
{
    private const string REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string FORM = 'aggregate_template_edit';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $malformed = false;
    private ?\Throwable $accessFailure = null;
    private ?\Closure $tweak = null;
    private int $reads = 0;
    private ?\Throwable $readFailure = null;
    private ?\Throwable $failure = null;
    private AggregateTemplateSaved $saved;
    /** @var list<array{int, int, array<string, mixed>, ?string}> */
    private array $writes = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        $this->saved = new AggregateTemplateSaved(3, true, 2);
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(AggregateTemplateEditorAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->accessFailure !== null ? throw $this->accessFailure : ($this->denied ? throw new AggregateTemplateAccessDenied(false) : $this->actor));
        $container->set(AggregateTemplateEditorAccess::class, $access);

        $gateway = $this->createMock(AggregateTemplateEditorGateway::class);
        $gateway->method('find')->willReturnCallback(function (int $actor, int $id, int $graphTemplateId): array {
            $this->reads++;
            if ($this->readFailure !== null) {
                throw $this->readFailure;
            }
            if (($id > 0 && $id !== 3) || ($graphTemplateId > 0 && $graphTemplateId !== 5)) {
                throw new AggregateTemplateNotFound('Aggregate template not found.');
            }

            return AggregateTemplateSnapshot::find($id, $graphTemplateId, self::REVISION, $this->malformed, $this->tweak);
        });
        $gateway->method('save')->willReturnCallback(function (int $actor, int $id, AggregateTemplateEdit $edit, ?string $revision): AggregateTemplateSaved {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->writes[] = [$actor, $id, $edit->toArray(), $revision];

            return $id === 0 ? new AggregateTemplateSaved(9, true, 0) : $this->saved;
        });
        $container->set(AggregateTemplateEditorGateway::class, $gateway);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheWorker(): void
    {
        $paths = ['/templates/aggregates/new', '/templates/aggregates/new/5', '/templates/aggregates/3/edit'];
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            foreach ($paths as $path) {
                self::assertSame($status, $this->get($path)->getStatusCode(), $path);
                if ($path !== $paths[0]) {
                    self::assertSame($status, $this->post($path, AggregateTemplateSnapshot::posted(self::REVISION))->getStatusCode(), $path);
                }
            }
        }
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    public function testANewTemplateFirstChoosesItsGraphTemplateWithAPlainForm(): void
    {
        $response = $this->get('/templates/aggregates/new');
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'));
        $page = (string) $response->getContent();
        foreach (['Aggregate Template [new]', 'method="get"', 'action="/templates/aggregates/new"', 'name="graph_template_id"', '<option value="5">Traffic &lt;b&gt;</option>',
            '<option value="6">Traffic &lt;b&gt;</option>', 'Choose a graph template', '<button type="submit">Continue</button>', 'href="/templates/aggregates"'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        // Choosing needs no script: nothing here submits the form for the browser.
        self::assertStringNotContainsString('<script', $page);
        self::assertStringNotContainsString('onchange', $page);
        self::assertStringNotContainsString('_token', $page);
        self::assertSame(1, $this->reads);
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/aggregates/new', 'HEAD'))->getContent());

        $chosen = $this->get('/templates/aggregates/new?graph_template_id=5');
        self::assertSame([303, '/templates/aggregates/new/5'], [$chosen->getStatusCode(), $chosen->headers->get('Location')]);
        foreach (['/templates/aggregates/new?graph_template_id=99', '/templates/aggregates/new?graph_template_id=', '/templates/aggregates/new?graph_template_id[]=5',
            '/templates/aggregates/new?graph_template_id=5&extra=1', '/templates/aggregates/new?graph_template_id=5%20'] as $refused) {
            $response = $this->get($refused);
            self::assertSame(422, $response->getStatusCode(), $refused);
            self::assertNull($response->headers->get('Location'), $refused);
        }
        self::assertSame([], $this->writes);
    }

    public function testTheSecondStepOffersEverythingTheWorkerDefines(): void
    {
        $response = $this->get('/templates/aggregates/new/5');
        self::assertSame(200, $response->getStatusCode());
        $page = (string) $response->getContent();
        foreach (['Aggregate Template [new]', 'Source Graph Template', 'Traffic &lt;b&gt;', 'action="/templates/aggregates/new/5"', 'maxlength="64"',
            'Height (--height)', 'Image Format (--imgformat)', 'Auto Scale Options', 'Slope Mode (--slope-mode)', 'Right Axis Format (--right-axis-format &lt;format&gt;)',
            'Use --alt-autoscale (ignoring given limits)', 'Keep Graph Types', 'Convert to LINE1 Graph', 'No Totals', 'Total Similar Data Sources', 'No Reordering',
            '|host_description|, |query_ifIndex|', 'name="aggregate_template_edit[parameters][height][override]"', 'name="aggregate_template_edit[parameters][height][value]"',
            'name="aggregate_template_edit[items][11][color_template]"', 'name="aggregate_template_edit[items][11][skip]"', 'name="aggregate_template_edit[items][11][total]"',
            'name="aggregate_template_edit[_token]"', 'Blue &lt;team&gt;', '&lt;HR&gt;'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        // An item the old page forced to Skip has no boxes, and an item without a color no color template.
        self::assertStringNotContainsString('aggregate_template_edit[items][12]', $page);
        self::assertStringNotContainsString('aggregate_template_edit[items][13][color_template]', $page);
        self::assertStringContainsString('aggregate_template_edit[items][13][skip]', $page);
        self::assertMatchesRegularExpression('/name="aggregate_template_edit\[items\]\[11\]\[total\]"[^>]*checked/', $page);
        self::assertStringNotContainsString('<script', $page);
        self::assertSame(1, $this->reads, 'one worker read per page');
        self::assertSame([], $this->writes);
    }

    public function testAValueTheInstallationNoLongerOffersStaysSelectable(): void
    {
        // A stored template can hold a graph type, or a graph configuration choice, that the installation no longer lists; the worker accepts it back.
        $this->tweak = static function (array $snapshot): array {
            $snapshot['template']['graph_type'] = 99;
            $snapshot['fields'][5]['value'] = '7';
            $snapshot['fields'][5]['override'] = true;

            return $snapshot;
        };
        $page = (string) $this->get('/templates/aggregates/3/edit')->getContent();
        self::assertStringContainsString('<option value="99" selected="selected">99</option>', $page);
        self::assertStringContainsString('<option value="7" selected="selected">7</option>', $page);
        self::assertSame(303, $this->post('/templates/aggregates/3/edit', ['graph_type' => '99', 'parameters' => ['image_format_id' => ['override' => '1', 'value' => '7']] + AggregateTemplateSnapshot::posted(self::REVISION)['parameters']] + AggregateTemplateSnapshot::posted(self::REVISION))->getStatusCode());
        self::assertSame(['99', ['override' => true, 'value' => '7']], [(string) $this->writes[0][2]['graph_type'], $this->writes[0][2]['parameters']['image_format_id']]);
    }

    public function testAnExistingTemplateShowsItsValuesEscapedAndItsOverrides(): void
    {
        $page = (string) $this->get('/templates/aggregates/3/edit')->getContent();
        foreach (['Aggregate Template [edit: Edge &lt;i&gt;]', 'value="Edge &lt;i&gt;"', 'value="p&lt;x&gt;"', 'value="99"', '<option value="8388607">', 'aria-label="Override Height (--height)"',
            'name="aggregate_template_edit[revision]" value="' . self::REVISION . '"'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        self::assertStringNotContainsString('Edge <i>', $page);
        self::assertMatchesRegularExpression('/name="aggregate_template_edit\[parameters\]\[height\]\[override\]"[^>]*checked/', $page);
        self::assertDoesNotMatchRegularExpression('/name="aggregate_template_edit\[parameters\]\[width\]\[override\]"[^>]*checked/', $page);
        self::assertStringContainsString('<option value="4" selected="selected">Convert to LINE1 Graph</option>', $page);
        // The stored color template is the one selected.
        self::assertMatchesRegularExpression('/<option value="4" selected="selected">Blue &lt;team&gt;<\/option>/', $page);
        self::assertSame(200, $this->get('/templates/aggregates/3/edit?saved[]=1')->getStatusCode());
        foreach (['1' => 'Aggregate Template saved.', 'unchanged' => 'Nothing changed, so nothing was saved.'] as $flag => $message) {
            self::assertStringContainsString('<output>' . $message . '</output>', (string) $this->get('/templates/aggregates/3/edit?saved=' . $flag)->getContent());
        }
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/aggregates/3/edit', 'HEAD'))->getContent());
    }

    public function testMissingTemplatesAndOutOfRangeIdsAnswer404WithoutAWorkerCallWhereTheColumnCannotHoldThem(): void
    {
        foreach (['/templates/aggregates/9/edit', '/templates/aggregates/new/99'] as $missing) {
            self::assertSame(404, $this->get($missing)->getStatusCode(), $missing);
        }
        $reads = $this->reads;
        foreach (['/templates/aggregates/4294967296/edit', '/templates/aggregates/new/4294967296', '/templates/aggregates/9999999999/edit'] as $beyond) {
            self::assertSame(404, $this->get($beyond)->getStatusCode(), $beyond);
            self::assertSame(404, $this->post($beyond, AggregateTemplateSnapshot::posted(self::REVISION))->getStatusCode(), $beyond);
        }
        self::assertSame($reads, $this->reads, 'an id beyond the column range never reaches the worker');
        // A route that is not a decimal id without a leading zero is not the editor at all.
        foreach (['/templates/aggregates/0/edit', '/templates/aggregates/03/edit', '/templates/aggregates/new/0', '/templates/aggregates/x/edit', '/templates/aggregates/12345678901/edit'] as $malformed) {
            self::assertSame(404, $this->get($malformed)->getStatusCode(), $malformed);
        }
        self::assertSame($reads, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testASubmissionSavesWhatTheFormPostedThroughTheWorker(): void
    {
        $fields = AggregateTemplateSnapshot::posted(self::REVISION);
        $fields['name'] = ' Edge ';
        $fields['parameters']['width'] = ['override' => '1', 'value' => '640'];
        // The value of a row that is not overridden belongs to the graph template, so it is not read and not checked.
        $fields['parameters']['image_format_id'] = ['value' => 'garbage that is not a choice'];
        $response = $this->post('/templates/aggregates/3/edit', $fields);
        self::assertSame([303, '/templates/aggregates/3/edit?saved=1'], [$response->getStatusCode(), $response->headers->get('Location')]);
        [$actor, $id, $edit, $revision] = $this->writes[0];
        self::assertSame([42, 3, self::REVISION], [$actor, $id, $revision]);
        self::assertSame(['Edge', 5, 'pfx', true, 4, 2, 1, 'Sum', 4], [$edit['name'], $edit['graph_template_id'], $edit['gprint_prefix'], $edit['gprint_format'], $edit['graph_type'], $edit['total'], $edit['total_type'], $edit['total_prefix'], $edit['order_type']]);
        self::assertSame(['override' => true, 'value' => '640'], $edit['parameters']['width']);
        self::assertSame(['override' => true, 'value' => '99'], $edit['parameters']['height']);
        self::assertSame(['override' => false], $edit['parameters']['image_format_id']);
        self::assertSame(['override' => true, 'value' => true], $edit['parameters']['slope_mode']);
        self::assertSame(['override' => true, 'value' => '3'], $edit['parameters']['auto_scale_opts']);
        self::assertSame(['override' => true, 'value' => '0'], $edit['parameters']['right_axis_format']);
        // 11 is posted as chosen; 12 is forced to Skip whatever was posted; 13 has no color select, so its stored color template stays.
        self::assertSame([11 => ['color_template' => 4, 'skip' => false, 'total' => true], 12 => ['color_template' => 0, 'skip' => true, 'total' => false], 13 => ['color_template' => 0, 'skip' => true, 'total' => false]], $edit['items']);
        self::assertCount(8, $edit['parameters']);

        $created = $this->post('/templates/aggregates/new/5', ['revision' => ''] + AggregateTemplateSnapshot::posted(self::REVISION));
        self::assertSame('/templates/aggregates/9/edit?saved=1', $created->headers->get('Location'));
        self::assertSame([42, 0, null], [$this->writes[1][0], $this->writes[1][1], $this->writes[1][3]]);
    }

    public function testAnUnchangedSaveAndOneWithNothingToRegenerateAreBothSuccesses(): void
    {
        $this->saved = new AggregateTemplateSaved(3, false, 0);
        self::assertSame('/templates/aggregates/3/edit?saved=unchanged', $this->post('/templates/aggregates/3/edit', AggregateTemplateSnapshot::posted(self::REVISION))->headers->get('Location'));
        // A changed template no aggregate graph uses has nothing to regenerate: the worker reports it as saved.
        $this->saved = new AggregateTemplateSaved(3, true, 0);
        self::assertTrue($this->saved->nothingToRegenerate());
        $response = $this->post('/templates/aggregates/3/edit', AggregateTemplateSnapshot::posted(self::REVISION));
        self::assertSame([303, '/templates/aggregates/3/edit?saved=1'], [$response->getStatusCode(), $response->headers->get('Location')]);
        self::assertCount(2, $this->writes);
    }

    public function testInvalidSubmissionsAreRefusedBeforeAnyWrite(): void
    {
        $valid = AggregateTemplateSnapshot::posted(self::REVISION);
        // Each case is refused by the guard it names: the page says which one.
        $cases = [
            'missing token' => [['_token' => null], 'The CSRF token is invalid'],
            'wrong token' => [['_token' => 'forged'], 'The CSRF token is invalid'],
            'extra field' => [['extra' => '1'], 'Unexpected fields were submitted.'],
            'extra parameter' => [['parameters' => $valid['parameters'] + ['nonsense' => ['override' => '1', 'value' => 'x']]], 'Unexpected fields were submitted.'],
            'array where text is expected' => [['name' => ['x']], 'This value is not valid.'],
            'blank name' => [['name' => '  '], 'Enter a value.'],
            'multi-line name' => [['name' => "a\nb"], 'Enter single-line text.'],
            'name over the column' => [['name' => str_repeat('é', 65)], 'Enter at most 64 characters.'],
            'prefix over the column' => [['gprint_prefix' => str_repeat('p', 65)], 'Enter at most 64 characters.'],
            'graph type not offered' => [['graph_type' => '77'], 'The selected choice is invalid.'],
            'total not offered' => [['total' => 'x'], 'The selected choice is invalid.'],
            'order not offered' => [['order_type' => ''], 'Choose one of the offered values.'],
            'choice not offered' => [['parameters' => ['image_format_id' => ['override' => '1', 'value' => '99']] + $valid['parameters']], 'The selected choice is invalid.'],
            'radio not offered' => [['parameters' => ['auto_scale_opts' => ['override' => '1', 'value' => '9']] + $valid['parameters']], 'The selected choice is invalid.'],
            'color template not offered' => [['items' => [11 => ['color_template' => '77', 'total' => '1']] + $valid['items']], 'The selected choice is invalid.'],
            'item the graph template lacks' => [['items' => [77 => ['skip' => '1']] + $valid['items']], 'Unexpected fields were submitted.'],
            'boxes for an item the page forces' => [['items' => [12 => ['skip' => '1', 'total' => '1']] + $valid['items']], 'Unexpected fields were submitted.'],
            'array for an override value' => [['parameters' => ['height' => ['override' => '1', 'value' => ['1']]] + $valid['parameters']], 'This value is not valid.'],
            'an item both skipped and totaled' => [['items' => [11 => ['skip' => '1', 'total' => '1']] + $valid['items']], 'An item cannot be both skipped and totaled.'],
            'nothing totaled' => [['items' => [11 => ['color_template' => '4'], 13 => []] + $valid['items']], 'Tick Total on at least one item.'],
        ];
        foreach ($cases as $name => [$change, $message]) {
            foreach (['/templates/aggregates/3/edit', '/templates/aggregates/new/5'] as $path) {
                $response = $this->post($path, array_replace($valid, $change));
                self::assertSame(422, $response->getStatusCode(), $name . ' ' . $path);
                self::assertStringContainsString($message, html_entity_decode((string) $response->getContent(), ENT_QUOTES | ENT_HTML5), $name . ' ' . $path);
                self::assertStringNotContainsString('<script>', (string) $response->getContent(), $name);
            }
        }
        self::assertSame([], $this->writes);
    }

    public function testNoneClearsAStoredColorTemplateAndAnUnchangedValueOfARefusedFormIsShownAgain(): void
    {
        // The "None" option posts an empty value: the old page posted 0 and saved it.
        $fields = AggregateTemplateSnapshot::posted(self::REVISION);
        $fields['items'][11] = ['color_template' => '', 'total' => '1'];
        self::assertSame(303, $this->post('/templates/aggregates/3/edit', $fields)->getStatusCode());
        self::assertSame(0, $this->writes[0][2]['items'][11]['color_template']);
        // A refused form shows the graph template's value of a row that is not overridden, so ticking it later starts from that value.
        $fields = AggregateTemplateSnapshot::posted(self::REVISION);
        $fields['name'] = ' ';
        $fields['parameters']['width'] = ['value' => 'typed and discarded'];
        $fields['parameters']['slope_mode'] = [];
        $page = (string) $this->post('/templates/aggregates/3/edit', $fields)->getContent();
        self::assertMatchesRegularExpression('/name="aggregate_template_edit\[parameters\]\[width\]\[value\]"[^>]*value="600"/', $page);
        self::assertStringNotContainsString('typed and discarded', $page);
        self::assertMatchesRegularExpression('/name="aggregate_template_edit\[parameters\]\[width\]\[override\]"(?![^>]*checked)/', $page);
        self::assertCount(1, $this->writes);
    }

    public function testANumberTheColumnCannotHoldIsRefusedBeforeTheWorkerSaves(): void
    {
        $valid = AggregateTemplateSnapshot::posted(self::REVISION);
        foreach (['height', 'width', 'base_value'] as $field) {
            foreach (['8388608', '-8388609', '99999999999999999999'] as $value) {
                $fields = $valid;
                $fields['parameters'][$field] = ['override' => '1', 'value' => $value];
                $response = $this->post('/templates/aggregates/3/edit', $fields);
                self::assertSame(422, $response->getStatusCode(), $field . ' ' . $value);
                self::assertStringContainsString('Enter a whole number from -8388608 to 8388607.', (string) $response->getContent(), $field . ' ' . $value);
            }
        }
        // The message sits on the field it concerns.
        $fields = $valid;
        $fields['parameters']['width'] = ['override' => '1', 'value' => '8388608'];
        $page = (string) $this->post('/templates/aggregates/new/5', $fields)->getContent();
        self::assertMatchesRegularExpression('/Enter a whole number from -8388608 to 8388607\..*name="aggregate_template_edit\[parameters\]\[width\]\[value\]"|name="aggregate_template_edit\[parameters\]\[width\]\[value\]".{0,400}Enter a whole number/s', $page);
        self::assertSame([], $this->writes);
        // A value that is not a whole number is the worker's to refuse with the legacy message; the bounds themselves are fine.
        foreach (['8388607', '-8388608', '0', ''] as $value) {
            $fields = $valid;
            $fields['parameters']['height'] = ['override' => '1', 'value' => $value];
            self::assertSame(303, $this->post('/templates/aggregates/3/edit', $fields)->getStatusCode(), $value);
        }
        // Not overridden: whatever the field holds is the graph template's and is not checked.
        $fields = $valid;
        $fields['parameters']['height'] = ['value' => '99999999999'];
        self::assertSame(303, $this->post('/templates/aggregates/3/edit', $fields)->getStatusCode());
        self::assertCount(5, $this->writes);
    }

    public function testWorkerOutcomesMapToResponses(): void
    {
        $cases = [
            'stale' => [new AggregateTemplateConflict(), 409, 'The Aggregate Template changed since you opened this page. Reload before retrying.'],
            'rejected field' => [new AggregateTemplateRejected('Choose one of the offered values.', [], 'graph_type'), 422, 'Choose one of the offered values.'],
            'rejected value' => [new AggregateTemplateRejected('Enter at most %count% characters.', ['%count%' => '5'], 'unit_exponent_value'), 422, 'Enter at most 5 characters.'],
            'rejected form' => [new AggregateTemplateRejected('Invalid command.', [], 'items'), 422, 'Invalid command.'],
            'rejected without a field' => [new AggregateTemplateRejected('Invalid command.'), 422, 'Invalid command.'],
            'gone' => [new AggregateTemplateNotFound('x'), 404, 'Aggregate Template not found.'],
            'denied at write time' => [new AggregateTemplateAccessDenied(false), 403, 'Access denied.'],
            'unauthenticated at write time' => [new AggregateTemplateAccessDenied(true), 401, 'Access denied.'],
            // The worker rolled the whole save back with the failed push-out, so the page says nothing was saved.
            'regeneration failed' => [new AggregateTemplateRegenerationFailed(), 502, 'so nothing was saved'],
            'unknown outcome' => [new \RuntimeException('SQLSTATE[HY000] secret host'), 502, 'Save outcome is uncertain.'],
        ];
        foreach ($cases as $name => [$failure, $status, $message]) {
            $this->failure = $failure;
            $response = $this->post('/templates/aggregates/3/edit', AggregateTemplateSnapshot::posted(self::REVISION));
            self::assertSame($status, $response->getStatusCode(), $name);
            self::assertStringContainsString($message, (string) $response->getContent(), $name);
            self::assertStringNotContainsString('secret', (string) $response->getContent(), $name);
        }
        self::assertSame([], $this->writes);
        // The submitted values survive a refusal, so nothing typed is lost.
        $this->failure = new AggregateTemplateConflict();
        self::assertStringContainsString('value="Typed &lt;name&gt;"', (string) $this->post('/templates/aggregates/3/edit', ['name' => 'Typed <name>'] + AggregateTemplateSnapshot::posted(self::REVISION))->getContent());
    }

    public function testAGrantRevokedBeforeTheReadIsRefusedAtTheRead(): void
    {
        // The application authorizes again when it reads, so a grant revoked between the two checks still stops the page.
        foreach ([[false, 403], [true, 401]] as [$unauthenticated, $status]) {
            $this->readFailure = new AggregateTemplateAccessDenied($unauthenticated);
            self::assertSame($status, $this->get('/templates/aggregates/3/edit')->getStatusCode());
            self::assertSame($status, $this->post('/templates/aggregates/3/edit', AggregateTemplateSnapshot::posted(self::REVISION))->getStatusCode());
        }
        self::assertSame([], $this->writes);
    }

    public function testAnUnreachableMainDatabaseOnACollectorIsAControlledServiceUnavailable(): void
    {
        $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
        foreach (['/templates/aggregates/new', '/templates/aggregates/new/5', '/templates/aggregates/3/edit'] as $path) {
            $response = $this->get($path);
            self::assertSame(503, $response->getStatusCode(), $path);
            self::assertSame('30', $response->headers->get('Retry-After'), $path);
            self::assertStringNotContainsString('secret', (string) $response->getContent(), $path);
        }
        // The read that builds the form comes first, so a submission is refused the same way and writes nothing.
        self::assertSame(503, $this->post('/templates/aggregates/3/edit', AggregateTemplateSnapshot::posted(self::REVISION))->getStatusCode());
        // The grant cannot be read either: nothing is started, and the answer is the same.
        $this->readFailure = null;
        $this->accessFailure = new \RuntimeException('database down');
        $reads = $this->reads;
        self::assertSame(503, $this->get('/templates/aggregates/3/edit')->getStatusCode());
        self::assertSame(503, $this->post('/templates/aggregates/3/edit', AggregateTemplateSnapshot::posted(self::REVISION))->getStatusCode());
        self::assertSame($reads, $this->reads);
        $this->accessFailure = null;
        // A worker that answered something the page cannot parse is the same unknown outcome.
        $this->readFailure = null;
        $this->malformed = true;
        self::assertSame(503, $this->get('/templates/aggregates/3/edit')->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testRedirectsAndFormsStayBelowTheInstallationDirectory(): void
    {
        $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php'];
        $saved = $this->kernel->handle(Request::create('/cacti/app.php/templates/aggregates/3/edit', 'POST', [self::FORM => AggregateTemplateSnapshot::posted(self::REVISION) + ['_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost'] + $server));
        self::assertSame([303, '/cacti/app.php/templates/aggregates/3/edit?saved=1'], [$saved->getStatusCode(), $saved->headers->get('Location')]);
        $chosen = $this->kernel->handle(Request::create('/cacti/app.php/templates/aggregates/new?graph_template_id=5', server: $server));
        self::assertSame('/cacti/app.php/templates/aggregates/new/5', $chosen->headers->get('Location'));
        $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/aggregates/new/5', server: $server))->getContent();
        self::assertStringContainsString('action="/cacti/app.php/templates/aggregates/new/5"', $page);
        self::assertStringContainsString('href="/cacti/app.php/templates/aggregates"', $page);
        $first = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/aggregates/new', server: $server))->getContent();
        self::assertStringContainsString('action="/cacti/app.php/templates/aggregates/new"', $first);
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
            '/templates/aggregates/new' => ['Modèle d&#039;agrégat [nouveau]', 'Choisissez un modèle de graphique', 'Continuer'],
            '/templates/aggregates/3/edit' => ['Modèle d’agrégat [modifier : Edge &lt;i&gt;]', 'Hauteur (--height)', 'Remplacer cette valeur', 'Conserver les types de graphiques', 'Élément n° 1', 'Sauvegarder'],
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
            [new AggregateTemplateConflict(), 409, 'Le modèle d’agrégat a changé depuis l’ouverture de cette page.'],
            [new AggregateTemplateRejected('Enter a whole number from %min% to %max%.', ['%min%' => '1', '%max%' => '5'], 'height'), 422, 'Saisissez un nombre entier de 1 à 5.'],
            [new AggregateTemplateRejected('Invalid command.', [], 'items'), 422, 'Commande non valide.'],
            [new AggregateTemplateRegenerationFailed(), 502, 'Les graphiques agrégés n’ont pas pu être régénérés à partir du modèle ; rien n’a donc été enregistré. Réessayez.'],
            [new \RuntimeException(), 502, 'Le résultat de l’enregistrement est incertain. Rechargez la page avant de réessayer.'],
        ];
        foreach ($refusals as [$failure, $status, $message]) {
            $this->failure = $failure;
            $refused = $this->kernel->handle(Request::create('/templates/aggregates/3/edit', 'POST', [self::FORM => AggregateTemplateSnapshot::posted(self::REVISION) + ['_token' => 'csrf-token']], ['Cacti' => 'fixture'], server: ['HTTP_ORIGIN' => 'http://localhost']));
            self::assertSame($status, $refused->getStatusCode(), $message);
            self::assertStringContainsString($message, (string) $refused->getContent());
        }
    }

    public function testASaveCostsTwoWorkerCalls(): void
    {
        $this->post('/templates/aggregates/3/edit', AggregateTemplateSnapshot::posted(self::REVISION));
        // The read that builds the form and checks the submission, then the save: the query budget of the page.
        self::assertSame([1, 1], [$this->reads, count($this->writes)]);
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, array $fields): Response
    {
        // A null field is left out of the request, as a browser leaves out what it does not submit.
        return $this->kernel->handle(Request::create($uri, 'POST', [self::FORM => array_filter($fields + ['_token' => 'csrf-token'], static fn(mixed $value): bool => $value !== null)], server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
