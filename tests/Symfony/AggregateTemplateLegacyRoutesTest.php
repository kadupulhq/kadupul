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
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** Where aggregate_templates.php sends the old links. Every target is a route, so a subdirectory install keeps working, and no old form writes. */
final class AggregateTemplateLegacyRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private ?\Throwable $failure = null;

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
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->failure !== null ? throw $this->failure : ($this->denied ? throw new AggregateTemplateAccessDenied(false) : $this->actor));
        $container->set(AggregateTemplateEditorAccess::class, $access);
        // A worker must never start for a compatibility redirect.
        $gateway = $this->createMock(AggregateTemplateEditorGateway::class);
        $gateway->expects(self::never())->method(self::anything());
        $container->set(AggregateTemplateEditorGateway::class, $gateway);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    #[DataProvider('redirects')]
    public function testOldLinksForwardToTheirRoute(string $query, string $location): void
    {
        $response = $this->kernel->handle(Request::create('/templates/aggregates/legacy?' . $query));
        self::assertSame([302, $location], [$response->getStatusCode(), $response->headers->get('Location')], $query);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function redirects(): iterable
    {
        // An old link names only what it carries; the rest is the user's remembered filters or the defaults.
        $list = '/templates/aggregates';
        yield 'the list' => ['', $list];
        yield 'the list by name' => ['action=list', $list];
        yield 'the old page forwarded its own redirect parameter' => ['header=false', $list];
        yield 'the old clear flag forgets the remembered filters' => ['clear=true', $list . '?clear=1'];
        yield 'the clear flag wins over the filters sent with it' => ['has_graphs=true&clear=1', $list . '?clear=1'];
        yield 'the old has-graphs switch' => ['has_graphs=true&header=false', $list . '?has_graphs=true'];
        yield 'the old unchecked switch' => ['has_graphs=false', $list . '?has_graphs=false'];
        yield 'the old table-prefixed name sort' => ['sort_column=pgt.name&sort_direction=DESC', $list . '?sort_column=name&sort_direction=DESC'];
        yield 'the old table-prefixed graphs sort' => ['sort_column=graphs.graphs', $list . '?sort_column=graphs'];
        yield 'the old graph template sort' => ['sort_column=graph_template_name&sort_direction=ASC', $list . '?sort_column=graph_template_name&sort_direction=ASC'];
        yield 'filter, size, page and sort' => ['filter=Edge&rows=50&page=2&sort_column=graphs.graphs&sort_direction=DESC', $list . '?filter=Edge&rows=50&page=2&sort_column=graphs&sort_direction=DESC'];
        yield 'the default size by its old value' => ['rows=-1', $list . '?rows=-1'];
        yield 'a parameter the new list does not take is not forwarded' => ['has_graphs=true&nonsense=1&selected_items=x', $list . '?has_graphs=true'];
        yield 'clear is a flag only when it is true or 1' => ['clear=0&has_graphs=true', $list . '?has_graphs=true'];
        yield 'an empty clear is ignored' => ['clear=&filter=Edge', $list . '?filter=Edge'];
        yield 'clear on an edit link is not an edit' => ['action=edit&id=7&clear=1', '/templates/aggregates/7/edit'];
        yield 'new template' => ['action=edit', '/templates/aggregates/new'];
        yield 'the old header flag on an edit link' => ['action=edit&id=7&header=false&page=2', '/templates/aggregates/7/edit'];
        yield 'new template by zero' => ['action=edit&id=0', '/templates/aggregates/new'];
        yield 'new template with its graph template chosen' => ['action=edit&graph_template_id=5', '/templates/aggregates/new/5'];
        yield 'new template with a zero graph template' => ['action=edit&id=0&graph_template_id=0', '/templates/aggregates/new'];
        yield 'edit' => ['action=edit&id=7', '/templates/aggregates/7/edit'];
        yield 'the editor of an existing template ignores a graph template' => ['action=edit&id=7&graph_template_id=5', '/templates/aggregates/7/edit'];
        yield 'the largest id of the column' => ['action=edit&id=4294967295', '/templates/aggregates/4294967295/edit'];
    }

    #[DataProvider('refusedLinks')]
    public function testALinkOutsideTheContractIsRefused(string $query, int $status): void
    {
        self::assertSame($status, $this->kernel->handle(Request::create('/templates/aggregates/legacy?' . $query))->getStatusCode(), $query);
    }

    /** @return iterable<string, array{string, int}> */
    public static function refusedLinks(): iterable
    {
        yield 'unknown filter value' => ['rows=0', 400];
        yield 'page that is not a number' => ['page=x', 400];
        yield 'page of zero' => ['page=0', 400];
        yield 'sort direction that is not one' => ['sort_direction=SIDEWAYS', 400];
        yield 'sort column the list does not show' => ['sort_column=nope', 400];
        yield 'has-graphs switch that is not true or false' => ['has_graphs=1', 400];
        yield 'filter as an array' => ['filter[]=x', 400];
        yield 'has-graphs as an array' => ['has_graphs[]=true', 400];
        yield 'action as an array' => ['action[]=edit', 400];
        yield 'id that is not a number' => ['action=edit&id=x', 400];
        yield 'id with a leading zero' => ['action=edit&id=07', 400];
        yield 'id beyond the column' => ['action=edit&id=4294967296', 400];
        yield 'id as an array' => ['action=edit&id[]=1', 400];
        yield 'graph template that is not a number' => ['action=edit&graph_template_id=3x', 400];
        yield 'graph template beyond the column' => ['action=edit&graph_template_id=4294967296', 400];
        foreach (['save', 'actions', 'nonsense', 'item_remove'] as $action) {
            yield 'changing action ' . $action => ['action=' . $action, 405];
        }
    }

    public function testNoOldFormIsReplayed(): void
    {
        $post = Request::create('/templates/aggregates/legacy?action=actions', 'POST', ['drp_action' => '1', 'selected_items' => serialize([1]), 'chk_1' => 'on']);
        $response = $this->kernel->handle($post);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('This Aggregate Template form has expired.', (string) $response->getContent());
        $save = $this->kernel->handle(Request::create('/templates/aggregates/legacy', 'POST', ['save_component_template' => '1', 'id' => '4', 'name' => 'Edge']));
        self::assertSame(409, $save->getStatusCode());
        // A form that edits is refused as a form, before its action is read.
        self::assertSame(409, $this->kernel->handle(Request::create('/templates/aggregates/legacy?action=edit&id=7', 'POST'))->getStatusCode());
        foreach (['actions&drp_action=1', 'save', 'nonsense'] as $link) {
            $get = $this->kernel->handle(Request::create('/templates/aggregates/legacy?action=' . $link));
            self::assertSame([405, 'GET, HEAD'], [$get->getStatusCode(), $get->headers->get('Allow')], $link);
        }
    }

    public function testAHeadRequestIsForwardedLikeAGet(): void
    {
        $response = $this->kernel->handle(Request::create('/templates/aggregates/legacy?action=edit&id=7', 'HEAD'));
        self::assertSame([302, '/templates/aggregates/7/edit'], [$response->getStatusCode(), $response->headers->get('Location')]);
    }

    public function testAnonymousAndUnauthorizedRequestsAreRefused(): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            // Before the link is read: a link that would be refused is refused for the session first.
            foreach (['action=edit&id=7', 'action[]=edit', 'action=edit&id=zz', 'rows=0'] as $link) {
                self::assertSame($status, $this->kernel->handle(Request::create('/templates/aggregates/legacy?' . $link))->getStatusCode(), $link);
            }
            self::assertSame($status, $this->kernel->handle(Request::create('/templates/aggregates/legacy', 'POST'))->getStatusCode());
        }
    }

    public function testAnUnreachableDatabaseIsAControlledServiceUnavailable(): void
    {
        $this->failure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
        $response = $this->kernel->handle(Request::create('/templates/aggregates/legacy?action=edit&id=7'));
        self::assertSame([503, '30'], [$response->getStatusCode(), $response->headers->get('Retry-After')]);
        self::assertStringNotContainsString('secret', (string) $response->getContent());
    }

    public function testRedirectsStayBelowTheInstallationDirectory(): void
    {
        $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php'];
        $response = $this->kernel->handle(Request::create('/cacti/app.php/templates/aggregates/legacy?action=edit&graph_template_id=5', server: $server));
        self::assertSame('/cacti/app.php/templates/aggregates/new/5', $response->headers->get('Location'));
        $list = $this->kernel->handle(Request::create('/cacti/app.php/templates/aggregates/legacy', server: $server));
        self::assertSame('/cacti/app.php/templates/aggregates', $list->headers->get('Location'));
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
        $post = $this->kernel->handle(Request::create('/templates/aggregates/legacy', 'POST', cookies: ['Cacti' => 'fixture']));
        self::assertSame('Ce formulaire de modèle d’agrégat a expiré. Rouvrez les modèles d’agrégat et utilisez leurs formulaires actuels.', $post->getContent());
        self::assertSame('Lien de modèle d’agrégat non valide.', $this->kernel->handle(Request::create('/templates/aggregates/legacy?action=edit&id=x', cookies: ['Cacti' => 'fixture']))->getContent());
        self::assertSame('Ouvrez les modèles d’agrégat et utilisez leurs formulaires actuels.', $this->kernel->handle(Request::create('/templates/aggregates/legacy?action=save', cookies: ['Cacti' => 'fixture']))->getContent());
    }

    public function testThePageIsOnlyAForwarder(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/aggregate_templates.php');
        self::assertStringContainsString("LegacyPageForwarder::run(\$kernel, __DIR__, 'app.php/templates/aggregates/legacy');", $source);
        self::assertStringNotContainsString('db_execute', $source);
        self::assertStringNotContainsString('include(', $source);
        // The route the shim names is the one served, below any installation directory.
        $request = LegacyPageForwarder::request(Request::create('/cacti/aggregate_templates.php?action=edit&id=7', server: ['SCRIPT_NAME' => '/cacti/aggregate_templates.php', 'SCRIPT_FILENAME' => '/var/www/cacti/aggregate_templates.php', 'PHP_SELF' => '/cacti/aggregate_templates.php']), dirname(__DIR__, 2), '/templates/aggregates/legacy');
        $response = $this->kernel->handle($request);
        self::assertSame('/cacti/app.php/templates/aggregates/7/edit', $response->headers->get('Location'));
    }
}
