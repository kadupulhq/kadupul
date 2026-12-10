<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Kadupul\Navigation\Application\Port\ListPageSize;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Application\Query\ViewAdministrationList;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\AdministrationCatalog;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class AdministrationListRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $failure = false;
    private int $reads = 0;
    private ?ListFilters $lastFilters = null;
    /** @var list<ListScreen> */
    private array $authorized = [];
    private bool $empty = false;

    protected function setUp(): void
    {
        $this->actor = new Actor(42, 'operator');
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $console = $this->createStub(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(AdministrationListAccess::class);
        $access->method('authorize')->willReturnCallback(function (ListScreen $screen): void {
            if ($this->actor === null || $this->denied) {
                throw new AdministrationListDenied($this->actor === null);
            }
            $this->authorized[] = $screen;
        });
        $container->set(AdministrationListAccess::class, $access);
        $catalog = $this->createMock(AdministrationCatalog::class);
        $catalog->method('supports')->willReturn(true);
        $catalog->method('read')->willReturnCallback(function (ListScreen $screen, ListFilters $filters): array {
            ++$this->reads;
            $this->lastFilters = $filters;
            if ($this->failure) {
                throw new \RuntimeException('database credentials must stay private');
            }
            if ($this->empty) {
                return [];
            }
            $row = array_fill_keys(array_keys($screen->columns()), 'example <script>alert(1)</script>');
            $row['id'] = 7;
            foreach (['event_time', 'last_check'] as $column) {
                if (array_key_exists($column, $row)) {
                    $row[$column] = 1700000000;
                }
            }
            if ($screen === ListScreen::Networks) {
                // Native MySQL results: integer columns arrive as digit strings.
                $row = ['total_ips' => '65536', 'up_hosts' => '1234', 'snmp_hosts' => '0', 'threads' => '1', 'pending' => '1000', 'running' => '2', 'done' => '3', 'last_runtime' => '12.3456789'] + $row;
            }
            $row['name'] = 'Router <img src=x onerror=alert(1)>';
            return array_fill(0, $filters->rows + 1, $row);
        });
        $pageSize = $this->createStub(ListPageSize::class);
        $pageSize->method('defaultRows')->willReturn(40);
        $container->set(ViewAdministrationList::class, new ViewAdministrationList([$catalog], $access, $pageSize));
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/monitor/']);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testAllRoutesRenderEscapedTablesAndLegacyFormLinks(): void
    {
        foreach (ListScreen::cases() as $screen) {
            $response = $this->get($screen, '?filter=Router&rows=10&sort_column=' . (array_key_exists('id', $screen->columns()) ? 'id' : 'name') . '&sort_direction=DESC');
            self::assertSame(200, $response->getStatusCode(), $screen->value . ': ' . $response->getContent());
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $html = (string) $response->getContent();
            self::assertStringContainsString('Router &lt;img', $html);
            self::assertStringNotContainsString('<script>', $html);
            self::assertStringNotContainsString('<img', $html);
            $dom = new \DOMDocument();
            self::assertTrue(@$dom->loadHTML($html));
            $xpath = new \DOMXPath($dom);
            self::assertSame(10, $xpath->query('//table[@id="administration-list"]/tbody/tr')->length);
            $native = in_array($screen, [ListScreen::SnmpOptions, ListScreen::GraphRules, ListScreen::TreeRules, ListScreen::DataQueries, ListScreen::Trees, ListScreen::Networks, ListScreen::DiscoveredDevices], true);
            self::assertSame(count($screen->columns()) + ($native ? 1 : 0), $xpath->query('//table[@id="administration-list"]/thead/tr/th[@scope="col"]')->length);
            self::assertSame($native ? 10 : 0, $xpath->query('//input[@type="checkbox"]')->length);
            self::assertSame(1, $xpath->query('//a[@rel="next"]')->length);
            self::assertStringContainsString('filter=Router', $xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href'));
            // Only the tree list posts: its two Sort Trees buttons. Out of display order it has no move arrows.
            self::assertSame($screen === ListScreen::Trees ? 2 : 0, $xpath->query('//form[translate(@method,"POST","post")="post"]')->length);
            $links = array_map(static fn(\DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($xpath->query('//a')));
            if (in_array($screen, [ListScreen::GraphRules, ListScreen::TreeRules], true)) {
                // A graph or tree rule opens its criteria on the PHP page; creation and the bulk actions are Symfony routes.
                self::assertContains('/automation/' . $screen->value . '/new', $links);
                self::assertContains('/monitor/' . $screen->legacyScript() . '?action=edit&id=7', $links);
                self::assertSame(['/monitor/' . $screen->legacyScript() . '?action=edit&id=7'], array_values(array_unique(array_filter($links, static fn(string $link): bool => str_contains($link, $screen->legacyScript())))));
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                continue;
            }
            if ($screen === ListScreen::Trees) {
                // The tree settings are Symfony routes; the item editor is still tree.php, opened from the settings page.
                self::assertContains('/graphing/trees/new', $links);
                self::assertContains('/graphing/trees/7/edit', $links);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                continue;
            }
            if ($screen === ListScreen::DiscoveredDevices) {
                // Discovery results are not edited; Export follows the search and Purge opens its confirmation.
                self::assertContains('/automation/discovered-devices/export?filter=Router', $links);
                self::assertContains('/automation/discovered-devices/purge', $links);
                self::assertStringNotContainsString($screen->legacyScript(), $html);
                self::assertStringNotContainsString('>Create</a>', $html);
                self::assertStringContainsString('aria-label="Select Router &lt;img', $html);
                continue;
            }
            if ($screen === ListScreen::DataQueries) {
                // A data query opens its associations; creation and the bulk actions are Symfony routes too.
                self::assertContains('/data-collection/queries/new', $links);
                self::assertContains('/data-collection/queries/7/graphs', $links);
                self::assertStringNotContainsString($screen->legacyScript(), $html);
                self::assertStringContainsString('formaction="/data-collection/queries/actions/duplicate"', $html);
                continue;
            }
            if ($native) {
                // SNMP Option Sets and Networks have no PHP forms left to open.
                self::assertContains('/automation/' . $screen->value . '/new', $links);
                self::assertContains('/automation/' . $screen->value . '/7/edit', $links);
                self::assertStringNotContainsString($screen->legacyScript(), $html);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                continue;
            }
            if ($screen === ListScreen::DeviceTemplates) {
                // The editor is a Symfony route; the bulk actions and advanced filters still open the PHP page.
                self::assertContains('/templates/devices/new', $links);
                self::assertContains('/templates/devices/7/edit', $links);
                self::assertNotContains('/monitor/host_templates.php?' . http_build_query($screen->editQuery(7)), $links);
                self::assertContains('/monitor/' . $screen->legacyScript() . '?' . http_build_query($screen->legacyQuery() + ['filter' => 'Router', 'rows' => '10']), $links);
                continue;
            }
            if ($screen->creatable()) {
                self::assertContains('/monitor/' . $screen->legacyScript() . '?' . http_build_query($screen->editQuery()), $links);
            } else {
                self::assertStringNotContainsString('>Create</a>', $html);
            }
            if ($screen->editable()) {
                self::assertContains('/monitor/' . $screen->legacyScript() . '?' . http_build_query($screen->editQuery(7)), $links);
            } else {
                self::assertStringNotContainsString('class="linkEditMain"', $html);
            }
            if ($screen->legacyScript() !== 'utilities.php') {
                self::assertContains('/monitor/' . $screen->legacyScript() . '?' . http_build_query($screen->legacyQuery() + ['filter' => 'Router', 'rows' => '10']), $links);
            } else {
                // utilities.php only forwards to these lists now, so no link leads back to it.
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                self::assertStringNotContainsString('utilities.php', $html);
            }
        }
        self::assertSame(array_merge(...array_map(static fn(ListScreen $screen): array => [$screen, $screen], ListScreen::cases())), $this->authorized);
    }

    public function testSnmpOptionSetsAreSelectedForTheSymfonyBulkActions(): void
    {
        $this->empty = true;
        $empty = new \DOMDocument();
        self::assertTrue(@$empty->loadHTML((string) $this->get(ListScreen::SnmpOptions)->getContent()));
        self::assertSame((string) (count(ListScreen::SnmpOptions->columns()) + 1), (new \DOMXPath($empty))->query('//table[@id="administration-list"]/tbody/tr/td')->item(0)?->getAttribute('colspan'));
        $this->empty = false;

        // A subdirectory installation: every generated link stays below its front controller.
        $server = ['SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/srv/monitor/app.php'];
        $response = $this->kernel->handle(Request::create('/monitor/app.php/automation/snmp-options?rows=5000', server: $server));
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML($html));
        $xpath = new \DOMXPath($dom);
        // CSP: no inline script and no event handler attribute.
        self::assertSame(0, $xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length);
        $form = $xpath->query('//form[.//table[@id="administration-list"]]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        // The selection only opens a confirmation page, so it is a GET form without a token.
        self::assertSame(['get', '/monitor/app.php/automation/snmp-options/actions/delete'], [strtolower($form->getAttribute('method')), $form->getAttribute('action')]);
        self::assertSame(0, $xpath->query('.//input[@type="hidden"]', $form)->length);
        $buttons = $xpath->query('.//button[@type="submit"]', $form);
        self::assertSame(['Delete selected', 'Duplicate selected'], array_map(static fn(\DOMNode $button): string => trim((string) $button->textContent), iterator_to_array($buttons)));
        self::assertSame('/monitor/app.php/automation/snmp-options/actions/duplicate', $buttons->item(1)?->attributes?->getNamedItem('formaction')?->nodeValue);
        // Every row of the largest page can be ticked; the action route enforces the limit the page states.
        $boxes = $xpath->query('.//tbody//input[@type="checkbox"][@name="ids[]"][@value="7"][not(@disabled)]', $form);
        self::assertSame(5000, $boxes->length);
        self::assertSame('Select Router <img src=x onerror=alert(1)>', $boxes->item(0)?->attributes?->getNamedItem('aria-label')?->nodeValue);
        self::assertStringContainsString('Select up to 100 rows at a time.', $html);
        self::assertSame(5000, $xpath->query('//a[@class="linkEditMain"][@href="/monitor/app.php/automation/snmp-options/7/edit"]')->length);
        self::assertSame(1, $xpath->query('//a[@href="/monitor/app.php/automation/snmp-options/new"]')->length);
        // Sorting and paging keep working from inside the selection form.
        self::assertStringStartsWith('/monitor/app.php/automation/snmp-options?', (string) $xpath->query('.//th/a', $form)->item(0)?->attributes?->getNamedItem('href')?->nodeValue);

        foreach (['graph-rules' => 'automation_graph_rules.php', 'tree-rules' => 'automation_tree_rules.php'] as $screen => $script) {
            $rules = new \DOMDocument();
            self::assertTrue(@$rules->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/automation/' . $screen . '?rows=5000', server: $server))->getContent()));
            $rulesPath = new \DOMXPath($rules);
            self::assertSame(0, $rulesPath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length);
            $form = $rulesPath->query('//form[.//table[@id="administration-list"]]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $form);
            self::assertSame(['get', '/monitor/app.php/automation/' . $screen . '/actions/delete'], [strtolower($form->getAttribute('method')), $form->getAttribute('action')]);
            self::assertSame(0, $rulesPath->query('.//input[@type="hidden"]', $form)->length);
            $buttons = $rulesPath->query('.//button[@type="submit"]', $form);
            self::assertSame(['Delete selected', 'Duplicate selected', 'Enable selected', 'Disable selected'], array_map(static fn(\DOMNode $button): string => trim((string) $button->textContent), iterator_to_array($buttons)));
            self::assertSame(
                ['', '/monitor/app.php/automation/' . $screen . '/actions/duplicate', '/monitor/app.php/automation/' . $screen . '/actions/enable', '/monitor/app.php/automation/' . $screen . '/actions/disable'],
                array_map(static fn(\DOMElement $button): string => $button->getAttribute('formaction'), iterator_to_array($buttons))
            );
            self::assertSame(5000, $rulesPath->query('.//tbody//input[@type="checkbox"][@name="ids[]"][@value="7"][not(@disabled)]', $form)->length);
            self::assertSame('Select up to 100 rows at a time.', trim((string) $rulesPath->query('//p[@id="administration-list-selection"]')->item(0)?->textContent));
            // The name still opens the criteria editor on the PHP page, below the installation path.
            self::assertSame(5000, $rulesPath->query('//a[@class="linkEditMain"][@href="/monitor/' . $script . '?action=edit&id=7"]')->length);
            self::assertSame(1, $rulesPath->query('//a[@href="/monitor/app.php/automation/' . $screen . '/new"]')->length);
        }

        $networks = new \DOMDocument();
        self::assertTrue(@$networks->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/automation/networks?rows=5000', server: $server))->getContent()));
        $networksPath = new \DOMXPath($networks);
        $form = $networksPath->query('//form[.//table[@id="administration-list"]]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        self::assertSame(['get', '/monitor/app.php/automation/networks/actions/delete'], [strtolower($form->getAttribute('method')), $form->getAttribute('action')]);
        $buttons = $networksPath->query('.//button[@type="submit"]', $form);
        self::assertSame(
            ['Delete selected', 'Disable selected', 'Enable selected', 'Discover selected now', 'Cancel discovery of selected'],
            array_map(static fn(\DOMNode $button): string => trim((string) $button->textContent), iterator_to_array($buttons))
        );
        self::assertSame(
            ['', '/monitor/app.php/automation/networks/actions/disable', '/monitor/app.php/automation/networks/actions/enable', '/monitor/app.php/automation/networks/actions/discover', '/monitor/app.php/automation/networks/actions/cancel'],
            array_map(static fn(\DOMElement $button): string => $button->getAttribute('formaction'), iterator_to_array($buttons))
        );
        self::assertSame(5000, $networksPath->query('.//tbody//input[@type="checkbox"][@name="ids[]"][not(@disabled)]', $form)->length);
        self::assertSame(1, $networksPath->query('//a[@href="/monitor/app.php/automation/networks/new"]')->length);

        $devices = new \DOMDocument();
        self::assertTrue(@$devices->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/automation/discovered-devices?rows=5000', server: $server))->getContent()));
        $devicesPath = new \DOMXPath($devices);
        $form = $devicesPath->query('//form[.//table[@id="administration-list"]]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        self::assertSame(['get', '/monitor/app.php/automation/discovered-devices/actions/delete'], [strtolower($form->getAttribute('method')), $form->getAttribute('action')]);
        $buttons = $devicesPath->query('.//button[@type="submit"]', $form);
        self::assertSame(['Delete selected', 'Add selected as Devices'], array_map(static fn(\DOMNode $button): string => trim((string) $button->textContent), iterator_to_array($buttons)));
        self::assertSame(['', '/monitor/app.php/automation/discovered-devices/actions/add'], array_map(static fn(\DOMElement $button): string => $button->getAttribute('formaction'), iterator_to_array($buttons)));
        self::assertSame(5000, $devicesPath->query('.//tbody//input[@type="checkbox"][@name="ids[]"][not(@disabled)]', $form)->length);
        self::assertSame(1, $devicesPath->query('//a[@href="/monitor/app.php/automation/discovered-devices/purge"]')->length);

        $other = (string) $this->get(ListScreen::DeviceTemplates)->getContent();
        self::assertStringNotContainsString('type="checkbox"', $other);
        self::assertStringNotContainsString('Delete selected', $other);
        self::assertStringContainsString('Changes and advanced filters use the existing administration forms.', $other);
        self::assertStringNotContainsString('Changes and advanced filters use the existing administration forms.', $html);
    }

    public function testTreesAreSelectedForTheSymfonyActionsAndMovedInDisplayOrder(): void
    {
        $server = ['SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/srv/monitor/app.php'];
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/graphing/trees?rows=10', server: $server))->getContent()));
        $xpath = new \DOMXPath($dom);
        self::assertSame(0, $xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length);
        $form = $xpath->query('//form[.//table[@id="administration-list"]]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        self::assertSame(['get', '/monitor/app.php/graphing/trees/actions/delete'], [strtolower($form->getAttribute('method')), $form->getAttribute('action')]);
        $buttons = $xpath->query('./p/following-sibling::button[@type="submit"] | ./button[@type="submit"]', $form);
        self::assertSame(['Delete selected', 'Publish selected', 'Un-publish selected', 'Un-lock selected'], array_map(static fn(\DOMNode $button): string => trim((string) $button->textContent), iterator_to_array($buttons)));
        self::assertSame(10, $xpath->query('.//tbody//input[@type="checkbox"][@name="ids[]"][@value="7"]', $form)->length);
        self::assertSame(10, $xpath->query('//a[@class="linkEditMain"][@href="/monitor/app.php/graphing/trees/7/edit"]')->length);
        self::assertSame(1, $xpath->query('//a[@href="/monitor/app.php/graphing/trees/new"]')->length);
        // The default order is the display order, so each row has its arrows; the first row of the first page cannot move up.
        $arrows = $xpath->query('.//tbody//button[@form]', $form);
        self::assertSame(19, $arrows->length);
        self::assertSame('tree-move-7-down', $arrows->item(0) instanceof \DOMElement ? $arrows->item(0)->getAttribute('form') : null);
        $moves = $xpath->query('//form[@id="tree-move-7-up"][@method="post"][@hidden]');
        self::assertSame('/monitor/app.php/graphing/trees/7/move/up', $moves->item(0) instanceof \DOMElement ? $moves->item(0)->getAttribute('action') : null);
        self::assertSame(['graph_tree_order[_token]', 'graph_tree_order[sequence]'], array_map(static fn(\DOMElement $input): string => $input->getAttribute('name'), iterator_to_array($xpath->query('.//input', $moves->item(0)))));
        self::assertSame('example <script>alert(1)</script>', $xpath->query('.//input[@name="graph_tree_order[sequence]"]', $moves->item(0))->item(0)?->attributes?->getNamedItem('value')?->nodeValue);
        foreach (['asc' => 'Sort Trees Ascending', 'desc' => 'Sort Trees Descending'] as $direction => $label) {
            self::assertSame($label, trim((string) $xpath->query('//form[@method="post"][@action="/monitor/app.php/graphing/trees/sort/' . $direction . '"]/button')->item(0)?->textContent));
        }
        // Another order, or a later page, changes which arrows appear.
        $sorted = (string) $this->get(ListScreen::Trees, '?sort_column=name&sort_direction=ASC')->getContent();
        self::assertStringNotContainsString('tree-move-', $sorted);
        self::assertStringContainsString('Publish selected', $sorted);
        $later = new \DOMDocument();
        self::assertTrue(@$later->loadHTML((string) $this->get(ListScreen::Trees, '?rows=10&page=2')->getContent()));
        self::assertSame(20, (new \DOMXPath($later))->query('//tbody//button[@form]')->length);
    }

    public function testAuthorizationPrecedesParsingAndCatalogAccess(): void
    {
        foreach ([null, new Actor(42, 'operator')] as $actor) {
            $this->actor = $actor;
            $this->denied = $actor !== null;
            foreach (ListScreen::cases() as $screen) {
                self::assertSame($actor === null ? 401 : 403, $this->get($screen, '?filter[]=x')->getStatusCode());
            }
        }
        self::assertSame(0, $this->reads);
    }

    public function testMalformedFiltersNeverReachACatalog(): void
    {
        foreach (['filter[]=x', 'rows=0', 'rows=-2', 'rows=01', 'rows=1e2', 'rows=5001', 'page=0', 'page=1e2', 'page=1.5', 'page=100000', 'page=01', 'sort_column=password', 'sort_direction=desc', 'action=delete', 'filter=%00', 'filter=' . str_repeat('a', 256)] as $query) {
            foreach (ListScreen::cases() as $screen) {
                self::assertSame(400, $this->get($screen, '?' . $query)->getStatusCode(), $screen->value . ': ' . $query);
            }
        }
        self::assertSame(0, $this->reads);
    }

    public function testHeadAndPostAndEmptyAndFailureOutcomes(): void
    {
        foreach (ListScreen::cases() as $screen) {
            $path = substr($screen->path(), 7);
            self::assertSame('', $this->kernel->handle(Request::create($path, 'HEAD'))->getContent());
            self::assertSame(405, $this->kernel->handle(Request::create($path, 'POST', ['action' => 'delete']))->getStatusCode());
        }
        self::assertSame(count(ListScreen::cases()), $this->reads);
        $this->empty = true;
        $html = (string) $this->get(ListScreen::DataQueries)->getContent();
        self::assertStringContainsString('No records found.', $html);
        self::assertStringNotContainsString('rel="next"', $html);
        $this->failure = true;
        $response = $this->get(ListScreen::SnmpOptions);
        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString('credentials', (string) $response->getContent());
    }

    public function testAllRoutesSelectAndRenderTheUserLocale(): void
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
        foreach (ListScreen::cases() as $screen) {
            $request = Request::create(substr($screen->path(), 7), cookies: ['Cacti' => 'fixture']);
            $response = $this->kernel->handle($request);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('fr', $request->getLocale());
            if ($screen === ListScreen::DiscoveredDevices) {
                self::assertStringNotContainsString('Actions groupées et filtres avancés', (string) $response->getContent());
                self::assertStringContainsString('Ajouter la sélection comme appareils', (string) $response->getContent());
                self::assertStringContainsString('Purger', (string) $response->getContent());
            } elseif ($screen === ListScreen::Networks) {
                self::assertStringNotContainsString('Actions groupées et filtres avancés', (string) $response->getContent());
                self::assertStringContainsString('Découvrir la sélection maintenant', (string) $response->getContent());
                self::assertStringContainsString('Sélectionnez jusqu’à 100 lignes à la fois.', (string) $response->getContent());
            } elseif (in_array($screen, [ListScreen::SnmpOptions, ListScreen::GraphRules, ListScreen::TreeRules, ListScreen::DataQueries], true)) {
                self::assertStringNotContainsString('Actions groupées et filtres avancés', (string) $response->getContent());
                self::assertStringContainsString('Dupliquer la sélection', (string) $response->getContent());
                self::assertStringContainsString('Sélectionnez jusqu’à 100 lignes à la fois.', (string) $response->getContent());
                self::assertStringContainsString('aria-label="Sélectionner Router &lt;img', (string) $response->getContent());
            } elseif ($screen === ListScreen::Trees) {
                self::assertStringNotContainsString('Actions groupées et filtres avancés', (string) $response->getContent());
                self::assertStringContainsString('Publier la sélection', (string) $response->getContent());
                self::assertStringContainsString('Sélectionnez jusqu’à 100 lignes à la fois.', (string) $response->getContent());
                self::assertStringContainsString('aria-label="Sélectionner Router &lt;img', (string) $response->getContent());
            } elseif ($screen->legacyScript() !== 'utilities.php') {
                self::assertStringContainsString('Actions groupées et filtres avancés', (string) $response->getContent());
            }
            if ($screen->creatable()) {
                self::assertStringContainsString('Créer', (string) $response->getContent());
            } else {
                self::assertStringNotContainsString('>Créer</a>', (string) $response->getContent());
            }
        }
    }

    public function testAbsentAndDefaultRowsUseTheConfiguredPageSize(): void
    {
        foreach (['', '?rows=-1'] as $query) {
            $response = $this->get(ListScreen::DataQueries, $query);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(40, $this->lastFilters?->rows);
            $dom = new \DOMDocument();
            self::assertTrue(@$dom->loadHTML((string) $response->getContent()));
            $xpath = new \DOMXPath($dom);
            self::assertSame(40, $xpath->query('//table[@id="administration-list"]/tbody/tr')->length);
            $selected = $xpath->query('//select[@name="rows"]/option[@selected]')->item(0);
            self::assertSame('-1', $selected?->getAttribute('value'));
            self::assertSame('Default (40)', trim((string) $selected?->textContent));
            // Pagination keeps asking for the configured size.
            self::assertStringContainsString('rows=-1', $xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href'));
            self::assertSame('/data-collection/queries/actions/delete', $xpath->query('//form[@aria-describedby="administration-list-selection"]')->item(0)?->getAttribute('action'));
        }
        self::assertSame(200, $this->get(ListScreen::DataQueries, '?rows=5000')->getStatusCode());
        self::assertSame(5000, $this->lastFilters?->rows);
    }

    public function testNetworkCountsAreGroupedAndRuntimeIsRounded(): void
    {
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $this->get(ListScreen::Networks, '?rows=10')->getContent()));
        $xpath = new \DOMXPath($dom);
        $columns = array_keys(ListScreen::Networks->columns());
        // The first cell holds the row's selection checkbox.
        $cells = array_map(static fn(\DOMNode $cell): string => trim($cell->textContent), iterator_to_array($xpath->query('//table[@id="administration-list"]/tbody/tr[1]/td[not(.//input[@type="checkbox"])]')));
        $row = array_combine($columns, $cells);
        self::assertSame('65,536', $row['total_ips']);
        self::assertSame('1,234', $row['up_hosts']);
        self::assertSame('1,000', $row['pending']);
        self::assertSame('0', $row['snmp_hosts']);
        self::assertSame('12.35', $row['last_runtime']);
    }

    private function get(ListScreen $screen, string $query = ''): Response
    {
        return $this->kernel->handle(Request::create(substr($screen->path(), 7) . $query));
    }
}
