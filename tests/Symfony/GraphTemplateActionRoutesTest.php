<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Application\Port\GraphTemplateEditorGateway;
use Kadupul\Graphing\Application\Port\GraphTemplateResizeDefaults;
use Kadupul\Graphing\Application\Query\GraphTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphTemplateConflict;
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Delete, Duplicate, Change Settings and the two Syncs on the graph template list: one confirmation, one worker read and one worker write per selection. */
final class GraphTemplateActionRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private int $reads = 0;
    private ?\Throwable $readFailure = null;
    private ?\Throwable $failure = null;
    private ?\Throwable $accessFailure = null;
    private ?\Throwable $defaultsFailure = null;
    /** @var list<array<mixed>> */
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
        $access = $this->createMock(GraphTemplateAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->accessFailure !== null ? throw $this->accessFailure : ($this->denied ? throw new GraphTemplateAccessDenied(false) : $this->actor));
        $container->set(GraphTemplateAccess::class, $access);
        $defaults = $this->createMock(GraphTemplateResizeDefaults::class);
        $defaults->method('read')->willReturnCallback(fn(): array => $this->defaultsFailure !== null ? throw $this->defaultsFailure : ['width' => '700', 'height' => '200', 'image_format' => '3']);
        $container->set(GraphTemplateResizeDefaults::class, $defaults);

        $gateway = $this->createMock(GraphTemplateEditorGateway::class);
        $gateway->method('select')->willReturnCallback(function (int $actor, array $ids): array {
            $this->reads++;
            if ($this->readFailure !== null) {
                throw $this->readFailure;
            }
            if (in_array(404, $ids, true)) {
                throw new GraphTemplateNotFound('One or more selected graph templates no longer exist.');
            }

            return array_map(static fn(int $id): array => ['id' => $id, 'name' => 'Edge <' . $id . '>', 'graphs' => $id % 3, 'revision' => hash('sha256', (string) $id)], $ids);
        });
        $record = function (string $name, array $extra = []): \Closure {
            return function (int $actor, GraphTemplateSelection $selection, mixed ...$arguments) use ($name, $extra): array {
                if ($this->failure !== null) {
                    throw $this->failure;
                }
                $this->writes[] = [$name, $actor, $selection->revisions, ...array_map(static fn(mixed $argument): mixed => $argument instanceof GraphTemplateResize ? $argument->toArray() : $argument, $arguments)];

                return $extra === [] ? [] : array_map(static fn(int $id): array => ['id' => $id, 'name' => 'Edge <' . $id . '>', 'repairs' => $id % 2], $selection->ids());
            };
        };
        $gateway->method('delete')->willReturnCallback(function (int $actor, GraphTemplateSelection $selection) use ($record): void {
            $record('delete')($actor, $selection);
        });
        $gateway->method('duplicate')->willReturnCallback(function (int $actor, GraphTemplateSelection $selection, string $format) use ($record): array {
            $record('duplicate')($actor, $selection, $format);

            return array_map(static fn(int $id): int => $id + 100, $selection->ids());
        });
        $gateway->method('resize')->willReturnCallback(function (int $actor, GraphTemplateSelection $selection, GraphTemplateResize $resize) use ($record): void {
            $record('resize')($actor, $selection, $resize);
        });
        $gateway->method('sync')->willReturnCallback(fn(int $actor, GraphTemplateSelection $selection, bool $quick): array => $record('sync', ['repairs'])($actor, $selection, $quick));
        $container->set(GraphTemplateEditorGateway::class, $gateway);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAnonymousAndUnauthorizedRequestsStopBeforeAnyWorker(): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            foreach (['delete', 'duplicate', 'resize', 'sync', 'quick-sync'] as $operation) {
                self::assertSame($status, $this->get([1, 2], $operation)->getStatusCode(), $operation);
                self::assertSame($status, $this->post([1, 2], ['selection' => '[1,2]', 'revisions' => '{}'], $operation)->getStatusCode(), $operation);
            }
        }
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    public function testASelectionOutsideTheContractIsRefusedBeforeAnyRead(): void
    {
        $cases = [
            'none' => [null, 'Select at least one Graph Template.'],
            'empty list' => [[], 'Select at least one Graph Template.'],
            'over the limit' => [array_map('strval', range(1, 101)), 'Select at most 100 Graph Templates at a time.'],
            'not a list' => [['a' => '1'], 'Invalid Graph Template selection.'],
            'scalar' => ['1', 'Invalid Graph Template selection.'],
            'nested' => [[['1']], 'Invalid Graph Template selection.'],
            'zero' => [['0'], 'Invalid Graph Template selection.'],
            'leading zero' => [['01'], 'Invalid Graph Template selection.'],
            'not a number' => [['x'], 'Invalid Graph Template selection.'],
            'beyond the column' => [['16777216'], 'Invalid Graph Template selection.'],
            'too many digits' => [['12345678901'], 'Invalid Graph Template selection.'],
        ];
        foreach ($cases as $name => [$ids, $message]) {
            $query = $ids === null ? '' : '?' . http_build_query(['ids' => $ids]);
            $response = $this->kernel->handle(Request::create('/templates/graphs/actions/delete' . $query));
            self::assertSame(400, $response->getStatusCode(), $name);
            self::assertSame($message, $response->getContent(), $name);
        }
        self::assertSame(404, $this->kernel->handle(Request::create('/templates/graphs/actions/enable?ids[]=1'))->getStatusCode());
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    public function testARepeatedCheckboxIsOneTemplateAndTheMaximumSelectionIsOneRead(): void
    {
        $ids = array_map('strval', range(1, 100));
        $response = $this->kernel->handle(Request::create('/templates/graphs/actions/duplicate?' . http_build_query(['ids' => [...array_slice($ids, 0, 99), '5']])));
        self::assertSame(200, $response->getStatusCode());
        // The query budget of the page: one worker read for the whole selection, however many rows.
        self::assertSame(99, substr_count((string) $response->getContent(), 'Edge &lt;'));
        self::assertSame(1, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testEveryConfirmationNamesItsTemplatesAndOffersItsFields(): void
    {
        $expected = [
            'delete' => ['Delete Graph Templates', 'Edge &lt;3&gt; (Graphs using it: 0)'],
            'duplicate' => ['Duplicate Graph Templates', 'name="graph_template_action[title_format]"', 'value="&lt;template_title&gt; (1)"', 'Edge &lt;6&gt;</li>'],
            'resize' => ['Change Settings of Graph Templates', 'name="graph_template_action[graph_height]"', 'value="200"', 'value="700"', '<option value="3" selected="selected">SVG</option>', '<option value="1">PNG</option>'],
            'sync' => ['Full Sync Graphs', 'Edge &lt;9&gt; (Graphs using it: 0)'],
            'quick-sync' => ['Quick Sync Graphs', 'Edge &lt;9&gt; (Graphs using it: 0)'],
        ];
        foreach ($expected as $operation => $texts) {
            $response = $this->get([3, 6, 9], $operation);
            self::assertSame(200, $response->getStatusCode(), $operation);
            self::assertTrue($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'));
            $page = (string) $response->getContent();
            foreach ([...$texts, 'name="graph_template_action[selection]"', 'name="graph_template_action[revisions]"', 'name="graph_template_action[_token]"',
                '/templates/graphs/actions/' . $operation . '?ids%5B0%5D=3&amp;ids%5B1%5D=6&amp;ids%5B2%5D=9', 'href="/templates/graphs"'] as $text) {
                self::assertStringContainsString($text, $page, $operation . ': ' . $text);
            }
            self::assertStringNotContainsString('Edge <3>', $page);
            // Template 3 is not in use, so every operation offers Continue.
            self::assertSame(1, substr_count($page, '<button type="submit">Continue</button>'), $operation);
        }
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/graphs/actions/duplicate?ids[]=3', 'HEAD'))->getContent());
        // Only the Change Settings page reads the defaults, and only it carries a size.
        self::assertStringNotContainsString('graph_height', (string) $this->get([3], 'duplicate')->getContent());
    }

    public function testATemplateAGraphUsesIsNotDeletedAndNothingIsWritten(): void
    {
        $page = $this->get([4], 'delete');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('Graph Templates that are in use cannot be Deleted.', (string) $page->getContent());
        self::assertStringNotContainsString('<button type="submit">Continue</button>', (string) $page->getContent());
        $post = $this->post([4], ['selection' => '[4]', 'revisions' => json_encode([4 => hash('sha256', '4')], JSON_FORCE_OBJECT)], 'delete');
        self::assertSame(422, $post->getStatusCode());
        self::assertStringContainsString('cannot be Deleted', (string) $post->getContent());
        self::assertSame([], $this->writes);
        // One template in use refuses the whole selection, however many others are not.
        $mixed = $this->post([3, 4, 6], ['selection' => '[3,4,6]', 'revisions' => json_encode([3 => hash('sha256', '3'), 4 => hash('sha256', '4'), 6 => hash('sha256', '6')], JSON_FORCE_OBJECT)], 'delete');
        self::assertSame(422, $mixed->getStatusCode());
        self::assertSame([], $this->writes);
        // The same selection is accepted by the actions that keep the graphs.
        self::assertSame(303, $this->post([4], ['selection' => '[4]', 'revisions' => json_encode([4 => hash('sha256', '4')], JSON_FORCE_OBJECT)], 'duplicate', ['title_format' => 'Copy of <template_title>'])->getStatusCode());
    }

    public function testDeleteRunsOnceForTheWholeSelectionAndReturnsToTheList(): void
    {
        $revisions = [3 => hash('sha256', '3'), 6 => hash('sha256', '6')];
        $response = $this->post([6, 3], ['selection' => '[3,6]', 'revisions' => json_encode($revisions, JSON_FORCE_OBJECT)], 'delete');
        self::assertSame([303, '/templates/graphs'], [$response->getStatusCode(), $response->headers->get('Location')]);
        self::assertSame([['delete', 42, $revisions]], $this->writes);
        // One read for the confirmation shown before the write: the budget is two worker calls.
        self::assertSame(1, $this->reads);
    }

    public function testDuplicateResizeAndSyncPassTheirOwnValuesToTheWorker(): void
    {
        $revisions = [3 => hash('sha256', '3'), 5 => hash('sha256', '5')];
        $base = ['selection' => '[3,5]', 'revisions' => json_encode($revisions, JSON_FORCE_OBJECT)];
        $duplicate = $this->post([3, 5], $base, 'duplicate', ['title_format' => 'Copy of <template_title>']);
        self::assertSame([303, '/templates/graphs'], [$duplicate->getStatusCode(), $duplicate->headers->get('Location')]);
        $resize = $this->post([3, 5], $base, 'resize', ['graph_height' => ' 250 ', 'graph_width' => '800', 'image_format_id' => '1']);
        self::assertSame(303, $resize->getStatusCode());
        $full = $this->post([3, 5], $base, 'sync');
        $quick = $this->post([3, 5], $base, 'quick-sync');
        // A sync answers with a redirect, so a refresh repeats the page that shows its outcome and not the sync.
        self::assertSame([303, '/templates/graphs/actions/sync-result?mode=full&repairs%5B3%5D=1&repairs%5B5%5D=1'], [$full->getStatusCode(), $full->headers->get('Location')]);
        self::assertSame([303, '/templates/graphs/actions/sync-result?mode=quick&repairs%5B3%5D=1&repairs%5B5%5D=1'], [$quick->getStatusCode(), $quick->headers->get('Location')]);
        self::assertSame([
            ['duplicate', 42, $revisions, 'Copy of <template_title>'],
            ['resize', 42, $revisions, ['width' => 800, 'height' => 250, 'image_format' => 1]],
            ['sync', 42, $revisions, false],
            ['sync', 42, $revisions, true],
        ], $this->writes);
    }

    public function testTheSyncOutcomeIsShownOnceByAPageARefreshCanRepeat(): void
    {
        $page = $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=quick&repairs[3]=2&repairs[5]=0'));
        self::assertSame(200, $page->getStatusCode());
        self::assertTrue($page->headers->hasCacheControlDirective('no-store'));
        $html = (string) $page->getContent();
        self::assertSame(1, substr_count($html, 'The graphs were synchronized.'));
        // Repairs are a warning with their total; a sync that repaired nothing says so instead.
        self::assertStringContainsString('<p role="alert">Graphs that did not match their Graph Template were repaired (2). Review them.</p>', $html);
        self::assertStringNotContainsString('No repairs were needed.', $html);
        $clean = (string) $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[6]=0'))->getContent();
        self::assertStringContainsString('No repairs were needed.', $clean);
        self::assertStringNotContainsString('role="alert"', $clean);
        // Nothing but the worker's names and the validated counts is drawn: a name, a label or markup in the URL is not.
        $forged = (string) $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1&name=Forged&title=%3Cb%3Ex%3C/b%3E'))->getContent();
        self::assertStringNotContainsString('Forged', $forged);
        self::assertStringNotContainsString('<b>x</b>', $forged);
        foreach (['<h1>Quick Sync Graphs</h1>', 'Edge &lt;3&gt; (Repairs made: 2)', 'Edge &lt;5&gt; (Repairs made: 0)', 'href="/templates/graphs"'] as $text) {
            self::assertStringContainsString($text, $html, $text);
        }
        self::assertStringContainsString('<h1>Full Sync Graphs</h1>', (string) $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1'))->getContent());
        // Reading the page changes nothing: it is the one worker read for the names and no write.
        self::assertSame([4, []], [$this->reads, $this->writes]);
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1', 'HEAD'))->getContent());
        // The redirect target of a POST can only be the page; it never accepts a write.
        self::assertSame(405, $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1', 'POST'))->getStatusCode());
    }

    public function testTheSyncResultPageRefusesAMalformedOutcomeAndEveryUnauthorizedRequest(): void
    {
        foreach (['' => 'no outcome', '?mode=full' => 'no repairs', '?mode=full&repairs=3' => 'scalar', '?mode=other&repairs[3]=1' => 'unknown mode', '?mode[]=full&repairs[3]=1' => 'mode array',
            '?mode=full&repairs[3]=-1' => 'negative', '?mode=full&repairs[3]=1.5' => 'decimal', '?mode=full&repairs[3]=01' => 'leading zero', '?mode=full&repairs[3]=1234567890' => 'too many digits',
            '?mode=full&repairs[3][]=1' => 'nested', '?mode=full&repairs[0]=1' => 'zero id', '?mode=full&repairs[x]=1' => 'text id', '?mode=full&repairs[16777216]=1' => 'id beyond the column',
            '?mode=full&' . http_build_query(['repairs' => array_fill_keys(range(1, 101), '0')]) => 'more templates than a selection allows'] as $query => $name) {
            self::assertSame(400, $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result' . $query))->getStatusCode(), $name);
        }
        self::assertSame(404, $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[404]=1'))->getStatusCode());
        $this->readFailure = new \RuntimeException('secret host');
        self::assertSame(503, $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1'))->getStatusCode());
        $this->readFailure = null;
        $this->accessFailure = new \RuntimeException('database down');
        self::assertSame(503, $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1'))->getStatusCode());
        $this->accessFailure = null;
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            self::assertSame($status, $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1'))->getStatusCode());
        }
        self::assertSame([], $this->writes);
    }

    public function testAValueTheColumnCannotHoldIsRefusedOnItsFieldBeforeTheWorker(): void
    {
        $base = ['selection' => '[3]', 'revisions' => json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT)];
        $cases = [
            'height zero' => [['graph_height' => '0', 'graph_width' => '700', 'image_format_id' => '3'], 'graph_height'],
            'width beyond the column' => [['graph_height' => '200', 'graph_width' => '8388608', 'image_format_id' => '3'], 'graph_width'],
            'width with a decimal' => [['graph_height' => '200', 'graph_width' => '7.5', 'image_format_id' => '3'], 'graph_width'],
            'height with an exponent' => [['graph_height' => '1e3', 'graph_width' => '700', 'image_format_id' => '3'], 'graph_height'],
            'height empty' => [['graph_height' => '', 'graph_width' => '700', 'image_format_id' => '3'], 'graph_height'],
        ];
        foreach ($cases as $name => [$fields, $field]) {
            $response = $this->post([3], $base, 'resize', $fields);
            self::assertSame(422, $response->getStatusCode(), $name);
            self::assertStringContainsString('Enter a whole number from 1 to 8388607.', (string) $response->getContent(), $name);
            self::assertStringContainsString('graph_template_action[' . $field . ']', (string) $response->getContent(), $name);
        }
        // An image format the form did not offer is refused by the form itself.
        self::assertSame(422, $this->post([3], $base, 'resize', ['graph_height' => '200', 'graph_width' => '700', 'image_format_id' => '2'])->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testAMalformedOrForeignSubmissionWritesNothing(): void
    {
        $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
        $cases = [
            'selection of another list' => ['selection' => '[3,4]', 'revisions' => $revisions],
            'selection not JSON' => ['selection' => 'x', 'revisions' => $revisions],
            'revisions for other ids' => ['selection' => '[3]', 'revisions' => json_encode([4 => hash('sha256', '4')], JSON_FORCE_OBJECT)],
            'revisions not JSON' => ['selection' => '[3]', 'revisions' => 'x'],
            'revisions not hashes' => ['selection' => '[3]', 'revisions' => json_encode([3 => 'stale'], JSON_FORCE_OBJECT)],
            'nested revisions' => ['selection' => '[3]', 'revisions' => json_encode([3 => [1]], JSON_FORCE_OBJECT)],
            'revision not text' => ['selection' => '[3]', 'revisions' => '{"3":7}'],
            'extra field' => ['selection' => '[3]', 'revisions' => $revisions, 'extra' => '1'],
            'no token' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => null],
            'wrong token' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => 'forged'],
        ];
        foreach (['delete', 'duplicate', 'resize', 'sync', 'quick-sync'] as $operation) {
            foreach ($cases as $name => $fields) {
                self::assertSame(422, $this->post([3], $fields, $operation)->getStatusCode(), $operation . ' ' . $name);
            }
        }
        // A resize also carries its own fields, so a forged token or selection is refused with them present.
        self::assertSame(422, $this->post([3], ['selection' => '[4]', 'revisions' => $revisions], 'resize', ['graph_height' => '200', 'graph_width' => '700', 'image_format_id' => '3'])->getStatusCode());
        // A field of another operation is an extra field of this one.
        self::assertSame(422, $this->post([3], ['selection' => '[3]', 'revisions' => $revisions], 'sync', ['title_format' => 'x'])->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testRefusalsAreMappedToTheirStatus(): void
    {
        $fields = ['selection' => '[3]', 'revisions' => json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT)];
        $cases = [
            'stale' => [new GraphTemplateConflict(), 409, 'The selected Graph Templates changed since you opened this page. Reload before retrying.'],
            'gone' => [new GraphTemplateNotFound('x'), 404, 'One or more selected Graph Templates no longer exist.'],
            'denied at write time' => [new GraphTemplateAccessDenied(false), 403, 'Access denied.'],
            'unauthenticated at write time' => [new GraphTemplateAccessDenied(true), 401, 'Access denied.'],
            'unknown selection' => [new \InvalidArgumentException('x'), 422, 'Invalid Graph Template selection.'],
            'format makes no valid name' => [new GraphTemplateRejected('Each new name may have at most %count% characters.', ['%count%' => '255'], 'title_format'), 422, 'Each new name may have at most 255 characters.'],
            'unnamed field' => [new GraphTemplateRejected('Invalid command.'), 422, 'Invalid command.'],
        ];
        foreach ($cases as $name => [$failure, $status, $message]) {
            $this->failure = $failure;
            $response = $this->post([3], $fields, 'duplicate', ['title_format' => 'x']);
            self::assertSame($status, $response->getStatusCode(), $name);
            self::assertStringContainsString($message, (string) $response->getContent(), $name);
        }
        $messages = ['delete' => 'Delete outcome is uncertain', 'duplicate' => 'Duplicate outcome is uncertain', 'resize' => 'Change Settings outcome is uncertain', 'sync' => 'Sync outcome is uncertain', 'quick-sync' => 'Sync outcome is uncertain'];
        $this->failure = new \RuntimeException('SQLSTATE[HY000] secret host');
        foreach ($messages as $operation => $message) {
            // Template 6 is not in use, so a delete reaches the worker.
            $uncertain = $this->post([6], ['selection' => '[6]', 'revisions' => json_encode([6 => hash('sha256', '6')], JSON_FORCE_OBJECT)], $operation, match ($operation) {
                'duplicate' => ['title_format' => 'x'],
                'resize' => ['graph_height' => '200', 'graph_width' => '700', 'image_format_id' => '3'],
                default => [],
            });
            self::assertSame(502, $uncertain->getStatusCode(), $operation);
            self::assertStringContainsString($message, (string) $uncertain->getContent(), $operation);
            self::assertStringNotContainsString('secret', (string) $uncertain->getContent(), $operation);
        }
        self::assertSame([], $this->writes);
    }

    public function testAnUnreachableMainDatabaseIsAControlledServiceUnavailable(): void
    {
        $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
        $response = $this->get([3]);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('30', $response->headers->get('Retry-After'));
        self::assertStringNotContainsString('secret', (string) $response->getContent());
        $post = ['selection' => '[3]', 'revisions' => '{}'];
        self::assertSame(503, $this->post([3], $post)->getStatusCode());
        // The confirmation read runs before the write, so the same refusals answer a POST, and nothing is written.
        $this->readFailure = new GraphTemplateAccessDenied(false);
        self::assertSame(403, $this->get([3])->getStatusCode());
        self::assertSame(403, $this->post([3], $post)->getStatusCode());
        $this->readFailure = new \InvalidArgumentException('Invalid command.');
        self::assertSame(400, $this->get([3])->getStatusCode());
        self::assertSame(400, $this->post([3], $post)->getStatusCode());
        $this->readFailure = null;
        self::assertSame(404, $this->get([404])->getStatusCode());
        self::assertSame(404, $this->post([404], ['selection' => '[404]', 'revisions' => '{}'])->getStatusCode());
        $this->accessFailure = new \RuntimeException('database down');
        self::assertSame(503, $this->get([3])->getStatusCode());
        $this->accessFailure = null;
        // Settings that cannot be read stop only the page that needs them.
        $this->defaultsFailure = new \RuntimeException('settings unreadable');
        self::assertSame(503, $this->get([3], 'resize')->getStatusCode());
        self::assertSame(200, $this->get([3], 'sync')->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testRedirectsStayBelowTheInstallationDirectory(): void
    {
        $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
        $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php'];
        $request = Request::create('/cacti/app.php/templates/graphs/actions/duplicate?ids[]=3', 'POST', ['graph_template_action' => ['selection' => '[3]', 'revisions' => $revisions, 'title_format' => 'x', '_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost'] + $server);
        $response = $this->kernel->handle($request);

        self::assertSame([303, '/cacti/app.php/templates/graphs'], [$response->getStatusCode(), $response->headers->get('Location')]);
        $sync = $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/actions/sync?ids[]=3', 'POST', ['graph_template_action' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost'] + $server));
        self::assertSame('/cacti/app.php/templates/graphs/actions/sync-result?mode=full&repairs%5B3%5D=1', $sync->headers->get('Location'));
        $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/actions/delete?ids[]=3', server: $server))->getContent();
        self::assertStringContainsString('action="/cacti/app.php/templates/graphs/actions/delete?ids%5B0%5D=3"', $page);
        self::assertStringContainsString('href="/cacti/app.php/templates/graphs"', $page);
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
        $request = Request::create('/templates/graphs/actions/resize?ids[]=5', cookies: ['Cacti' => 'fixture']);
        $page = (string) $this->kernel->handle($request)->getContent();
        self::assertSame('fr', $request->getLocale());
        self::assertStringContainsString('<html lang="fr">', $page);
        foreach (['Modifier les paramètres de modèles de graphique', 'Graphiques qui l’utilisent : 2', 'Hauteur du graphique', 'Largeur du graphique', 'Format d’image', 'Annuler', 'Continuer'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        $denied = $this->kernel->handle(Request::create('/templates/graphs/actions/delete', cookies: ['Cacti' => 'fixture']));
        self::assertSame('Sélectionnez au moins un modèle de graphique.', $denied->getContent());
    }

    /** @param list<int> $ids */
    private function get(array $ids, string $operation = 'delete'): Response
    {
        return $this->kernel->handle(Request::create('/templates/graphs/actions/' . $operation . '?' . http_build_query(['ids' => array_map('strval', $ids)])));
    }

    /**
     * @param list<int> $ids
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $more the fields only an operation has
     */
    private function post(array $ids, array $fields, string $operation = 'delete', array $more = []): Response
    {
        $fields += $more + ['_token' => 'csrf-token'];

        return $this->kernel->handle(Request::create('/templates/graphs/actions/' . $operation . '?' . http_build_query(['ids' => array_map('strval', $ids)]), 'POST', ['graph_template_action' => array_filter($fields, static fn($value): bool => $value !== null)], server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
