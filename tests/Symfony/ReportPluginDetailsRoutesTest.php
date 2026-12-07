<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Navigation\Contract\ReportPluginDetails;
use Kadupul\Navigation\Application\Query\ViewReportPluginDetails;
use Kadupul\Navigation\Contract\ReportPluginView;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\ManagementCatalogAccess;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ReportPluginDetailsRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?CatalogScreen $denied = null;
    private bool $anonymous = false;
    private bool $consoleAnonymous = false;
    private bool $identityAnonymous = false;
    private int $viewerId = 42;
    private string $outcome = 'rows';
    private array $reads = [];
    private array $grants = [];
    private \PDO $preferences;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $console = $this->createStub(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->consoleAnonymous ? null : new Actor(42, 'operator'));
        $container->set(ConsoleAccess::class, $console);
        $identity = $this->createStub(AuthenticatedAccess::class);
        $identity->method('authenticatedActor')->willReturnCallback(fn(): ?Actor => $this->identityAnonymous ? null : new Actor(42, 'operator'));
        $container->set(AuthenticatedAccess::class, $identity);
        $this->preferences = new \PDO('sqlite::memory:');
        $this->preferences->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $this->preferences->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($this->preferences);
        $container->set(DatabaseConnection::class, $database);
        $access = $this->createMock(ManagementCatalogAccess::class);
        $access->method('authorize')->willReturnCallback(function (CatalogScreen $screen): Actor {
            $this->grants[] = $screen;
            if ($this->anonymous || $this->denied === $screen) {
                throw new AdministrationListDenied($this->anonymous);
            }
            return new Actor($this->viewerId, 'operator');
        });
        $container->set(ManagementCatalogAccess::class, $access);
        $details = $this->createMock(ReportPluginDetails::class);
        $details->method('read')->willReturnCallback(function (ReportPluginView $view, ListFilters $filters, int $id, int $viewerId): CatalogPage {
            $this->reads[] = [$view, $filters, $id, $viewerId];
            if ($this->outcome === 'missing') {
                throw new CatalogParentNotFound();
            }
            if ($this->outcome === 'failure') {
                throw new \RuntimeException('private credentials');
            }
            $record = array_fill_keys(array_keys($view->columns()), '<img src=x onerror=alert(1)>');
            $record['id'] = 7;
            $record['name'] = 'stored <b>name</b>';
            return new CatalogPage($this->outcome === 'empty' ? [] : array_fill(0, $filters->rows + 1, $record), '0');
        });
        $container->set(ReportPluginDetails::class, $details);
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/monitor/']);
        $container->set(LegacyConfiguration::class, $configuration);
        $container->set(\Kadupul\Navigation\Application\Port\ListPageSize::class, $this->pageSize());
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public static function views(): iterable
    {
        foreach (ReportPluginView::cases() as $view) {
            yield $view->value => [$view, '/report-plugin/' . $view->value . '/4'];
        }
    }

    #[DataProvider('views')]
    public function testEveryViewRendersEscapedMetadataNativeFiltersAndLegacyEditor(ReportPluginView $view, string $path): void
    {
        $response = $this->kernel->handle(Request::create($path . '?filter=test&rows=10&page=2&sort_direction=DESC'));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $html = (string) $response->getContent();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('stored &lt;b&gt;name&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString(': 0 (4)', $html);
        self::assertSame([...[$view->parentScreen()], ...[$view->parentScreen()]], $this->grants);
        self::assertSame(4, $this->reads[0][2]);
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML($html));
        $xpath = new \DOMXPath($dom);
        self::assertSame(1, $xpath->query('//main[@id="report-plugin-details"]')->length);
        self::assertSame(10, $xpath->query('//main//tbody/tr')->length);
        self::assertSame(count($view->columns()), $xpath->query('//main//th[@scope="col"]')->length);
        self::assertSame(0, $xpath->query('//main//script | //main//*[@onclick] | //main//form[@method="post"]')->length);
        $next = $xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href');
        foreach (['filter=test', 'rows=10', 'page=3', 'sort_direction=DESC'] as $part) {
            self::assertStringContainsString($part, $next);
        }
        self::assertStringContainsString('/monitor/' . $view->legacyScript() . '?' . htmlspecialchars(http_build_query($view->legacyQuery(4)), ENT_QUOTES), $html);
        self::assertSame(200, $this->kernel->handle(Request::create($path, 'HEAD'))->getStatusCode());
        $count = count($this->reads);
        self::assertSame(405, $this->kernel->handle(Request::create($path, 'POST'))->getStatusCode());
        self::assertCount($count, $this->reads);
    }

    #[DataProvider('views')]
    public function testEveryRequiredGrantPrecedesValidationAndReads(ReportPluginView $view, string $path): void
    {
        $this->anonymous = true;
        self::assertSame(401, $this->kernel->handle(Request::create($path . '?filter[]=bad'))->getStatusCode());
        $this->anonymous = false;
        foreach ([$view->parentScreen()] as $screen) {
            $this->denied = $screen;
            self::assertSame(403, $this->kernel->handle(Request::create($path . '?filter[]=bad'))->getStatusCode());
        }
        self::assertSame([], $this->reads);
    }

    #[DataProvider('views')]
    public function testMissingFailedAndEmptyReadsRemainDistinct(ReportPluginView $view, string $path): void
    {
        foreach (['missing' => 404, 'failure' => 502, 'empty' => 200] as $outcome => $status) {
            $this->outcome = $outcome;
            $response = $this->kernel->handle(Request::create($path));
            self::assertSame($status, $response->getStatusCode());
            self::assertStringNotContainsString('private credentials', (string) $response->getContent());
        }
    }

    public function testMalformedFiltersAndTemplateRangesAreRejectedBeforeReading(): void
    {
        foreach (['filter[]=x', 'rows=0', 'rows=5001', 'page=0', 'page=1e3', 'page=100000', 'sort_column=password', 'sort_direction=bad', 'delete=1', 'filter=%00', 'filter=' . str_repeat('x', 256)] as $query) {
            self::assertSame(400, $this->kernel->handle(Request::create('/report-plugin/report-settings/4?' . $query))->getStatusCode(), $query);
        }
        self::assertSame(400, $this->kernel->handle(Request::create('/report-plugin/report-settings/16777216'))->getStatusCode());
        self::assertSame(400, $this->kernel->handle(Request::create('/report-plugin/plugin-details/16777216'))->getStatusCode());
        self::assertSame([], $this->reads);
        self::assertSame(200, $this->kernel->handle(Request::create('/report-plugin/report-settings/4?filter=' . rawurlencode(str_repeat('é', 255))))->getStatusCode());
    }

    public function testLocaleSelectionAndSubdirectoryRoutes(): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->preferences->exec("INSERT INTO settings VALUES ('i18n_language_support','1'), ('i18n_auto_detection','0'), ('i18n_default_language','en')");
        $preference = $this->createStub(LocalePreference::class);
        $preference->method('preferredLocale')->willReturn('fr-CA');
        $container->set(LocalePreference::class, $preference);
        foreach (self::views() as [$view, $path]) {
            $response = $this->kernel->handle(Request::create('https://localhost/monitor/app.php' . $path, cookies: ['Cacti' => 'fixture'], server: [
                'SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/srv/monitor/app.php', 'PHP_SELF' => '/monitor/app.php' . $path,
            ]));
            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('<html lang="fr-CA">', (string) $response->getContent());
            self::assertStringContainsString('/monitor/app.php' . $path . '?', (string) $response->getContent());
            self::assertStringContainsString('Modification, actions et filtres avancés', (string) $response->getContent());
        }
    }
    public function testPersonalRoutesRequireSignInAndRealmButDoNotRequireConsole(): void
    {
        $this->consoleAnonymous = true;
        foreach ([ReportPluginView::MySettings, ReportPluginView::MySchedule, ReportPluginView::MyItems] as $view) {
            $response = $this->kernel->handle(Request::create('/report-plugin/' . $view->value . '/4'));
            self::assertSame(200, $response->getStatusCode());
        }
        $before = count($this->reads);
        self::assertSame(401, $this->kernel->handle(Request::create('/report-plugin/report-items/4'))->getStatusCode());
        self::assertCount($before, $this->reads);
        $this->identityAnonymous = true;
        self::assertSame(401, $this->kernel->handle(Request::create('/report-plugin/my-report-items/4?filter[]=bad'))->getStatusCode());
        self::assertCount($before, $this->reads);
    }

    public function testMalformedFiltersOnPersonalRoutesAreRejectedBeforeReading(): void
    {
        $before = count($this->reads);
        foreach (['filter[]=x', 'rows=0', 'sort_column=password', 'delete=1'] as $query) {
            self::assertSame(400, $this->kernel->handle(Request::create('/report-plugin/my-report-items/4?' . $query))->getStatusCode(), $query);
        }
        self::assertCount($before, $this->reads);
    }

    public function testTheAuthorizedViewerIsPassedExplicitlyToTheReader(): void
    {
        $this->viewerId = 77;
        self::assertSame(200, $this->kernel->handle(Request::create('/report-plugin/my-report-items/4'))->getStatusCode());
        self::assertSame(77, $this->reads[0][3]);
    }

    public function testEveryViewIsReachableFromItsExistingReportOrPluginCatalog(): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $catalog = $this->createStub(\Kadupul\Navigation\Contract\ManagementCatalog::class);
        $catalog->method('supports')->willReturn(true);
        $catalog->method('read')->willReturnCallback(static function (CatalogScreen $screen, \Kadupul\Navigation\Contract\Management\CatalogFilters $filters, int $actor, int $parent): CatalogPage {
            $row = array_fill_keys(array_keys($screen->columns()), '');
            $row['id'] = 4;
            $row['name'] = 'Example';
            $row['mailtime'] = 0;
            $row['lastsent'] = 0;
            return new CatalogPage([$row]);
        });
        $access = $container->get(ManagementCatalogAccess::class);
        $container->set(
            \Kadupul\Navigation\Application\Query\ViewManagementCatalog::class,
            new \Kadupul\Navigation\Application\Query\ViewManagementCatalog([$catalog], $access)
        );
        foreach (ReportPluginView::cases() as $view) {
            $response = $this->kernel->handle(Request::create('/management/' . $view->parentScreen()->value));
            self::assertSame(200, $response->getStatusCode());
            $dom = new \DOMDocument();
            self::assertTrue(@$dom->loadHTML((string) $response->getContent()));
            $links = (new \DOMXPath($dom))->query('//a[contains(@href, "/report-plugin/' . $view->value . '/4")]');
            self::assertSame(1, $links->length, $view->value);
        }
    }

    private function pageSize(): \Kadupul\Navigation\Application\Port\ListPageSize
    {
        $pageSize = $this->createStub(\Kadupul\Navigation\Application\Port\ListPageSize::class);
        $pageSize->method('defaultRows')->willReturn(30);
        return $pageSize;
    }
}
