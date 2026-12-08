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
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Delete on the aggregate template list: one confirmation, one worker read and one worker write per selection. */
final class AggregateTemplateActionRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private int $reads = 0;
    private ?\Throwable $readFailure = null;
    private ?\Throwable $failure = null;
    private ?\Throwable $accessFailure = null;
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
        $access = $this->createMock(AggregateTemplateEditorAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->accessFailure !== null ? throw $this->accessFailure : ($this->denied ? throw new AggregateTemplateAccessDenied(false) : $this->actor));
        $container->set(AggregateTemplateEditorAccess::class, $access);

        $gateway = $this->createMock(AggregateTemplateEditorGateway::class);
        $gateway->method('select')->willReturnCallback(function (int $actor, array $ids): array {
            $this->reads++;
            if ($this->readFailure !== null) {
                throw $this->readFailure;
            }
            if (in_array(404, $ids, true)) {
                throw new AggregateTemplateNotFound('One or more selected aggregate templates no longer exist.');
            }

            return array_map(static fn(int $id): array => ['id' => $id, 'name' => 'Edge <' . $id . '>', 'graphs' => $id % 3, 'revision' => hash('sha256', (string) $id)], $ids);
        });
        $gateway->method('delete')->willReturnCallback(function (int $actor, AggregateTemplateSelection $selection): void {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->writes[] = ['delete', $actor, $selection->revisions];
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

    public function testAnonymousAndUnauthorizedRequestsStopBeforeAnyWorker(): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            self::assertSame($status, $this->get([1, 2])->getStatusCode());
            self::assertSame($status, $this->post([1, 2], ['selection' => '[1,2]', 'revisions' => '{}'])->getStatusCode());
        }
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    public function testASelectionOutsideTheContractIsRefusedBeforeAnyRead(): void
    {
        $cases = [
            'none' => [null, 'Select at least one Aggregate Template.'],
            'empty list' => [[], 'Select at least one Aggregate Template.'],
            'over the limit' => [array_map('strval', range(1, 101)), 'Select at most 100 Aggregate Templates at a time.'],
            'not a list' => [['a' => '1'], 'Invalid Aggregate Template selection.'],
            'scalar' => ['1', 'Invalid Aggregate Template selection.'],
            'nested' => [[['1']], 'Invalid Aggregate Template selection.'],
            'zero' => [['0'], 'Invalid Aggregate Template selection.'],
            'leading zero' => [['01'], 'Invalid Aggregate Template selection.'],
            'not a number' => [['x'], 'Invalid Aggregate Template selection.'],
            'beyond the column' => [['4294967296'], 'Invalid Aggregate Template selection.'],
            'too many digits' => [['12345678901'], 'Invalid Aggregate Template selection.'],
        ];
        foreach ($cases as $name => [$ids, $message]) {
            $query = $ids === null ? '' : '?' . http_build_query(['ids' => $ids]);
            $response = $this->kernel->handle(Request::create('/templates/aggregates/actions/delete' . $query));
            self::assertSame(400, $response->getStatusCode(), $name);
            self::assertSame($message, $response->getContent(), $name);
        }
        // Only delete is an operation of this page.
        self::assertSame(404, $this->kernel->handle(Request::create('/templates/aggregates/actions/duplicate?ids[]=1'))->getStatusCode());
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    public function testARepeatedCheckboxIsOneTemplateAndTheMaximumSelectionIsOneRead(): void
    {
        $ids = array_map('strval', range(1, 100));
        $response = $this->kernel->handle(Request::create('/templates/aggregates/actions/delete?' . http_build_query(['ids' => [...array_slice($ids, 0, 99), '5']])));
        self::assertSame(200, $response->getStatusCode());
        // The query budget of the page: one worker read for the whole selection, however many rows.
        self::assertSame(99, substr_count((string) $response->getContent(), 'Edge &lt;'));
        self::assertSame(1, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testTheConfirmationNamesEachTemplateWithTheGraphsItWouldDetach(): void
    {
        $response = $this->get([3, 4, 5]);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'));
        $page = (string) $response->getContent();
        foreach (['Delete Aggregate Templates', 'Edge &lt;3&gt; (Aggregate graphs using it: 0)', 'Edge &lt;4&gt; (Aggregate graphs using it: 1)', 'Edge &lt;5&gt; (Aggregate graphs using it: 2)',
            'The aggregate graphs that use them are kept and no longer follow a template.',
            'name="aggregate_template_action[selection]"', 'name="aggregate_template_action[revisions]"', 'name="aggregate_template_action[_token]"', '<button type="submit">Continue</button>',
            '/templates/aggregates/actions/delete?ids%5B0%5D=3&amp;ids%5B1%5D=4&amp;ids%5B2%5D=5', 'href="/templates/aggregates"'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        self::assertStringNotContainsString('Edge <3>', $page);
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/aggregates/actions/delete?ids[]=3', 'HEAD'))->getContent());
    }

    public function testDeleteRunsOnceForTheWholeSelectionAndReturnsToTheList(): void
    {
        $revisions = [3 => hash('sha256', '3'), 5 => hash('sha256', '5')];
        $response = $this->post([5, 3], ['selection' => '[3,5]', 'revisions' => json_encode($revisions, JSON_FORCE_OBJECT)]);
        self::assertSame([303, '/templates/aggregates'], [$response->getStatusCode(), $response->headers->get('Location')]);
        self::assertSame([['delete', 42, $revisions]], $this->writes);
        // One read for the confirmation shown before the write: the budget is two worker calls.
        self::assertSame(1, $this->reads);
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
        foreach ($cases as $name => $fields) {
            self::assertSame(422, $this->post([3], $fields)->getStatusCode(), $name);
        }
        self::assertSame([], $this->writes);
    }

    public function testRefusalsAreMappedToTheirStatus(): void
    {
        $fields = ['selection' => '[3]', 'revisions' => json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT)];
        $cases = [
            'stale' => [new AggregateTemplateConflict(), 409, 'The selected Aggregate Templates changed since you opened this page. Reload before retrying.'],
            'gone' => [new AggregateTemplateNotFound('x'), 404, 'One or more selected Aggregate Templates no longer exist.'],
            'denied at write time' => [new AggregateTemplateAccessDenied(false), 403, 'Access denied.'],
            'unauthenticated at write time' => [new AggregateTemplateAccessDenied(true), 401, 'Access denied.'],
            'unknown selection' => [new \InvalidArgumentException('x'), 422, 'Invalid Aggregate Template selection.'],
        ];
        foreach ($cases as $name => [$failure, $status, $message]) {
            $this->failure = $failure;
            $response = $this->post([3], $fields);
            self::assertSame($status, $response->getStatusCode(), $name);
            self::assertStringContainsString($message, (string) $response->getContent(), $name);
        }
        $this->failure = new \RuntimeException('SQLSTATE[HY000] secret host');
        $uncertain = $this->post([3], $fields);
        self::assertSame(502, $uncertain->getStatusCode());
        self::assertStringContainsString('Delete outcome is uncertain', (string) $uncertain->getContent());
        self::assertStringNotContainsString('secret', (string) $uncertain->getContent());
        self::assertSame([], $this->writes);
    }

    public function testAnUnreachableMainDatabaseIsAControlledServiceUnavailable(): void
    {
        $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
        $response = $this->get([3]);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('30', $response->headers->get('Retry-After'));
        self::assertStringNotContainsString('secret', (string) $response->getContent());
        self::assertSame(503, $this->post([3], ['selection' => '[3]', 'revisions' => '{}'])->getStatusCode());
        // The confirmation read runs before the write, so the same refusals answer a POST, and nothing is written.
        $post = ['selection' => '[3]', 'revisions' => '{}'];
        $this->readFailure = new AggregateTemplateAccessDenied(false);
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
        self::assertSame([], $this->writes);
    }

    public function testRedirectsStayBelowTheInstallationDirectory(): void
    {
        $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
        $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php'];
        $request = Request::create('/cacti/app.php/templates/aggregates/actions/delete?ids[]=3', 'POST', ['aggregate_template_action' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost'] + $server);
        $response = $this->kernel->handle($request);

        self::assertSame([303, '/cacti/app.php/templates/aggregates'], [$response->getStatusCode(), $response->headers->get('Location')]);
        $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/aggregates/actions/delete?ids[]=3', server: $server))->getContent();
        self::assertStringContainsString('action="/cacti/app.php/templates/aggregates/actions/delete?ids%5B0%5D=3"', $page);
        self::assertStringContainsString('href="/cacti/app.php/templates/aggregates"', $page);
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
        $request = Request::create('/templates/aggregates/actions/delete?ids[]=5', cookies: ['Cacti' => 'fixture']);
        $page = (string) $this->kernel->handle($request)->getContent();
        self::assertSame('fr', $request->getLocale());
        self::assertStringContainsString('<html lang="fr">', $page);
        foreach (['Supprimer des modèles d’agrégat', 'Graphiques agrégés qui l’utilisent : 2', 'ne suivent plus aucun modèle', 'Annuler'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        $denied = $this->kernel->handle(Request::create('/templates/aggregates/actions/delete', cookies: ['Cacti' => 'fixture']));
        self::assertSame('Sélectionnez au moins un modèle d’agrégat.', $denied->getContent());
    }

    /** @param list<int> $ids */
    private function get(array $ids): Response
    {
        return $this->kernel->handle(Request::create('/templates/aggregates/actions/delete?' . http_build_query(['ids' => array_map('strval', $ids)])));
    }

    /**
     * @param list<int> $ids
     * @param array<string, mixed> $fields
     */
    private function post(array $ids, array $fields): Response
    {
        $fields += ['_token' => 'csrf-token'];

        return $this->kernel->handle(Request::create('/templates/aggregates/actions/delete?' . http_build_query(['ids' => array_map('strval', $ids)]), 'POST', ['aggregate_template_action' => array_filter($fields, static fn($value): bool => $value !== null)], server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
