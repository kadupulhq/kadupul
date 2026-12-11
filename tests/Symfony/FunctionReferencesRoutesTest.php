<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Navigation\Contract\FunctionReferences;
use Kadupul\Navigation\Application\Query\ViewFunctionReferences;
use Kadupul\Navigation\Contract\FunctionReferenceView;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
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

final class FunctionReferencesRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?ListScreen $denied = null;
    private bool $anonymous = false;
    private bool $functionDenied = false;
    private bool $functionUnavailable = false;
    private bool $functionAnonymous = false;
    private int $functionChecks = 0;
    private bool $consoleAnonymous = false;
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
        $this->preferences = new \PDO('sqlite::memory:');
        $this->preferences->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $this->preferences->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($this->preferences);
        $container->set(DatabaseConnection::class, $database);
        $access = $this->createMock(AdministrationListAccess::class);
        $access->method('authorize')->willReturnCallback(function (ListScreen $screen): void {
            $this->grants[] = $screen;
            if ($this->anonymous || $this->denied === $screen) {
                throw new AdministrationListDenied($this->anonymous);
            }
        });
        $container->set(AdministrationListAccess::class, $access);
        $functions = $this->createMock(\Kadupul\GraphDefinition\Contract\FunctionReadAccess::class);
        $functions->method('authorize')->willReturnCallback(function (): void {
            $this->functionChecks++;
            if ($this->functionUnavailable) {
                throw new \RuntimeException('private-function-backend');
            }
            if ($this->functionDenied) {
                throw new \Kadupul\GraphDefinition\Contract\FunctionReadDenied($this->functionAnonymous);
            }
        });
        $container->set(\Kadupul\GraphDefinition\Contract\FunctionReadAccess::class, $functions);

        $details = $this->createMock(FunctionReferences::class);
        $details->method('read')->willReturnCallback(function (FunctionReferenceView $view, ListFilters $filters, int $id): CatalogPage {
            $this->reads[] = [$view, $filters, $id];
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
        $container->set(FunctionReferences::class, $details);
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
        foreach (FunctionReferenceView::cases() as $view) {
            yield $view->value => [$view, '/function-references/' . $view->value . '/4'];
        }
    }

    #[DataProvider('views')]
    public function testEveryViewRendersEscapedMetadataNativeFiltersAndLegacyEditor(FunctionReferenceView $view, string $path): void
    {
        $response = $this->kernel->handle(Request::create($path . '?filter=test&rows=10&page=2&sort_direction=DESC'));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $html = (string) $response->getContent();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('stored &lt;b&gt;name&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString(': 0 (4)', $html);
        self::assertSame([...$view->requiredScreens(), ...$view->requiredScreens()], $this->grants);
        self::assertSame(4, $this->reads[0][2]);
        self::assertSame(2, $this->functionChecks);
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML($html));
        $xpath = new \DOMXPath($dom);
        self::assertSame(1, $xpath->query('//main[@id="function-references"]')->length);
        self::assertSame(10, $xpath->query('//main//tbody/tr')->length);
        self::assertSame(count($view->columns()), $xpath->query('//main//th[@scope="col"]')->length);
        self::assertSame(0, $xpath->query('//main//script | //main//*[@onclick] | //main//form[@method="post"]')->length);
        $next = $xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href');
        foreach (['filter=test', 'rows=10', 'page=3', 'sort_direction=DESC'] as $part) {
            self::assertStringContainsString($part, $next);
        }
        self::assertStringContainsString('/monitor/' . $view->parentScreen()->legacyScript() . '?' . htmlspecialchars(http_build_query($view->parentScreen()->editQuery(4)), ENT_QUOTES), $html);
        self::assertSame(200, $this->kernel->handle(Request::create($path, 'HEAD'))->getStatusCode());
        $count = count($this->reads);
        self::assertSame(405, $this->kernel->handle(Request::create($path, 'POST'))->getStatusCode());
        self::assertCount($count, $this->reads);
    }

    #[DataProvider('views')]
    public function testEveryRequiredGrantPrecedesValidationAndReads(FunctionReferenceView $view, string $path): void
    {
        $this->anonymous = true;
        self::assertSame(401, $this->kernel->handle(Request::create($path . '?filter[]=bad'))->getStatusCode());
        $this->anonymous = false;
        foreach ($view->requiredScreens() as $screen) {
            $this->denied = $screen;
            self::assertSame(403, $this->kernel->handle(Request::create($path . '?filter[]=bad'))->getStatusCode());
        }
        self::assertSame([], $this->reads);
    }

    #[DataProvider('views')]
    public function testMissingFailedAndEmptyReadsRemainDistinct(FunctionReferenceView $view, string $path): void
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
            self::assertSame(400, $this->kernel->handle(Request::create('/function-references/graph-template-cdefs/4?' . $query))->getStatusCode(), $query);
        }
        self::assertSame(400, $this->kernel->handle(Request::create('/function-references/graph-template-cdefs/16777216'))->getStatusCode());
        self::assertSame(400, $this->kernel->handle(Request::create('/function-references/data-template-cdefs/16777216'))->getStatusCode());
        self::assertSame(400, $this->kernel->handle(Request::create('/function-references/aggregate-base-cdefs/4294967296'))->getStatusCode());
        self::assertSame([], $this->reads);
        self::assertSame(200, $this->kernel->handle(Request::create('/function-references/graph-template-cdefs/4?filter=' . rawurlencode(str_repeat('é', 255))))->getStatusCode());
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
            self::assertStringContainsString('Les expressions et remplacements d’agrégats ne sont pas évalués', (string) $response->getContent());
            self::assertStringContainsString('références ' . (str_contains($view->value, 'vdefs') ? 'VDEF' : 'CDEF'), (string) $response->getContent());
        }
    }
    public function testMissingConsoleIdentityPrecedesAdmissionAndReads(): void
    {
        $this->consoleAnonymous = true;
        self::assertSame(401, $this->kernel->handle(Request::create('/function-references/data-template-cdefs/4?filter[]=bad'))->getStatusCode());
        self::assertSame([], $this->grants);
        self::assertSame([], $this->reads);
    }

    public function testActualOwnerWidthsAndStrictIdentityGrammarApplyToAllViews(): void
    {
        foreach (FunctionReferenceView::cases() as $view) {
            $path = '/function-references/' . $view->value . '/';
            $before = count($this->reads);
            foreach (['0', '04', '-1', '1e3'] as $invalid) {
                self::assertSame(404, $this->kernel->handle(Request::create($path . $invalid))->getStatusCode());
            }
            self::assertSame(400, $this->kernel->handle(Request::create($path . ($view->maximumId() + 1)))->getStatusCode());
            self::assertCount($before, $this->reads);
            self::assertSame(200, $this->kernel->handle(Request::create($path . $view->maximumId()))->getStatusCode());
            self::assertSame($view->maximumId(), $this->reads[$before][2]);
        }
    }

    public function testEveryFunctionReferenceViewIsReachableFromItsExistingCatalog(): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $catalog = $this->createStub(\Kadupul\Navigation\Contract\AdministrationCatalog::class);
        $catalog->method('supports')->willReturn(true);
        $catalog->method('read')->willReturnCallback(static function (ListScreen $screen, ListFilters $filters): array {
            $row = array_fill_keys(array_keys($screen->columns()), '');
            $row['id'] = 4;
            $row['name'] = 'Example';
            return [$row];
        });
        $access = $container->get(AdministrationListAccess::class);
        $container->set(
            \Kadupul\Navigation\Application\Query\ViewAdministrationList::class,
            new \Kadupul\Navigation\Application\Query\ViewAdministrationList([$catalog], $access, $this->pageSize(), $this->createStub(\Kadupul\Navigation\Application\Port\ListPreferences::class))
        );
        foreach (FunctionReferenceView::cases() as $view) {
            $path = str_replace('app.php', '', $view->parentScreen()->path());
            $response = $this->kernel->handle(Request::create($path));
            self::assertSame(200, $response->getStatusCode());
            $dom = new \DOMDocument();
            self::assertTrue(@$dom->loadHTML((string) $response->getContent()));
            $links = (new \DOMXPath($dom))->query('//a[contains(@href, "/function-references/' . $view->value . '/4")]');
            self::assertSame(1, $links->length, $view->value);
        }
    }


    public function testFunctionAccessIsRequiredBeforeValidationAndReads(): void
    {
        $this->functionDenied = true;
        foreach (FunctionReferenceView::cases() as $view) {
            self::assertSame(403, $this->kernel->handle(Request::create('/function-references/' . $view->value . '/4?filter[]=bad'))->getStatusCode());
        }
        self::assertSame([], $this->reads);
        $this->functionAnonymous = true;
        self::assertSame(401, $this->kernel->handle(Request::create('/function-references/data-template-cdefs/4'))->getStatusCode());
        self::assertSame([], $this->reads);
    }

    public function testFunctionBackendFailureDoesNotReadProtectedData(): void
    {
        $this->functionUnavailable = true;
        $response = $this->kernel->handle(Request::create('/function-references/data-template-cdefs/4'));
        self::assertSame(502, $response->getStatusCode());
        self::assertSame([], $this->reads);
        self::assertStringNotContainsString('private-function-backend', (string) $response->getContent());
    }

    private function pageSize(): \Kadupul\Navigation\Application\Port\ListPageSize
    {
        $pageSize = $this->createStub(\Kadupul\Navigation\Application\Port\ListPageSize::class);
        $pageSize->method('defaultRows')->willReturn(30);
        return $pageSize;
    }
}
