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
use Kadupul\Navigation\Application\Port\ListPreferences;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Application\Query\ViewAdministrationList;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\AdministrationCatalog;
use Kadupul\Navigation\Contract\AdministrationFilterChoices;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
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
    private ListPageSize $pageSize;
    private int $defaultHasReads = 0;
    private bool $defaultHas = false;
    private int $choiceReads = 0;
    /** @var array<string, array<string, string>> remembered filters by list, as the preference table keeps them */
    private array $remembered = [];
    private int $preferenceLoads = 0;
    /** @var list<array{string, array<string, string>}> */
    private array $preferenceSaves = [];
    private bool $preferenceFailure = false;
    /** @var array<string, array<string, string>> */
    private array $choices = [];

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
        $catalog = $this->createMockForIntersectionOfInterfaces([AdministrationCatalog::class, AdministrationFilterChoices::class]);
        $catalog->method('supports')->willReturn(true);
        $catalog->method('choices')->willReturnCallback(function (): array {
            ++$this->choiceReads;

            return $this->choices;
        });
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
        $pageSize->method('defaultHasItems')->willReturnCallback(function (): bool {
            ++$this->defaultHasReads;

            return $this->defaultHas;
        });
        $this->pageSize = $pageSize;
        $container->set(ViewAdministrationList::class, new ViewAdministrationList([$catalog], $access, $pageSize, $this->preferences()));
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
            $native = in_array($screen, [ListScreen::SnmpOptions, ListScreen::GraphRules, ListScreen::TreeRules, ListScreen::NotificationReceivers, ListScreen::Collectors, ListScreen::DataQueries, ListScreen::Trees, ListScreen::Networks, ListScreen::DeviceTemplates, ListScreen::DataTemplates, ListScreen::AggregateTemplates, ListScreen::GraphTemplates, ListScreen::DiscoveredDevices, ListScreen::UserDomains, ListScreen::Users, ListScreen::UserGroups], true);
            self::assertSame(count($screen->columns()) + ($native ? 1 : 0), $xpath->query('//table[@id="administration-list"]/thead/tr/th[@scope="col"]')->length);
            // The usage switch is a checkbox of the filter form on the three template lists that have one.
            self::assertSame(($native ? 10 : 0) + (in_array($screen, [ListScreen::DeviceTemplates, ListScreen::AggregateTemplates, ListScreen::GraphTemplates], true) ? 1 : 0), $xpath->query('//input[@type="checkbox"]')->length);
            self::assertSame(1, $xpath->query('//a[@rel="next"]')->length);
            self::assertStringContainsString('filter=Router', $xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href'));
            // Only the tree list posts: its two Sort Trees buttons. Out of display order it has no move arrows.
            self::assertSame($screen === ListScreen::Trees ? 2 : 0, $xpath->query('//form[translate(@method,"POST","post")="post"]')->length);
            $links = array_map(static fn(\DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($xpath->query('//a')));
            if (in_array($screen, [ListScreen::GraphRules, ListScreen::TreeRules], true)) {
                self::assertContains('/automation/' . $screen->value . '/new', $links);
                self::assertContains('/automation/' . $screen->value . '/7/edit', $links);
                self::assertStringNotContainsString($screen->legacyScript(), $html);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                continue;
            }
            if ($screen === ListScreen::NotificationReceivers) {
                self::assertContains('/utilities/notification-receivers/new', $links);
                self::assertContains('/utilities/notification-receivers/7/edit', $links);
            }
            if ($screen === ListScreen::Collectors) {
                // Collectors register themselves, so there is no Create link.
                self::assertContains('/data-collection/collectors/7/edit', $links);
                self::assertStringNotContainsString('>Create</a>', $html);
            }
            if (in_array($screen, [ListScreen::NotificationReceivers, ListScreen::Collectors], true)) {
                self::assertStringNotContainsString($screen->legacyScript(), $html);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                continue;
            }
            if ($screen === ListScreen::DeviceTemplates) {
                // The editor and the bulk actions are Symfony routes; host_templates.php only forwards.
                self::assertContains('/templates/devices/new', $links);
                self::assertContains('/templates/devices/7/edit', $links);
                self::assertStringNotContainsString('host_templates.php', $html);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                foreach (['delete', 'duplicate', 'sync'] as $operation) {
                    self::assertStringContainsString('/templates/devices/actions/' . $operation, $html);
                }
                self::assertStringContainsString('Select up to 100 rows at a time.', $html);
                continue;
            }
            if ($screen === ListScreen::GraphTemplates) {
                // The editor and every bulk action are Symfony routes; graph_templates.php is not linked.
                self::assertContains('/templates/graphs/new', $links);
                self::assertContains('/templates/graphs/7/edit', $links);
                self::assertStringNotContainsString('graph_templates.php', $html);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                foreach (['delete', 'duplicate', 'resize', 'sync', 'quick-sync'] as $operation) {
                    self::assertStringContainsString('/templates/graphs/actions/' . $operation, $html, $operation);
                }
                self::assertStringContainsString('Select up to 100 rows at a time.', $html);
                self::assertStringNotContainsString('Changes use the existing administration forms.', $html);
                continue;
            }
            if ($screen === ListScreen::DataTemplates) {
                self::assertContains('/templates/data-sources/new', $links);
                self::assertContains('/templates/data-sources/7/edit', $links);
                self::assertStringNotContainsString('data_templates.php', $html);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                foreach (['delete', 'duplicate', 'change-profile'] as $operation) {
                    self::assertStringContainsString('/templates/data-sources/actions/' . $operation, $html, $operation);
                }
                self::assertStringContainsString('Select up to 100 rows at a time.', $html);
                self::assertStringNotContainsString('Changes use the existing administration forms.', $html);
                continue;
            }
            if ($screen === ListScreen::AggregateTemplates) {
                // The editor and Delete are Symfony routes; aggregate_templates.php is not linked.
                self::assertContains('/templates/aggregates/new', $links);
                self::assertContains('/templates/aggregates/7/edit', $links);
                self::assertStringNotContainsString('aggregate_templates.php', $html);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                self::assertStringContainsString('/templates/aggregates/actions/delete', $html);
                self::assertStringNotContainsString('/templates/aggregates/actions/duplicate', $html);
                self::assertStringContainsString('Select up to 100 rows at a time.', $html);
                self::assertStringNotContainsString('Changes use the existing administration forms.', $html);
                self::assertStringNotContainsString('advanced filters', $html);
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
            if ($screen === ListScreen::Users) {
                self::assertContains('/administration/users/new', $links);
                self::assertContains('/administration/users/7/edit', $links);
                self::assertStringNotContainsString($screen->legacyScript(), $html);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                foreach (['delete', 'copy', 'enable', 'disable', 'batch-copy'] as $operation) {
                    self::assertStringContainsString('/administration/users/actions/' . $operation, $html, $operation);
                }
                self::assertStringContainsString('Select up to 100 rows at a time.', $html);
                continue;
            }
            if ($screen === ListScreen::UserGroups) {
                self::assertContains('/administration/user-groups/new', $links);
                self::assertContains('/administration/user-groups/7/edit', $links);
                self::assertStringNotContainsString($screen->legacyScript(), $html);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                foreach (['delete', 'copy', 'enable', 'disable'] as $operation) {
                    self::assertStringContainsString('/administration/user-groups/actions/' . $operation, $html, $operation);
                }
                self::assertStringContainsString('Select up to 100 rows at a time.', $html);
                continue;
            }
            if ($screen === ListScreen::UserDomains) {
                self::assertContains('/administration/domains/new', $links);
                self::assertContains('/administration/domains/7/edit', $links);
                self::assertStringNotContainsString($screen->legacyScript(), $html);
                self::assertStringNotContainsString('Bulk actions and advanced filters', $html);
                foreach (['delete', 'disable', 'enable', 'make-default', 'duplicate'] as $operation) {
                    self::assertStringContainsString('/administration/domains/actions/' . $operation, $html, $operation);
                }
                self::assertStringContainsString('Select up to 100 rows at a time.', $html);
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

        foreach (['graph-rules', 'tree-rules'] as $screen) {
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
            self::assertSame(5000, $rulesPath->query('//a[@class="linkEditMain"][@href="/monitor/app.php/automation/' . $screen . '/7/edit"]')->length);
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

        $users = new \DOMDocument();
        self::assertTrue(@$users->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/administration/users?rows=5000', server: $server))->getContent()));
        $usersPath = new \DOMXPath($users);
        $form = $usersPath->query('//form[.//table[@id="administration-list"]]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        self::assertSame(['get', '/monitor/app.php/administration/users/actions/delete'], [strtolower($form->getAttribute('method')), $form->getAttribute('action')]);
        self::assertSame(1, $usersPath->query('//a[@href="/monitor/app.php/administration/users/new"]')->length);

        $groups = new \DOMDocument();
        self::assertTrue(@$groups->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/administration/user-groups?rows=5000', server: $server))->getContent()));
        $groupsPath = new \DOMXPath($groups);
        $form = $groupsPath->query('//form[.//table[@id="administration-list"]]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        self::assertSame(['get', '/monitor/app.php/administration/user-groups/actions/delete'], [strtolower($form->getAttribute('method')), $form->getAttribute('action')]);
        self::assertSame(1, $groupsPath->query('//a[@href="/monitor/app.php/administration/user-groups/new"]')->length);

        // A list whose changes are still the PHP forms.
        $other = (string) $this->get(ListScreen::RrdCandidates)->getContent();
        self::assertStringNotContainsString('type="checkbox"', $other);
        self::assertStringNotContainsString('Delete selected', $other);
        self::assertStringContainsString('Changes and advanced filters use the existing administration forms.', $other);
        self::assertStringNotContainsString('Changes and advanced filters use the existing administration forms.', $html);
    }

    public function testDeviceTemplateFiltersReachTheCatalogAndStayOnTheLinks(): void
    {
        $this->choices = ['graph_template' => ['3' => 'Traffic <b>', '9' => 'CPU']];
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $this->get(ListScreen::DeviceTemplates, '?class=router&graph_template=3&has_hosts=true&rows=10')->getContent()));
        $xpath = new \DOMXPath($dom);
        self::assertSame(['class' => 'router', 'graph_template' => '3', 'has_hosts' => 'true'], $this->lastFilters?->extra);
        self::assertSame('router', $xpath->query('//select[@name="class"]/option[@selected]')->item(0)?->getAttribute('value'));
        self::assertSame('3', $xpath->query('//select[@name="graph_template"]/option[@selected]')->item(0)?->getAttribute('value'));
        self::assertSame(['-1', '3', '9'], array_map(static fn(\DOMElement $option): string => $option->getAttribute('value'), iterator_to_array($xpath->query('//select[@name="graph_template"]/option'))));
        self::assertSame('Traffic <b>', $xpath->query('//select[@name="graph_template"]/option[@value="3"]')->item(0)?->textContent);
        self::assertSame(1, $xpath->query('//input[@id="has_hosts"][@type="checkbox"][@checked]')->length);
        self::assertSame(1, $xpath->query('//form[@class="filterTable"]//input[@type="hidden"][@name="has_hosts"][@value="false"]')->length);
        // The paging and sort links carry the filters, so a page or sort click does not widen the list.
        foreach (['//a[@rel="next"]', '//th/a'] as $query) {
            $href = (string) $xpath->query($query)->item(0)?->getAttribute('href');
            self::assertStringContainsString('class=router&graph_template=3&has_hosts=true', $href, $query);
        }
        // The class choice narrows the graph templates offered, and there is one choice read.
        self::assertSame(1, $this->choiceReads);
        // A chosen graph template outside the offered choices is still shown as selected.
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $this->get(ListScreen::DeviceTemplates, '?graph_template=77')->getContent()));
        self::assertSame('77', (new \DOMXPath($dom))->query('//select[@name="graph_template"]/option[@selected]')->item(0)?->getAttribute('value'));
    }

    public function testTheUsageSwitchFollowsTheConfiguredDefaultUntilItIsSubmitted(): void
    {
        $checked = fn(string $query): int => (function () use ($query): int {
            $dom = new \DOMDocument();
            @$dom->loadHTML((string) $this->get(ListScreen::DeviceTemplates, $query)->getContent());

            return (new \DOMXPath($dom))->query('//input[@id="has_hosts"][@checked]')->length;
        })();
        self::assertSame(0, $checked(''));
        $this->defaultHas = true;
        self::assertSame(1, $checked(''));
        self::assertSame('true', $this->lastFilters?->extra['has_hosts']);
        self::assertSame(0, $checked('?has_hosts=false'));
        self::assertSame(['class' => '-1', 'graph_template' => '-1', 'has_hosts' => 'false'], $this->lastFilters?->extra);
    }

    public function testOtherListsKeepTheirFiltersAndTheirQueryCount(): void
    {
        foreach (ListScreen::cases() as $screen) {
            if ($screen->extraFilters() !== []) {
                continue;
            }
            $this->defaultHasReads = 0;
            self::assertSame(200, $this->get($screen)->getStatusCode(), $screen->value);
            self::assertSame([], $this->lastFilters?->extra, $screen->value);
            self::assertSame(0, $this->defaultHasReads, $screen->value);
            self::assertSame(['filter', 'rows', 'page', 'sort_column', 'sort_direction'], array_keys($this->lastFilters?->query() ?? []), $screen->value);
            foreach (['class=router', 'graph_template=3', 'has_hosts=true', 'has_graphs=true'] as $query) {
                self::assertSame(400, $this->get($screen, '?' . $query)->getStatusCode(), $screen->value . ' ' . $query);
            }
        }
        $this->get(ListScreen::DeviceTemplates);
        self::assertSame(1, $this->defaultHasReads);
    }

    public function testUserFiltersReachTheCatalogStayOnTheLinksAndAreRemembered(): void
    {
        $this->choices = ['group' => [5 => 'Operators <b>']];
        $chosen = function (string $query): array {
            $dom = new \DOMDocument();
            self::assertTrue(@$dom->loadHTML((string) $this->get(ListScreen::Users, $query)->getContent()));
            $xpath = new \DOMXPath($dom);
            $selected = [];
            foreach (['group', 'login', 'realm'] as $name) {
                self::assertSame(1, $xpath->query('//label[@for="' . $name . '"]')->length);
                $options = $xpath->query('//select[@id="' . $name . '"]/option[@selected]');
                self::assertSame(1, $options->length, $name);
                $selected[$name] = [$options->item(0)->getAttribute('value'), $options->item(0)->textContent];
            }
            $selected['sort'] = $xpath->query('//th/a')->item(0)?->getAttribute('href');

            return $selected;
        };
        self::assertSame([['-1', 'All'], ['0', 'All'], ['-1', 'All']], array_values(array_slice($chosen(''), 0, 3)));
        self::assertSame([], $this->preferenceSaves);
        $selected = $chosen('?group=5&login=4&realm=0');
        self::assertSame([['5', 'Operators <b>'], ['4', '> 2 Months Ago'], ['0', 'Local']], array_values(array_slice($selected, 0, 3)));
        self::assertStringContainsString('group=5&login=4&realm=0', (string) $selected['sort']);
        self::assertSame(['group' => '5', 'login' => '4', 'realm' => '0'], $this->lastFilters?->extra);
        // As on the old page, coming back to the list keeps the choice until it is cleared. A group deleted since is still shown as chosen.
        $this->choices = ['group' => []];
        self::assertSame([['5', '5'], ['4', '> 2 Months Ago'], ['0', 'Local']], array_values(array_slice($chosen(''), 0, 3)));
        self::assertSame([['-1', 'All'], ['0', 'All'], ['-1', 'All']], array_values(array_slice($chosen('?clear=1'), 0, 3)));

        $reads = $this->reads;
        foreach (['group=0', 'group=05', 'group[]=5', 'login=7', 'login=', 'login[]=1', 'realm=1', 'realm=5', 'realm=0%20OR%201', 'realm[]=0', 'class=router'] as $query) {
            self::assertSame(400, $this->get(ListScreen::Users, '?' . $query)->getStatusCode(), $query);
        }
        self::assertSame($reads, $this->reads);
    }

    #[DataProvider('hasGraphsScreens')]
    public function testTemplateListsKeepTheHasGraphsSwitchAndRememberIt(ListScreen $screen, string $path): void
    {
        $checked = function (string $query) use ($screen): int {
            $dom = new \DOMDocument();
            @$dom->loadHTML((string) $this->get($screen, $query)->getContent());

            return (new \DOMXPath($dom))->query('//input[@id="has_graphs"][@type="checkbox"][@checked]')->length;
        };
        // Starts from the configured default until a choice is made; the hidden false keeps an unchecked box unchecked.
        self::assertSame(0, $checked(''));
        $this->defaultHas = true;
        self::assertSame(1, $checked(''));
        self::assertSame(['has_graphs' => 'true'], $this->lastFilters?->extra);
        $dom = new \DOMDocument();
        @$dom->loadHTML((string) $this->get($screen, '?has_graphs=false')->getContent());
        $xpath = new \DOMXPath($dom);
        self::assertSame(1, $xpath->query('//form[@class="filterTable"]//input[@type="hidden"][@name="has_graphs"][@value="false"]')->length);
        self::assertSame('Has Graphs', trim($xpath->query('//label[@for="has_graphs"]')->item(0)?->textContent ?? ''));
        self::assertSame($path . '?clear=1', $xpath->query('//form[@class="filterTable"]/a')->item(0)?->getAttribute('href'));
        // Paging and sorting keep it, and it is remembered per user like the device template filters.
        self::assertStringContainsString('has_graphs=false', (string) $xpath->query('//th/a')->item(0)?->getAttribute('href'));
        self::assertSame([[$screen->value, ['filter' => '', 'rows' => '-1', 'page' => '1', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'has_graphs' => 'false']]], $this->preferenceSaves);
        $this->defaultHas = false;
        $this->get($screen);
        self::assertSame('false', $this->lastFilters?->extra['has_graphs']);
        foreach (['has_graphs=1', 'has_graphs=TRUE', 'has_graphs[]=true', 'has_hosts=true'] as $query) {
            self::assertSame(400, $this->get($screen, '?' . $query)->getStatusCode(), $query);
        }
        // The lists remember separately.
        self::assertArrayNotHasKey('device-templates', $this->remembered);
    }

    /** @return iterable<string, array{ListScreen, string}> */
    public static function hasGraphsScreens(): iterable
    {
        yield 'aggregate templates' => [ListScreen::AggregateTemplates, '/templates/aggregates'];
        yield 'graph templates' => [ListScreen::GraphTemplates, '/templates/graphs'];
    }

    public function testAVisitWithoutParametersRestoresTheRememberedDeviceTemplateFilters(): void
    {
        $this->remembered['device-templates'] = ['filter' => 'Edge', 'rows' => '50', 'page' => '2', 'sort_column' => 'hosts', 'sort_direction' => 'DESC', 'class' => 'router', 'graph_template' => '3', 'has_hosts' => 'true'];
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $this->get(ListScreen::DeviceTemplates)->getContent()));
        $xpath = new \DOMXPath($dom);
        self::assertSame($this->remembered['device-templates'], $this->lastFilters?->query());
        self::assertSame('Edge', $xpath->query('//input[@id="filter"]')->item(0)?->getAttribute('value'));
        self::assertSame('router', $xpath->query('//select[@name="class"]/option[@selected]')->item(0)?->getAttribute('value'));
        self::assertSame(1, $xpath->query('//input[@id="has_hosts"][@checked]')->length);
        // Opening the list is not a choice: nothing is written back.
        self::assertSame([], $this->preferenceSaves);
    }

    public function testExplicitDeviceTemplateParametersOverrideAndAreRemembered(): void
    {
        $this->remembered['device-templates'] = ['filter' => 'Edge', 'rows' => '50', 'class' => 'router', 'has_hosts' => 'true'];
        self::assertSame(200, $this->get(ListScreen::DeviceTemplates, '?class=switch&page=3')->getStatusCode());
        // Named values win; the ones the request leaves out keep their remembered value.
        $expected = ['filter' => 'Edge', 'rows' => '50', 'page' => '3', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'class' => 'switch', 'graph_template' => '-1', 'has_hosts' => 'true'];
        self::assertSame($expected, $this->lastFilters?->query());
        self::assertSame([['device-templates', $expected]], $this->preferenceSaves);
        // The next bare visit restores what was just chosen.
        $this->get(ListScreen::DeviceTemplates);
        self::assertSame($expected, $this->lastFilters?->query());
        self::assertCount(1, $this->preferenceSaves);
    }

    public function testAChangedFilterStartsAtPageOneInsteadOfTheRememberedPage(): void
    {
        $this->remembered['device-templates'] = ['filter' => 'Edge', 'page' => '5', 'rows' => '50'];
        $this->get(ListScreen::DeviceTemplates, '?filter=Core');
        self::assertSame(['Core', '1', '50'], [$this->lastFilters?->filter, (string) $this->lastFilters?->page, (string) $this->lastFilters?->rows]);
        self::assertSame('1', $this->remembered['device-templates']['page']);
        // A bare visit still reopens the page the user was on.
        $this->remembered['device-templates']['page'] = '5';
        $this->get(ListScreen::DeviceTemplates);
        self::assertSame(5, $this->lastFilters?->page);
    }

    public function testAHeadRequestReadsTheRememberedFiltersButNeverWritesThem(): void
    {
        $this->remembered['device-templates'] = ['filter' => 'Edge'];
        foreach (['?filter=Core', '?clear=1'] as $query) {
            $response = $this->kernel->handle(Request::create('/templates/devices' . $query, 'HEAD'));
            self::assertSame(200, $response->getStatusCode(), $query);
        }
        self::assertSame([], $this->preferenceSaves);
        self::assertSame(['filter' => 'Edge'], $this->remembered['device-templates']);
    }

    public function testClearForgetsTheRememberedFiltersAndStartsFromTheDefaults(): void
    {
        $this->remembered['device-templates'] = ['filter' => 'Edge', 'class' => 'router', 'has_hosts' => 'true'];
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $this->get(ListScreen::DeviceTemplates, '?clear=1')->getContent()));
        self::assertSame(['filter' => '', 'rows' => '-1', 'page' => '1', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'class' => '-1', 'graph_template' => '-1', 'has_hosts' => 'false'], $this->lastFilters?->query());
        self::assertSame([['device-templates', []]], $this->preferenceSaves);
        self::assertSame(0, $this->preferenceLoads);
        // The Clear link of the rendered page asks for exactly that.
        self::assertSame('/templates/devices?clear=1', (new \DOMXPath($dom))->query('//form[@class="filterTable"]/a')->item(0)?->getAttribute('href'));
        // A later bare visit finds nothing remembered, so the configured usage default decides again.
        $this->defaultHas = true;
        $this->get(ListScreen::DeviceTemplates);
        self::assertSame('true', $this->lastFilters?->extra['has_hosts']);
    }

    public function testAMalformedClearFlagOrOneMixedWithFiltersIsRefusedBeforeAnyRead(): void
    {
        $reads = $this->reads;
        foreach (['clear=0', 'clear=', 'clear[]=1', 'clear=1&filter=x'] as $query) {
            self::assertSame(400, $this->get(ListScreen::DeviceTemplates, '?' . $query)->getStatusCode(), $query);
        }
        self::assertSame($reads, $this->reads);
        self::assertSame([], $this->preferenceSaves);
    }

    public function testAnInvalidExplicitFilterIsNeverRemembered(): void
    {
        self::assertSame(400, $this->get(ListScreen::DeviceTemplates, '?class=Router')->getStatusCode());
        self::assertSame([], $this->preferenceSaves);
    }

    public function testListsWithoutRememberedFiltersNeverTouchThePreferences(): void
    {
        foreach (ListScreen::cases() as $screen) {
            if ($screen->remembersFilters()) {
                continue;
            }
            self::assertSame(200, $this->get($screen, '?filter=x')->getStatusCode(), $screen->value);
            self::assertSame(200, $this->get($screen, '?clear=1')->getStatusCode(), $screen->value);
            self::assertStringNotContainsString('clear=1', (string) $this->get($screen)->getContent(), $screen->value);
        }
        self::assertSame([0, []], [$this->preferenceLoads, $this->preferenceSaves]);
    }

    public function testTheRememberedListCostsOneReadAndAFailedSaveIsAnUnknownOutcome(): void
    {
        $this->get(ListScreen::DeviceTemplates);
        self::assertSame(1, $this->preferenceLoads);
        $this->preferenceFailure = true;
        $response = $this->get(ListScreen::DeviceTemplates, '?filter=x');
        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString('credentials', (string) $response->getContent());
    }

    public function testMalformedDeviceTemplateFiltersNeverReachTheCatalog(): void
    {
        $reads = $this->reads;
        foreach (['class=Router', 'class=', 'class[]=router', 'class=a%00', 'graph_template=0', 'graph_template=03', 'graph_template=1.5', 'graph_template=12345678901', 'graph_template[]=3', 'has_hosts=1', 'has_hosts=TRUE', 'has_hosts[]=true'] as $query) {
            self::assertSame(400, $this->get(ListScreen::DeviceTemplates, '?' . $query)->getStatusCode(), $query);
        }
        self::assertSame($reads, $this->reads);
    }

    public function testDeviceTemplateFiltersRenderBelowASubdirectoryInFrench(): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $preference = $this->createStub(LocalePreference::class);
        $preference->method('preferredLocale')->willReturn('fr-FR');
        $container->set(LocalePreference::class, $preference);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $server = ['SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/var/www/monitor/app.php', 'REQUEST_URI' => '/monitor/app.php/templates/devices?class=router'];
        $response = $this->kernel->handle(Request::create('/monitor/app.php/templates/devices?class=router', cookies: ['Cacti' => 'fixture'], server: $server));
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();
        foreach (['>Classe<', 'Modèle de graphique', 'Appareils utilisés', '>Tous<', 'Routeur réseau'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringContainsString('action="/monitor/app.php/templates/devices"', $html);
    }

    #[DataProvider('hasGraphsScreens')]
    public function testTheHasGraphsSwitchRendersBelowASubdirectoryInFrench(ListScreen $screen, string $path): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $preference = $this->createStub(LocalePreference::class);
        $preference->method('preferredLocale')->willReturn('fr-FR');
        $container->set(LocalePreference::class, $preference);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $server = ['SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/var/www/monitor/app.php', 'REQUEST_URI' => '/monitor/app.php' . $path . '?has_graphs=true'];
        $response = $this->kernel->handle(Request::create('/monitor/app.php' . $path . '?has_graphs=true', cookies: ['Cacti' => 'fixture'], server: $server));
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();
        self::assertStringContainsString('A des graphiques', $html);
        self::assertStringContainsString('action="/monitor/app.php' . $path . '"', $html);
        self::assertStringContainsString('href="/monitor/app.php' . $path . '?clear=1"', $html);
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
            } elseif ($screen === ListScreen::AggregateTemplates || $screen === ListScreen::GraphTemplates) {
                self::assertStringNotContainsString('Actions groupées et filtres avancés', (string) $response->getContent());
                self::assertStringContainsString('Supprimer la sélection', (string) $response->getContent());
                self::assertStringContainsString('Sélectionnez jusqu’à 100 lignes à la fois.', (string) $response->getContent());
                self::assertStringContainsString('aria-label="Sélectionner Router &lt;img', (string) $response->getContent());
            } elseif (in_array($screen, [ListScreen::Users, ListScreen::UserGroups], true)) {
                self::assertStringNotContainsString('Actions groupées et filtres avancés', (string) $response->getContent());
                self::assertStringContainsString('Copier la sélection', (string) $response->getContent());
                self::assertStringContainsString('Sélectionnez jusqu’à 100 lignes à la fois.', (string) $response->getContent());
                self::assertStringContainsString('aria-label="Sélectionner Router &lt;img', (string) $response->getContent());
            } elseif (in_array($screen, [ListScreen::SnmpOptions, ListScreen::GraphRules, ListScreen::TreeRules, ListScreen::DeviceTemplates, ListScreen::DataTemplates, ListScreen::DataQueries, ListScreen::UserDomains], true)) {
                self::assertStringNotContainsString('Actions groupées et filtres avancés', (string) $response->getContent());
                self::assertStringContainsString('Dupliquer la sélection', (string) $response->getContent());
                self::assertStringContainsString('Sélectionnez jusqu’à 100 lignes à la fois.', (string) $response->getContent());
                self::assertStringContainsString('aria-label="Sélectionner Router &lt;img', (string) $response->getContent());
            } elseif (in_array($screen, [ListScreen::NotificationReceivers, ListScreen::Collectors], true)) {
                self::assertStringNotContainsString('Actions groupées et filtres avancés', (string) $response->getContent());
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

    private function preferences(): ListPreferences
    {
        $preferences = $this->createStub(ListPreferences::class);
        $preferences->method('load')->willReturnCallback(function (ListScreen $screen): ?array {
            ++$this->preferenceLoads;

            return $this->remembered[$screen->value] ?? null;
        });
        $preferences->method('save')->willReturnCallback(function (ListScreen $screen, array $filters): void {
            if ($this->preferenceFailure) {
                throw new \RuntimeException('settings table credentials must stay private');
            }
            $this->preferenceSaves[] = [$screen->value, $filters];
            $this->remembered[$screen->value] = $filters;
        });

        return $preferences;
    }

    private function get(ListScreen $screen, string $query = ''): Response
    {
        return $this->kernel->handle(Request::create(substr($screen->path(), 7) . $query));
    }
}
