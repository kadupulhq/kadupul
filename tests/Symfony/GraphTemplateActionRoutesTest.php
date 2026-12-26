<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateActionRoutes;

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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// Delete, Duplicate, Change Settings and the two Syncs on the graph template list: one confirmation, one worker read and one worker write per selection.

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->reads = 0;
    $this->readFailure = null;
    $this->failure = null;
    $this->accessFailure = null;
    $this->defaultsFailure = null;
    $this->writes = [];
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
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('anonymous and unauthorized requests stop before any worker', function (): void {
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        foreach (['delete', 'duplicate', 'resize', 'sync', 'quick-sync'] as $operation) {
            expect(get([1, 2], $operation)->getStatusCode())->toBe($status, $operation)
                ->and(post([1, 2], ['selection' => '[1,2]', 'revisions' => '{}'], $operation)->getStatusCode())->toBe($status, $operation);
        }
    }
    expect([$this->reads, $this->writes])->toBe([0, []]);
});

test('a selection outside the contract is refused before any read', function (): void {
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
        expect($response->getStatusCode())->toBe(400, $name)
            ->and($response->getContent())->toBe($message, $name);
    }
    expect($this->kernel->handle(Request::create('/templates/graphs/actions/enable?ids[]=1'))->getStatusCode())->toBe(404)
        ->and([$this->reads, $this->writes])->toBe([0, []]);
});

test('a repeated checkbox is one template and the maximum selection is one read', function (): void {
    $ids = array_map('strval', range(1, 100));
    $response = $this->kernel->handle(Request::create('/templates/graphs/actions/duplicate?' . http_build_query(['ids' => [...array_slice($ids, 0, 99), '5']])));
    expect($response->getStatusCode())->toBe(200);
    // The query budget of the page: one worker read for the whole selection, however many rows.
    expect(substr_count((string) $response->getContent(), 'Edge &lt;'))->toBe(99)
        ->and($this->reads)->toBe(1)
        ->and($this->writes)->toBe([]);
});

test('every confirmation names its templates and offers its fields', function (): void {
    $expected = [
        'delete' => ['Delete Graph Templates', 'Edge &lt;3&gt; (Graphs using it: 0)'],
        'duplicate' => ['Duplicate Graph Templates', 'name="graph_template_action[title_format]"', 'value="&lt;template_title&gt; (1)"', 'Edge &lt;6&gt;</li>'],
        'resize' => ['Change Settings of Graph Templates', 'name="graph_template_action[graph_height]"', 'value="200"', 'value="700"', '<option value="3" selected="selected">SVG</option>', '<option value="1">PNG</option>'],
        'sync' => ['Full Sync Graphs', 'Edge &lt;9&gt; (Graphs using it: 0)'],
        'quick-sync' => ['Quick Sync Graphs', 'Edge &lt;9&gt; (Graphs using it: 0)'],
    ];
    foreach ($expected as $operation => $texts) {
        $response = get([3, 6, 9], $operation);
        expect($response->getStatusCode())->toBe(200, $operation)
            ->and($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'))->toBeTrue();
        $page = (string) $response->getContent();
        foreach ([...$texts, 'name="graph_template_action[selection]"', 'name="graph_template_action[revisions]"', 'name="graph_template_action[_token]"',
            '/templates/graphs/actions/' . $operation . '?ids%5B0%5D=3&amp;ids%5B1%5D=6&amp;ids%5B2%5D=9', 'href="/templates/graphs"'] as $text) {
            expect($page)->toInclude($text, $operation . ': ' . $text);
        }
        expect($page)->not->toContain('Edge <3>');
        // Template 3 is not in use, so every operation offers Continue.
        expect(substr_count($page, '<button type="submit">Continue</button>'))->toBe(1, $operation);
    }
    expect((string) $this->kernel->handle(Request::create('/templates/graphs/actions/duplicate?ids[]=3', 'HEAD'))->getContent())->toBe('');
    // Only the Change Settings page reads the defaults, and only it carries a size.
    expect((string) get([3], 'duplicate')->getContent())->not->toContain('graph_height');
});

test('a template a graph uses is not deleted and nothing is written', function (): void {
    $page = get([4], 'delete');
    expect($page->getStatusCode())->toBe(200)
        ->and((string) $page->getContent())->toContain('Graph Templates that are in use cannot be Deleted.')
        ->and((string) $page->getContent())->not->toContain('<button type="submit">Continue</button>');
    $post = post([4], ['selection' => '[4]', 'revisions' => json_encode([4 => hash('sha256', '4')], JSON_FORCE_OBJECT)], 'delete');
    expect($post->getStatusCode())->toBe(422)
        ->and((string) $post->getContent())->toContain('cannot be Deleted')
        ->and($this->writes)->toBe([]);
    // One template in use refuses the whole selection, however many others are not.
    $mixed = post([3, 4, 6], ['selection' => '[3,4,6]', 'revisions' => json_encode([3 => hash('sha256', '3'), 4 => hash('sha256', '4'), 6 => hash('sha256', '6')], JSON_FORCE_OBJECT)], 'delete');
    expect($mixed->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([]);
    // The same selection is accepted by the actions that keep the graphs.
    expect(post([4], ['selection' => '[4]', 'revisions' => json_encode([4 => hash('sha256', '4')], JSON_FORCE_OBJECT)], 'duplicate', ['title_format' => 'Copy of <template_title>'])->getStatusCode())->toBe(303);
});

test('delete runs once for the whole selection and returns to the list', function (): void {
    $revisions = [3 => hash('sha256', '3'), 6 => hash('sha256', '6')];
    $response = post([6, 3], ['selection' => '[3,6]', 'revisions' => json_encode($revisions, JSON_FORCE_OBJECT)], 'delete');
    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([303, '/templates/graphs'])
        ->and($this->writes)->toBe([['delete', 42, $revisions]]);
    // One read for the confirmation shown before the write: the budget is two worker calls.
    expect($this->reads)->toBe(1);
});

test('duplicate resize and sync pass their own values to the worker', function (): void {
    $revisions = [3 => hash('sha256', '3'), 5 => hash('sha256', '5')];
    $base = ['selection' => '[3,5]', 'revisions' => json_encode($revisions, JSON_FORCE_OBJECT)];
    $duplicate = post([3, 5], $base, 'duplicate', ['title_format' => 'Copy of <template_title>']);
    expect([$duplicate->getStatusCode(), $duplicate->headers->get('Location')])->toBe([303, '/templates/graphs']);
    $resize = post([3, 5], $base, 'resize', ['graph_height' => ' 250 ', 'graph_width' => '800', 'image_format_id' => '1']);
    expect($resize->getStatusCode())->toBe(303);
    $full = post([3, 5], $base, 'sync');
    $quick = post([3, 5], $base, 'quick-sync');
    // A sync answers with a redirect, so a refresh repeats the page that shows its outcome and not the sync.
    expect([$full->getStatusCode(), $full->headers->get('Location')])->toBe([303, '/templates/graphs/actions/sync-result?mode=full&repairs%5B3%5D=1&repairs%5B5%5D=1'])
        ->and([$quick->getStatusCode(), $quick->headers->get('Location')])->toBe([303, '/templates/graphs/actions/sync-result?mode=quick&repairs%5B3%5D=1&repairs%5B5%5D=1'])
        ->and($this->writes)->toBe([
            ['duplicate', 42, $revisions, 'Copy of <template_title>'],
            ['resize', 42, $revisions, ['width' => 800, 'height' => 250, 'image_format' => 1]],
            ['sync', 42, $revisions, false],
            ['sync', 42, $revisions, true],
        ]);
});

test('the sync outcome is shown once by a page a refresh can repeat', function (): void {
    $page = $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=quick&repairs[3]=2&repairs[5]=0'));
    expect($page->getStatusCode())->toBe(200)
        ->and($page->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $html = (string) $page->getContent();
    expect(substr_count($html, 'The graphs were synchronized.'))->toBe(1);
    // Repairs are a warning with their total; a sync that repaired nothing says so instead.
    expect($html)->toContain('<p role="alert">Graphs that did not match their Graph Template were repaired (2). Review them.</p>')
        ->not->toContain('No repairs were needed.');
    $clean = (string) $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[6]=0'))->getContent();
    expect($clean)->toContain('No repairs were needed.')
        ->not->toContain('role="alert"');
    // Nothing but the worker's names and the validated counts is drawn: a name, a label or markup in the URL is not.
    $forged = (string) $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1&name=Forged&title=%3Cb%3Ex%3C/b%3E'))->getContent();
    expect($forged)->not->toContain('Forged')
        ->not->toContain('<b>x</b>');
    foreach (['<h1>Quick Sync Graphs</h1>', 'Edge &lt;3&gt; (Repairs made: 2)', 'Edge &lt;5&gt; (Repairs made: 0)', 'href="/templates/graphs"'] as $text) {
        expect($html)->toInclude($text, $text);
    }
    expect((string) $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1'))->getContent())->toContain('<h1>Full Sync Graphs</h1>');
    // Reading the page changes nothing: it is the one worker read for the names and no write.
    expect([$this->reads, $this->writes])->toBe([4, []])
        ->and((string) $this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1', 'HEAD'))->getContent())->toBe('');
    // The redirect target of a POST can only be the page; it never accepts a write.
    expect($this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1', 'POST'))->getStatusCode())->toBe(405);
});

test('the sync result page refuses a malformed outcome and every unauthorized request', function (): void {
    foreach (['' => 'no outcome', '?mode=full' => 'no repairs', '?mode=full&repairs=3' => 'scalar', '?mode=other&repairs[3]=1' => 'unknown mode', '?mode[]=full&repairs[3]=1' => 'mode array',
        '?mode=full&repairs[3]=-1' => 'negative', '?mode=full&repairs[3]=1.5' => 'decimal', '?mode=full&repairs[3]=01' => 'leading zero', '?mode=full&repairs[3]=1234567890' => 'too many digits',
        '?mode=full&repairs[3][]=1' => 'nested', '?mode=full&repairs[0]=1' => 'zero id', '?mode=full&repairs[x]=1' => 'text id', '?mode=full&repairs[16777216]=1' => 'id beyond the column',
        '?mode=full&' . http_build_query(['repairs' => array_fill_keys(range(1, 101), '0')]) => 'more templates than a selection allows'] as $query => $name) {
        expect($this->kernel->handle(Request::create('/templates/graphs/actions/sync-result' . $query))->getStatusCode())->toBe(400, $name);
    }
    expect($this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[404]=1'))->getStatusCode())->toBe(404);
    $this->readFailure = new \RuntimeException('secret host');
    expect($this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1'))->getStatusCode())->toBe(503);
    $this->readFailure = null;
    $this->accessFailure = new \RuntimeException('database down');
    expect($this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1'))->getStatusCode())->toBe(503);
    $this->accessFailure = null;
    foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
        $this->actor = $actor;
        $this->denied = $denied;
        expect($this->kernel->handle(Request::create('/templates/graphs/actions/sync-result?mode=full&repairs[3]=1'))->getStatusCode())->toBe($status);
    }
    expect($this->writes)->toBe([]);
});

test('a value the column cannot hold is refused on its field before the worker', function (): void {
    $base = ['selection' => '[3]', 'revisions' => json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT)];
    $cases = [
        'height zero' => [['graph_height' => '0', 'graph_width' => '700', 'image_format_id' => '3'], 'graph_height'],
        'width beyond the column' => [['graph_height' => '200', 'graph_width' => '8388608', 'image_format_id' => '3'], 'graph_width'],
        'width with a decimal' => [['graph_height' => '200', 'graph_width' => '7.5', 'image_format_id' => '3'], 'graph_width'],
        'height with an exponent' => [['graph_height' => '1e3', 'graph_width' => '700', 'image_format_id' => '3'], 'graph_height'],
        'height empty' => [['graph_height' => '', 'graph_width' => '700', 'image_format_id' => '3'], 'graph_height'],
    ];
    foreach ($cases as $name => [$fields, $field]) {
        $response = post([3], $base, 'resize', $fields);
        expect($response->getStatusCode())->toBe(422, $name)
            ->and((string) $response->getContent())->toInclude('Enter a whole number from 1 to 8388607.', $name)
            ->and((string) $response->getContent())->toInclude('graph_template_action[' . $field . ']', $name);
    }
    // An image format the form did not offer is refused by the form itself.
    expect(post([3], $base, 'resize', ['graph_height' => '200', 'graph_width' => '700', 'image_format_id' => '2'])->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([]);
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
    foreach (['delete', 'duplicate', 'resize', 'sync', 'quick-sync'] as $operation) {
        foreach ($cases as $name => $fields) {
            expect(post([3], $fields, $operation)->getStatusCode())->toBe(422, $operation . ' ' . $name);
        }
    }
    // A resize also carries its own fields, so a forged token or selection is refused with them present.
    expect(post([3], ['selection' => '[4]', 'revisions' => $revisions], 'resize', ['graph_height' => '200', 'graph_width' => '700', 'image_format_id' => '3'])->getStatusCode())->toBe(422);
    // A field of another operation is an extra field of this one.
    expect(post([3], ['selection' => '[3]', 'revisions' => $revisions], 'sync', ['title_format' => 'x'])->getStatusCode())->toBe(422)
        ->and($this->writes)->toBe([]);
});

test('refusals are mapped to their status', function (): void {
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
        $response = post([3], $fields, 'duplicate', ['title_format' => 'x']);
        expect($response->getStatusCode())->toBe($status, $name)
            ->and((string) $response->getContent())->toInclude($message, $name);
    }
    $messages = ['delete' => 'Delete outcome is uncertain', 'duplicate' => 'Duplicate outcome is uncertain', 'resize' => 'Change Settings outcome is uncertain', 'sync' => 'Sync outcome is uncertain', 'quick-sync' => 'Sync outcome is uncertain'];
    $this->failure = new \RuntimeException('SQLSTATE[HY000] secret host');
    foreach ($messages as $operation => $message) {
        // Template 6 is not in use, so a delete reaches the worker.
        $uncertain = post([6], ['selection' => '[6]', 'revisions' => json_encode([6 => hash('sha256', '6')], JSON_FORCE_OBJECT)], $operation, match ($operation) {
            'duplicate' => ['title_format' => 'x'],
            'resize' => ['graph_height' => '200', 'graph_width' => '700', 'image_format_id' => '3'],
            default => [],
        });
        expect($uncertain->getStatusCode())->toBe(502, $operation)
            ->and((string) $uncertain->getContent())->toInclude($message, $operation)
            ->and((string) $uncertain->getContent())->not->toInclude('secret', $operation);
    }
    expect($this->writes)->toBe([]);
});

test('an unreachable main database is a controlled service unavailable', function (): void {
    $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
    $response = get([3]);
    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('30')
        ->and((string) $response->getContent())->not->toContain('secret');
    $post = ['selection' => '[3]', 'revisions' => '{}'];
    expect(post([3], $post)->getStatusCode())->toBe(503);
    // The confirmation read runs before the write, so the same refusals answer a POST, and nothing is written.
    $this->readFailure = new GraphTemplateAccessDenied(false);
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
    // Settings that cannot be read stop only the page that needs them.
    $this->defaultsFailure = new \RuntimeException('settings unreadable');
    expect(get([3], 'resize')->getStatusCode())->toBe(503)
        ->and(get([3], 'sync')->getStatusCode())->toBe(200)
        ->and($this->writes)->toBe([]);
});

test('redirects stay below the installation directory', function (): void {
    $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
    $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php'];
    $request = Request::create('/cacti/app.php/templates/graphs/actions/duplicate?ids[]=3', 'POST', ['graph_template_action' => ['selection' => '[3]', 'revisions' => $revisions, 'title_format' => 'x', '_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost'] + $server);
    $response = $this->kernel->handle($request);

    expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([303, '/cacti/app.php/templates/graphs']);
    $sync = $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/actions/sync?ids[]=3', 'POST', ['graph_template_action' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'http://localhost'] + $server));
    expect($sync->headers->get('Location'))->toBe('/cacti/app.php/templates/graphs/actions/sync-result?mode=full&repairs%5B3%5D=1');
    $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/graphs/actions/delete?ids[]=3', server: $server))->getContent();
    expect($page)->toContain('action="/cacti/app.php/templates/graphs/actions/delete?ids%5B0%5D=3"')
        ->toContain('href="/cacti/app.php/templates/graphs"');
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
    $request = Request::create('/templates/graphs/actions/resize?ids[]=5', cookies: ['Cacti' => 'fixture']);
    $page = (string) $this->kernel->handle($request)->getContent();
    expect($request->getLocale())->toBe('fr')
        ->and($page)->toContain('<html lang="fr">');
    foreach (['Modifier les paramètres de modèles de graphique', 'Graphiques qui l’utilisent : 2', 'Hauteur du graphique', 'Largeur du graphique', 'Format d’image', 'Annuler', 'Continuer'] as $text) {
        expect($page)->toInclude($text, $text);
    }
    $denied = $this->kernel->handle(Request::create('/templates/graphs/actions/delete', cookies: ['Cacti' => 'fixture']));
    expect($denied->getContent())->toBe('Sélectionnez au moins un modèle de graphique.');
});

/** @param list<int> $ids */
function get(array $ids, string $operation = 'delete'): Response
{
    return test()->kernel->handle(Request::create('/templates/graphs/actions/' . $operation . '?' . http_build_query(['ids' => array_map('strval', $ids)])));
}

/**
 * @param list<int> $ids
 * @param array<string, mixed> $fields
 * @param array<string, mixed> $more the fields only an operation has
 */
function post(array $ids, array $fields, string $operation = 'delete', array $more = []): Response
{
    $fields += $more + ['_token' => 'csrf-token'];

    return test()->kernel->handle(Request::create('/templates/graphs/actions/' . $operation . '?' . http_build_query(['ids' => array_map('strval', $ids)]), 'POST', ['graph_template_action' => array_filter($fields, static fn($value): bool => $value !== null)], server: ['HTTP_ORIGIN' => 'http://localhost']));
}
