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
use Kadupul\Graphing\Domain\GraphTemplateNotFound;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Moving and removing the items of a graph template through the real kernel, with the gateway replaced by a
 * recording double whose answers have the worker's shape. Every refusal is proved to stop before a write.
 */
final class GraphTemplateItemRoutesTest extends TestCase
{
    private const string REVISION = GraphTemplateSnapshot::ITEMS_REVISION;

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private ?\Throwable $accessFailure = null;
    private ?\Throwable $readFailure = null;
    private ?\Throwable $failure = null;
    private int $reads = 0;
    private string $urlPath = '/';
    /** @var list<array{string, int, int, int, string}> */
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

        $gateway = $this->createMock(GraphTemplateEditorGateway::class);
        $gateway->method('find')->willReturnCallback(function (int $actor, int $id): array {
            ++$this->reads;
            if ($this->readFailure !== null) {
                throw $this->readFailure;
            }
            if ($id !== 3) {
                throw new GraphTemplateNotFound('Graph Template not found.');
            }

            return GraphTemplateSnapshot::find($id, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        });
        foreach (['moveItemUp', 'moveItemDown', 'removeItem'] as $name) {
            $gateway->method($name)->willReturnCallback(function (int $actor, int $template, int $item, string $revision) use ($name): void {
                if ($this->failure !== null) {
                    throw $this->failure;
                }
                $this->writes[] = [$name, $actor, $template, $item, $revision];
            });
        }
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
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            self::assertSame($status, $this->move(['moveUp' => '11'])->getStatusCode());
            self::assertSame($status, $this->get('/templates/graphs/3/items/11/remove')->getStatusCode());
            self::assertSame($status, $this->remove(11)->getStatusCode());
        }
        // A grant that cannot be read at all is the caller's to retry.
        $this->actor = new Actor(42, 'operator');
        $this->denied = false;
        $this->accessFailure = new \RuntimeException('database down');
        self::assertSame(503, $this->move(['moveUp' => '11'])->getStatusCode());
        self::assertSame(503, $this->get('/templates/graphs/3/items/11/remove')->getStatusCode());
        self::assertSame(503, $this->remove(11)->getStatusCode());
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    public function testAMoveSendsTheItemAndTheRevisionTheEditorShowed(): void
    {
        $up = $this->move(['moveUp' => '12']);
        self::assertSame([303, '/templates/graphs/3/edit?item=moved'], [$up->getStatusCode(), $up->headers->get('Location')]);
        self::assertTrue($up->headers->hasCacheControlDirective('no-store'));
        $down = $this->move(['moveDown' => '11']);
        self::assertSame([303, '/templates/graphs/3/edit?item=moved'], [$down->getStatusCode(), $down->headers->get('Location')]);
        self::assertSame([['moveItemUp', 42, 3, 12, self::REVISION], ['moveItemDown', 42, 3, 11, self::REVISION]], $this->writes);
        // The worker is not read to move: the editor's own revision is what it checks.
        self::assertSame(0, $this->reads);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function foreignMoves(): iterable
    {
        yield 'no button' => [[]];
        yield 'both buttons' => [['moveUp' => '11', 'moveDown' => '12']];
        yield 'item zero' => [['moveUp' => '0']];
        yield 'item with a leading zero' => [['moveUp' => '011']];
        yield 'item not a number' => [['moveDown' => '1e1']];
        yield 'item with a sign' => [['moveDown' => '+11']];
        yield 'item beyond the column' => [['moveUp' => '4294967296']];
        yield 'item far beyond the column' => [['moveUp' => '99999999999']];
        yield 'item as a list' => [['moveUp' => ['11']]];
        yield 'revision missing' => [['moveUp' => '11', 'revision' => null]];
        yield 'revision of another shape' => [['moveUp' => '11', 'revision' => 'stale']];
        yield 'revision in capitals' => [['moveUp' => '11', 'revision' => strtoupper(self::REVISION)]];
        yield 'extra field' => [['moveUp' => '11', 'extra' => '1']];
        yield 'no token' => [['moveUp' => '11', '_token' => null]];
        yield 'wrong token' => [['moveUp' => '11', '_token' => 'forged']];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('foreignMoves')]
    public function testAMalformedOrForeignMoveWritesNothing(array $fields): void
    {
        $response = $this->move($fields);
        self::assertContains($response->getStatusCode(), [400, 422], (string) $response->getContent());
        self::assertSame([], $this->writes);
        self::assertSame(0, $this->reads);
    }

    public function testAMoveOnlyAnswersAPostOfAnIdTheColumnCanHold(): void
    {
        self::assertSame(405, $this->get('/templates/graphs/3/items/move')->getStatusCode());
        self::assertSame(405, $this->kernel->handle(Request::create('/templates/graphs/3/items/move', 'PUT'))->getStatusCode());
        foreach (['/templates/graphs/0/items/move', '/templates/graphs/03/items/move', '/templates/graphs/x/items/move', '/templates/graphs/12345678901/items/move'] as $malformed) {
            self::assertSame(404, $this->post($malformed, ['moveUp' => '11'])->getStatusCode(), $malformed);
        }
        // A template id beyond its column is a 404 before the form is read.
        self::assertSame(404, $this->post('/templates/graphs/16777216/items/move', ['moveUp' => '11'])->getStatusCode());
        self::assertSame(404, $this->post('/templates/graphs/9999999999/items/move', ['moveUp' => '11'])->getStatusCode());
        self::assertSame([], $this->writes);
    }

    /** @return iterable<string, array{\Throwable, int, string}> */
    public static function refusals(): iterable
    {
        yield 'item gone' => [new GraphTemplateNotFound('x'), 404, 'Graph Template item not found.'];
        yield 'stale items' => [new GraphTemplateConflict(), 409, 'The items of the Graph Template changed since you opened this page. Reload before retrying.'];
        yield 'refused by the worker' => [new GraphTemplateRejected('Invalid command.'), 422, 'Invalid command.'];
        yield 'grant withdrawn' => [new GraphTemplateAccessDenied(false), 403, 'Access denied.'];
        yield 'session lost' => [new GraphTemplateAccessDenied(true), 401, 'Access denied.'];
    }

    #[DataProvider('refusals')]
    public function testARefusedMoveIsMappedToItsStatus(\Throwable $failure, int $status, string $message): void
    {
        $this->failure = $failure;
        foreach (['moveUp', 'moveDown'] as $button) {
            $response = $this->move([$button => '11']);
            self::assertSame([$status, $message], [$response->getStatusCode(), (string) $response->getContent()], $button);
        }
    }

    public function testAMoveWhoseOutcomeIsUnknownIsNotReportedAsDone(): void
    {
        $this->failure = new \RuntimeException('worker died');
        $response = $this->move(['moveUp' => '11']);
        self::assertSame([502, 'Move outcome is uncertain. Reload before retrying.'], [$response->getStatusCode(), (string) $response->getContent()]);
        self::assertNull($response->headers->get('Location'));
    }

    public function testTheRemovalIsConfirmedBeforeItIsMade(): void
    {
        $response = $this->get('/templates/graphs/3/items/11/remove');
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $page = (string) $response->getContent();
        foreach (['Remove Graph Item', 'Graph Template: Edge &lt;i&gt;', 'Item # 1', 'AREA', 'Traffic &lt;b&gt; (traffic_in)', 'action="/templates/graphs/3/items/11/remove"',
            'name="graph_template_item_remove[revision]" value="' . self::REVISION . '"', 'name="graph_template_item_remove[_token]"', 'href="/templates/graphs/3/edit"', 'Continue'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        self::assertStringNotContainsString('Edge <i>', $page);
        self::assertStringContainsString('Item # 2', (string) $this->get('/templates/graphs/3/items/12/remove')->getContent());
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/graphs/3/items/11/remove', 'HEAD'))->getContent());
        // Showing the page writes nothing, and reads once.
        self::assertSame([[], 3], [$this->writes, $this->reads]);
    }

    public function testARemovalSendsTheItemAndTheRevisionTheConfirmationShowed(): void
    {
        $response = $this->remove(12);
        self::assertSame([303, '/templates/graphs/3/edit?item=removed'], [$response->getStatusCode(), $response->headers->get('Location')]);
        self::assertSame([['removeItem', 42, 3, 12, self::REVISION]], $this->writes);
    }

    public function testAnItemOrTemplateThatIsNotThereIsAnswered404BeforeAnyWrite(): void
    {
        // Item 99 is not one of template 3; template 9 does not exist.
        foreach (['/templates/graphs/3/items/99/remove', '/templates/graphs/9/items/11/remove'] as $path) {
            self::assertSame(404, $this->get($path)->getStatusCode(), $path);
            self::assertSame(404, $this->post($path, ['revision' => self::REVISION], 'graph_template_item_remove')->getStatusCode(), $path);
        }
        // An id beyond its column never reaches the worker, and a route that is not a decimal id is not this page.
        $reads = $this->reads;
        foreach (['/templates/graphs/16777216/items/11/remove', '/templates/graphs/3/items/4294967296/remove'] as $beyond) {
            self::assertSame(404, $this->get($beyond)->getStatusCode(), $beyond);
            self::assertSame(404, $this->post($beyond, ['revision' => self::REVISION], 'graph_template_item_remove')->getStatusCode(), $beyond);
        }
        self::assertSame($reads, $this->reads);
        foreach (['/templates/graphs/3/items/0/remove', '/templates/graphs/3/items/011/remove', '/templates/graphs/3/items/x/remove', '/templates/graphs/3/items/12345678901/remove'] as $malformed) {
            self::assertSame(404, $this->get($malformed)->getStatusCode(), $malformed);
        }
        self::assertSame([], $this->writes);
    }

    public function testAnUnreadableTemplateIsTheCallersToRetry(): void
    {
        $this->readFailure = new \RuntimeException('database down');
        $response = $this->get('/templates/graphs/3/items/11/remove');
        self::assertSame([503, '30'], [$response->getStatusCode(), $response->headers->get('Retry-After')]);
        self::assertSame(503, $this->remove(11)->getStatusCode());
        $this->readFailure = new GraphTemplateAccessDenied(false);
        self::assertSame(403, $this->get('/templates/graphs/3/items/11/remove')->getStatusCode());
        self::assertSame([], $this->writes);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function foreignRemovals(): iterable
    {
        yield 'revision missing' => [['revision' => null]];
        yield 'revision of another shape' => [['revision' => 'stale']];
        yield 'revision in capitals' => [['revision' => strtoupper(self::REVISION)]];
        yield 'extra field' => [['extra' => '1']];
        yield 'no token' => [['_token' => null]];
        yield 'wrong token' => [['_token' => 'forged']];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('foreignRemovals')]
    public function testAMalformedOrForeignRemovalWritesNothing(array $fields): void
    {
        $response = $this->remove(11, $fields);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $this->writes);
    }

    public function testARefusedRemovalShowsItsReasonOnTheConfirmation(): void
    {
        $cases = [
            [new GraphTemplateConflict(), 409, 'The items of the Graph Template changed since you opened this page. Reload before retrying.'],
            [new GraphTemplateRejected('Invalid command.'), 422, 'Invalid command.'],
            [new \RuntimeException('worker died'), 502, 'Remove outcome is uncertain. Reload before retrying.'],
        ];
        foreach ($cases as [$failure, $status, $message]) {
            $this->failure = $failure;
            $response = $this->remove(11);
            self::assertSame($status, $response->getStatusCode(), $message);
            self::assertStringContainsString($message, (string) $response->getContent());
            self::assertNull($response->headers->get('Location'));
        }
        foreach ([[new GraphTemplateNotFound('x'), 404], [new GraphTemplateAccessDenied(false), 403], [new GraphTemplateAccessDenied(true), 401]] as [$failure, $status]) {
            $this->failure = $failure;
            self::assertSame($status, $this->remove(11)->getStatusCode());
        }
    }

    public function testRedirectsAndFormsStayBelowTheInstallationDirectory(): void
    {
        $this->urlPath = '/cacti/';
        $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php', 'HTTP_ORIGIN' => 'http://localhost'];
        $moved = $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/3/items/move', 'POST', ['graph_template_item_move' => ['revision' => self::REVISION, 'moveDown' => '11', '_token' => 'csrf-token']], server: $server));
        self::assertSame([303, '/cacti/app.php/templates/graphs/3/edit?item=moved'], [$moved->getStatusCode(), $moved->headers->get('Location')]);
        $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/3/items/11/remove', server: $server))->getContent();
        foreach (['action="/cacti/app.php/templates/graphs/3/items/11/remove"', 'href="/cacti/app.php/templates/graphs/3/edit"'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        $removed = $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/3/items/11/remove', 'POST', ['graph_template_item_remove' => ['revision' => self::REVISION, '_token' => 'csrf-token']], server: $server));
        self::assertSame('/cacti/app.php/templates/graphs/3/edit?item=removed', $removed->headers->get('Location'));
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function move(array $fields): Response
    {
        return $this->post('/templates/graphs/3/items/move', $fields);
    }

    /** @param array<string, mixed> $fields */
    private function remove(int $item, array $fields = []): Response
    {
        return $this->post('/templates/graphs/3/items/' . $item . '/remove', $fields, 'graph_template_item_remove');
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, array $fields, string $form = 'graph_template_item_move'): Response
    {
        // A null field is left out of the request, as a browser leaves out what it does not submit.
        $fields += ['revision' => self::REVISION, '_token' => 'csrf-token'];

        return $this->kernel->handle(Request::create($uri, 'POST', [$form => array_filter($fields, static fn(mixed $value): bool => $value !== null)], server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
