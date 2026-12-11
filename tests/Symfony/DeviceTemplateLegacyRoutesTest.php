<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorAccess;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorGateway;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Symfony\LegacyPageForwarder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** Where host_templates.php sends the old links. Every target is a route, so a subdirectory install keeps working, and no old form writes. */
final class DeviceTemplateLegacyRoutesTest extends TestCase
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
        $access = $this->createMock(DeviceTemplateEditorAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->failure !== null ? throw $this->failure : ($this->denied ? throw new InventoryAccessDenied(false) : $this->actor));
        $container->set(DeviceTemplateEditorAccess::class, $access);
        // A worker must never start for a compatibility redirect.
        $gateway = $this->createMock(DeviceTemplateEditorGateway::class);
        $gateway->expects(self::never())->method(self::anything());
        $container->set(DeviceTemplateEditorGateway::class, $gateway);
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
        $response = $this->kernel->handle(Request::create('/templates/devices/legacy?' . $query));
        self::assertSame([302, $location], [$response->getStatusCode(), $response->headers->get('Location')], $query);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function redirects(): iterable
    {
        // An old link names only what it carries; the rest is the user's remembered filters or the defaults.
        $list = '/templates/devices';
        yield 'the list' => ['', $list];
        yield 'the list by name' => ['action=list', $list];
        yield 'the old page forwarded its own redirect parameter' => ['header=false', $list];
        yield 'the old clear flag forgets the remembered filters' => ['clear=true', $list . '?clear=1'];
        yield 'the clear flag wins over the filters sent with it' => ['class=router&clear=1', $list . '?clear=1'];
        yield 'the old class, graph template and devices-in-use filters' => ['class=router&graph_template=3&has_hosts=true&header=false', $list . '?class=router&graph_template=3&has_hosts=true'];
        yield 'the old all choices and an unchecked switch' => ['class=-1&graph_template=-1&has_hosts=false&header=false', $list . '?class=-1&graph_template=-1&has_hosts=false'];
        yield 'one old filter leaves the others to what is remembered' => ['graph_template=12', $list . '?graph_template=12'];
        yield 'the old table-prefixed class sort' => ['sort_column=ht.class&sort_direction=DESC', $list . '?sort_column=device_class&sort_direction=DESC'];
        yield 'the old table-prefixed id sort' => ['sort_column=ht.id', $list . '?sort_column=id'];
        yield 'filter, size, page and sort' => ['filter=Edge&rows=50&page=2&sort_column=hosts&sort_direction=DESC', '/templates/devices?filter=Edge&rows=50&page=2&sort_column=hosts&sort_direction=DESC'];
        yield 'the default size by its old value' => ['rows=-1', $list . '?rows=-1'];
        yield 'new template' => ['action=edit', '/templates/devices/new'];
        yield 'new template by zero' => ['action=edit&id=0', '/templates/devices/new'];
        yield 'edit' => ['action=edit&id=7', '/templates/devices/7/edit'];
        yield 'graph template removal' => ['action=item_remove_gt_confirm&host_template_id=7&id=5', '/templates/devices/7/graph-templates/5/remove'];
        yield 'data query removal' => ['action=item_remove_dq_confirm&host_template_id=7&id=6', '/templates/devices/7/data-queries/6/remove'];
        yield 'removal without an item opens the editor' => ['action=item_remove_dq_confirm&host_template_id=7', '/templates/devices/7/edit'];
        yield 'removal without a template opens the list' => ['action=item_remove_gt_confirm&id=5', '/templates/devices'];
    }

    #[DataProvider('refusedLinks')]
    public function testALinkOutsideTheContractIsRefused(string $query, int $status): void
    {
        self::assertSame($status, $this->kernel->handle(Request::create('/templates/devices/legacy?' . $query))->getStatusCode(), $query);
    }

    /** @return iterable<string, array{string, int}> */
    public static function refusedLinks(): iterable
    {
        yield 'unknown filter value' => ['rows=0', 400];
        yield 'sort column the list does not show' => ['sort_column=nope', 400];
        yield 'class that is not a device class key' => ['class=Router;DROP', 400];
        yield 'graph template that is not an id' => ['graph_template=3x', 400];
        yield 'graph template with a leading zero' => ['graph_template=03', 400];
        yield 'devices-in-use switch that is not true or false' => ['has_hosts=1', 400];
        yield 'class as an array' => ['class[]=router', 400];
        yield 'filter as an array' => ['filter[]=x', 400];
        yield 'action as an array' => ['action[]=edit', 400];
        yield 'id that is not a number' => ['action=edit&id=x', 400];
        yield 'id with a leading zero' => ['action=edit&id=07', 400];
        yield 'id beyond the column' => ['action=edit&id=16777216', 400];
        yield 'template id as an array' => ['action=item_remove_gt_confirm&host_template_id[]=1&id=5', 400];
        yield 'item id beyond the column' => ['action=item_remove_gt_confirm&host_template_id=7&id=16777216', 400];
        foreach (['save', 'actions', 'item_add_gt', 'item_add_dq', 'item_remove_gt', 'item_remove_dq', 'nonsense'] as $action) {
            yield 'changing action ' . $action => ['action=' . $action, 405];
        }
    }

    public function testNoOldFormIsReplayed(): void
    {
        $post = Request::create('/templates/devices/legacy?action=actions', 'POST', ['drp_action' => '1', 'selected_items' => serialize([1]), 'chk_1' => 'on']);
        $response = $this->kernel->handle($post);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('This Device Template form has expired.', (string) $response->getContent());
        $get = $this->kernel->handle(Request::create('/templates/devices/legacy?action=actions&drp_action=1'));
        self::assertSame(405, $get->getStatusCode());
        self::assertSame('GET, HEAD', $get->headers->get('Allow'));
    }

    public function testAnonymousAndUnauthorizedRequestsAreRefused(): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            self::assertSame($status, $this->kernel->handle(Request::create('/templates/devices/legacy?action=edit&id=7'))->getStatusCode());
            self::assertSame($status, $this->kernel->handle(Request::create('/templates/devices/legacy', 'POST'))->getStatusCode());
        }
    }

    public function testAnUnreachableDatabaseIsAControlledServiceUnavailable(): void
    {
        $this->failure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
        $response = $this->kernel->handle(Request::create('/templates/devices/legacy?action=edit&id=7'));
        self::assertSame([503, '30'], [$response->getStatusCode(), $response->headers->get('Retry-After')]);
        self::assertStringNotContainsString('secret', (string) $response->getContent());
    }

    public function testRedirectsStayBelowTheInstallationDirectory(): void
    {
        $server = ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php'];
        $response = $this->kernel->handle(Request::create('/cacti/app.php/templates/devices/legacy?action=item_remove_gt_confirm&host_template_id=7&id=5', server: $server));
        self::assertSame('/cacti/app.php/templates/devices/7/graph-templates/5/remove', $response->headers->get('Location'));
        $list = $this->kernel->handle(Request::create('/cacti/app.php/templates/devices/legacy', server: $server));
        self::assertSame('/cacti/app.php/templates/devices', $list->headers->get('Location'));
    }

    public function testThePageIsOnlyAForwarder(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/host_templates.php');
        self::assertStringContainsString("LegacyPageForwarder::run(\$kernel, __DIR__, 'app.php/templates/devices/legacy');", $source);
        self::assertStringNotContainsString('db_execute', $source);
        self::assertStringNotContainsString('include(', $source);
        // The route the shim names is the one served, below any installation directory.
        $request = LegacyPageForwarder::request(Request::create('/cacti/host_templates.php?action=edit&id=7', server: ['SCRIPT_NAME' => '/cacti/host_templates.php', 'SCRIPT_FILENAME' => '/var/www/cacti/host_templates.php', 'PHP_SELF' => '/cacti/host_templates.php']), dirname(__DIR__, 2), '/templates/devices/legacy');
        $response = $this->kernel->handle($request);
        self::assertSame('/cacti/app.php/templates/devices/7/edit', $response->headers->get('Location'));
    }
}
