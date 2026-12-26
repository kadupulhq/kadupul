<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AggregateTemplateActionRoutes;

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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// Delete on the aggregate template list: one confirmation, one worker read and one worker write per selection.

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->reads = 0;
    $this->readFailure = null;
    $this->failure = null;
    $this->accessFailure = null;
    $this->writes = [];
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
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before any worker', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        expect(get([1, 2])->getStatusCode())->toBe($status)
            ->and(post([1, 2], ['selection' => '[1,2]', 'revisions' => '{}'])->getStatusCode())->toBe($status);
    }
    expect([$this->reads, $this->writes])->toBe([0, []]);
});

test('a selection outside the contract is refused before any read', function (): void {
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
        expect($response->getStatusCode())->toBe(400, $name)
            ->and($response->getContent())->toBe($message, $name);
    }
    // Only delete is an operation of this page.
    expect($this->kernel->handle(Request::create('/templates/aggregates/actions/duplicate?ids[]=1'))->getStatusCode())->toBe(404)
        ->and([$this->reads, $this->writes])->toBe([0, []]);
});

test('a repeated checkbox is one template and the maximum selection is one read', function (): void {
    $ids = array_map('strval', range(1, 100));
    $response = $this->kernel->handle(Request::create('/templates/aggregates/actions/delete?' . http_build_query(['ids' => [...array_slice($ids, 0, 99), '5']])));
    expect($response->getStatusCode())->toBe(200);
    // The query budget of the page: one worker read for the whole selection, however many rows.
    expect(substr_count((string) $response->getContent(), 'Edge &lt;'))->toBe(99)
        ->and($this->reads)->toBe(1)
        ->and($this->writes)->toBe([]);
});

test('the confirmation names each template with the graphs it would detach', function (): void {
    $response = get([3, 4, 5]);
    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'))->toBeTrue();
    $page = (string) $response->getContent();
    foreach (['Delete Aggregate Templates', 'Edge &lt;3&gt; (Aggregate graphs using it: 0)', 'Edge &lt;4&gt; (Aggregate graphs using it: 1)', 'Edge &lt;5&gt; (Aggregate graphs using it: 2)',
        'The aggregate graphs that use them are kept and no longer follow a template.',
        'name="aggregate_template_action[selection]"', 'name="aggregate_template_action[revisions]"', 'name="aggregate_template_action[_token]"', '<button type="submit">Continue</button>',
        '/templates/aggregates/actions/delete?ids%5B0%5D=3&amp;ids%5B1%5D=4&amp;ids%5B2%5D=5', 'href="/templates/aggregates"'] as $text) {
        expect($page)->toInclude($text, $text);
    }
    expect($page)->not->toContain('Edge <3>')
        ->and((string) $this->kernel->handle(Request::create('/templates/aggregates/actions/delete?ids[]=3', 'HEAD'))->getContent())->toBe('');
});

test('delete runs once for the whole selection and returns to the list', function (): void {
    $revisions = [3 => hash('sha256', '3'), 5 => hash('sha256', '5')];
    $response = post([5, 3], ['selection' => '[3,5]', 'revisions' => json_encode($revisions, JSON_FORCE_OBJECT)]);
    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([303, '/templates/aggregates'])
        ->and($this->writes)->toBe([['delete', 42, $revisions]]);
    // One read for the confirmation shown before the write: the budget is two worker calls.
    expect($this->reads)->toBe(1);
});

test('a malformed or foreign submission writes nothing', function (): void {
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
        expect(post([3], $fields)->getStatusCode())->toBe(422, $name);
    }
    expect($this->writes)->toBe([]);
});

test('refusals are mapped to their status', function (): void {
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
        $response = post([3], $fields);
        expect($response->getStatusCode())->toBe($status, $name)
            ->and((string) $response->getContent())->toInclude($message, $name);
    }
    $this->failure = new \RuntimeException('SQLSTATE[HY000] secret host');
    $uncertain = post([3], $fields);
    expect($uncertain->getStatusCode())->toBe(502)
        ->and((string) $uncertain->getContent())->toContain('Delete outcome is uncertain')
        ->and((string) $uncertain->getContent())->not->toContain('secret')
        ->and($this->writes)->toBe([]);
});

test('an unreachable main database is a controlled service unavailable', function (): void {
    $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
    $response = get([3]);
    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('30')
        ->and((string) $response->getContent())->not->toContain('secret')
        ->and(post([3], ['selection' => '[3]', 'revisions' => '{}'])->getStatusCode())->toBe(503);
    // The confirmation read runs before the write, so the same refusals answer a POST, and nothing is written.
    $post = ['selection' => '[3]', 'revisions' => '{}'];
    $this->readFailure = new AggregateTemplateAccessDenied(false);
    expect(get([3])->getStatusCode())->toBe(403)
        ->and(post([3], $post)->getStatusCode())->toBe(403);
    $this->readFailure = new \InvalidArgumentException('Invalid command.');
    expect(get([3])->getStatusCode())->toBe(400)
        ->and(post([3], $post)->getStatusCode())->toBe(400);
    $this->readFailure = null;
    expect(get([404])->getStatusCode())->toBe(404)
        ->and(post([404], ['selection' => '[404]', 'revisions' => '{}'])->getStatusCode())->toBe(404);
    $this->accessFailure = new \RuntimeException('database down');
    expect(get([3])->getStatusCode())->toBe(503);
    $this->accessFailure = null;
    expect($this->writes)->toBe([]);
});

test('redirects stay below the installation directory', function (): void {
    $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php'];
    $request = Request::create('/cacti/app.php/templates/aggregates/actions/delete?ids[]=3', 'POST', ['aggregate_template_action' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost'] + $server);
    $response = $this->kernel->handle($request);

    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([303, '/cacti/app.php/templates/aggregates']);
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/aggregates/actions/delete?ids[]=3', server: $server))->getContent();
    expect($page)->toContain('action="/cacti/app.php/templates/aggregates/actions/delete?ids%5B0%5D=3"')
        ->toContain('href="/cacti/app.php/templates/aggregates"');
});

test('french is selected from the user preference', function (): void {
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
    expect($request->getLocale())->toBe('fr')
        ->and($page)->toContain('<html lang="fr">');
    foreach (['Supprimer des modèles d’agrégat', 'Graphiques agrégés qui l’utilisent : 2', 'ne suivent plus aucun modèle', 'Annuler'] as $text) {
        expect($page)->toInclude($text, $text);
    }
    $denied = $this->kernel->handle(Request::create('/templates/aggregates/actions/delete', cookies: ['Cacti' => 'fixture']));
    expect($denied->getContent())->toBe('Sélectionnez au moins un modèle d’agrégat.');
});

/** @param list<int> $ids */
function get(array $ids): Response
{
    return test()->kernel->handle(Request::create('/templates/aggregates/actions/delete?' . http_build_query(['ids' => array_map('strval', $ids)])));
}

/**
 * @param list<int> $ids
 * @param array<string, mixed> $fields
 */
function post(array $ids, array $fields): Response
{
    $fields += ['_token' => 'csrf-token'];

    return test()->kernel->handle(Request::create('/templates/aggregates/actions/delete?' . http_build_query(['ids' => array_map('strval', $ids)]), 'POST', ['aggregate_template_action' => array_filter($fields, static fn($value): bool => $value !== null)], server: ['HTTP_ORIGIN' => 'http://localhost']));
}
