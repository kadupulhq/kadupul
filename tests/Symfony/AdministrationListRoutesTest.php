<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AdministrationListRoutes;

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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->failure = false;
    $this->reads = 0;
    $this->lastFilters = null;
    $this->authorized = [];
    $this->empty = false;
    $this->defaultHasReads = 0;
    $this->defaultHas = false;
    $this->choiceReads = 0;
    $this->remembered = [];
    $this->preferenceLoads = 0;
    $this->preferenceSaves = [];
    $this->preferenceFailure = false;
    $this->choices = [];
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
    $container->set(ViewAdministrationList::class, new ViewAdministrationList([$catalog], $access, $pageSize, preferences()));
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/monitor/']);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('all routes render escaped tables and legacy form links', function (): void {
    foreach (ListScreen::cases() as $screen) {
        $response = get($screen, '?filter=Router&rows=10&sort_column=' . (array_key_exists('id', $screen->columns()) ? 'id' : 'name') . '&sort_direction=DESC');
        expect($response->getStatusCode())->toBe(200, $screen->value . ': ' . $response->getContent())
            ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
        $html = (string) $response->getContent();
        expect($html)->toContain('Router &lt;img')
            ->not->toContain('<script>')
            ->not->toContain('<img');
        $dom = new \DOMDocument();
        expect(@$dom->loadHTML($html))->toBeTrue();
        $xpath = new \DOMXPath($dom);
        expect($xpath->query('//table[@id="administration-list"]/tbody/tr')->length)->toBe(10);
        $native = in_array($screen, [ListScreen::SnmpOptions, ListScreen::GraphRules, ListScreen::TreeRules, ListScreen::NotificationReceivers, ListScreen::Collectors, ListScreen::DataQueries, ListScreen::Trees, ListScreen::Networks, ListScreen::DeviceTemplates, ListScreen::DataTemplates, ListScreen::AggregateTemplates, ListScreen::GraphTemplates, ListScreen::DiscoveredDevices, ListScreen::UserDomains, ListScreen::Users, ListScreen::UserGroups], true);
        expect($xpath->query('//table[@id="administration-list"]/thead/tr/th[@scope="col"]')->length)->toBe(count($screen->columns()) + ($native ? 1 : 0));
        // The usage switch is a checkbox of the filter form on the three template lists that have one.
        expect($xpath->query('//input[@type="checkbox"]')->length)->toBe(($native ? 10 : 0) + (in_array($screen, [ListScreen::DeviceTemplates, ListScreen::AggregateTemplates, ListScreen::GraphTemplates], true) ? 1 : 0))
            ->and($xpath->query('//a[@rel="next"]')->length)->toBe(1)
            ->and($xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href'))->toContain('filter=Router');
        // Only the tree list posts: its two Sort Trees buttons. Out of display order it has no move arrows.
        expect($xpath->query('//form[translate(@method,"POST","post")="post"]')->length)->toBe($screen === ListScreen::Trees ? 2 : 0);
        $links = array_map(static fn(\DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($xpath->query('//a')));
        if (in_array($screen, [ListScreen::GraphRules, ListScreen::TreeRules], true)) {
            expect($links)->toContain('/automation/' . $screen->value . '/new')
                ->toContain('/automation/' . $screen->value . '/7/edit')
                ->and($html)->not->toContain($screen->legacyScript())
                ->not->toContain('Bulk actions and advanced filters');
            continue;
        }
        if ($screen === ListScreen::NotificationReceivers) {
            expect($links)->toContain('/utilities/notification-receivers/new')
                ->toContain('/utilities/notification-receivers/7/edit');
        }
        if ($screen === ListScreen::Collectors) {
            // Collectors register themselves, so there is no Create link.
            expect($links)->toContain('/data-collection/collectors/7/edit')
                ->and($html)->not->toContain('>Create</a>');
        }
        if (in_array($screen, [ListScreen::NotificationReceivers, ListScreen::Collectors], true)) {
            expect($html)->not->toContain($screen->legacyScript())
                ->not->toContain('Bulk actions and advanced filters');
            continue;
        }
        if ($screen === ListScreen::DeviceTemplates) {
            // The editor and the bulk actions are Symfony routes; host_templates.php only forwards.
            expect($links)->toContain('/templates/devices/new')
                ->toContain('/templates/devices/7/edit')
                ->and($html)->not->toContain('host_templates.php')
                ->not->toContain('Bulk actions and advanced filters');
            foreach (['delete', 'duplicate', 'sync'] as $operation) {
                expect($html)->toContain('/templates/devices/actions/' . $operation);
            }
            expect($html)->toContain('Select up to 100 rows at a time.');
            continue;
        }
        if ($screen === ListScreen::GraphTemplates) {
            // The editor and every bulk action are Symfony routes; graph_templates.php is not linked.
            expect($links)->toContain('/templates/graphs/new')
                ->toContain('/templates/graphs/7/edit')
                ->and($html)->not->toContain('graph_templates.php')
                ->not->toContain('Bulk actions and advanced filters');
            foreach (['delete', 'duplicate', 'resize', 'sync', 'quick-sync'] as $operation) {
                expect($html)->toInclude('/templates/graphs/actions/' . $operation, $operation);
            }
            expect($html)->toContain('Select up to 100 rows at a time.')
                ->not->toContain('Changes use the existing administration forms.');
            continue;
        }
        if ($screen === ListScreen::DataTemplates) {
            expect($links)->toContain('/templates/data-sources/new')
                ->toContain('/templates/data-sources/7/edit')
                ->and($html)->not->toContain('data_templates.php')
                ->not->toContain('Bulk actions and advanced filters');
            foreach (['delete', 'duplicate', 'change-profile'] as $operation) {
                expect($html)->toInclude('/templates/data-sources/actions/' . $operation, $operation);
            }
            expect($html)->toContain('Select up to 100 rows at a time.')
                ->not->toContain('Changes use the existing administration forms.');
            continue;
        }
        if ($screen === ListScreen::AggregateTemplates) {
            // The editor and Delete are Symfony routes; aggregate_templates.php is not linked.
            expect($links)->toContain('/templates/aggregates/new')
                ->toContain('/templates/aggregates/7/edit')
                ->and($html)->not->toContain('aggregate_templates.php')
                ->not->toContain('Bulk actions and advanced filters')
                ->toContain('/templates/aggregates/actions/delete')
                ->not->toContain('/templates/aggregates/actions/duplicate')
                ->toContain('Select up to 100 rows at a time.')
                ->not->toContain('Changes use the existing administration forms.');
            expect($html)->not->toContain('advanced filters');
            continue;
        }
        if ($screen === ListScreen::Trees) {
            // The tree settings are Symfony routes; the item editor is still tree.php, opened from the settings page.
            expect($links)->toContain('/graphing/trees/new')
                ->toContain('/graphing/trees/7/edit')
                ->and($html)->not->toContain('Bulk actions and advanced filters');
            continue;
        }
        if ($screen === ListScreen::DiscoveredDevices) {
            // Discovery results are not edited; Export follows the search and Purge opens its confirmation.
            expect($links)->toContain('/automation/discovered-devices/export?filter=Router')
                ->toContain('/automation/discovered-devices/purge')
                ->and($html)->not->toContain($screen->legacyScript())
                ->not->toContain('>Create</a>')
                ->toContain('aria-label="Select Router &lt;img');
            continue;
        }
        if ($screen === ListScreen::DataQueries) {
            // A data query opens its associations; creation and the bulk actions are Symfony routes too.
            expect($links)->toContain('/data-collection/queries/new')
                ->toContain('/data-collection/queries/7/graphs')
                ->and($html)->not->toContain($screen->legacyScript())
                ->toContain('formaction="/data-collection/queries/actions/duplicate"');
            continue;
        }
        if ($screen === ListScreen::Users) {
            expect($links)->toContain('/administration/users/new')
                ->toContain('/administration/users/7/edit')
                ->and($html)->not->toContain($screen->legacyScript())
                ->not->toContain('Bulk actions and advanced filters');
            foreach (['delete', 'copy', 'enable', 'disable', 'batch-copy'] as $operation) {
                expect($html)->toInclude('/administration/users/actions/' . $operation, $operation);
            }
            expect($html)->toContain('Select up to 100 rows at a time.');
            continue;
        }
        if ($screen === ListScreen::UserGroups) {
            expect($links)->toContain('/administration/user-groups/new')
                ->toContain('/administration/user-groups/7/edit')
                ->and($html)->not->toContain($screen->legacyScript())
                ->not->toContain('Bulk actions and advanced filters');
            foreach (['delete', 'copy', 'enable', 'disable'] as $operation) {
                expect($html)->toInclude('/administration/user-groups/actions/' . $operation, $operation);
            }
            expect($html)->toContain('Select up to 100 rows at a time.');
            continue;
        }
        if ($screen === ListScreen::UserDomains) {
            expect($links)->toContain('/administration/domains/new')
                ->toContain('/administration/domains/7/edit')
                ->and($html)->not->toContain($screen->legacyScript())
                ->not->toContain('Bulk actions and advanced filters');
            foreach (['delete', 'disable', 'enable', 'make-default', 'duplicate'] as $operation) {
                expect($html)->toInclude('/administration/domains/actions/' . $operation, $operation);
            }
            expect($html)->toContain('Select up to 100 rows at a time.');
            continue;
        }
        if ($native) {
            // SNMP Option Sets and Networks have no PHP forms left to open.
            expect($links)->toContain('/automation/' . $screen->value . '/new')
                ->toContain('/automation/' . $screen->value . '/7/edit')
                ->and($html)->not->toContain($screen->legacyScript())
                ->not->toContain('Bulk actions and advanced filters');
            continue;
        }
        if ($screen->creatable()) {
            expect($links)->toContain('/monitor/' . $screen->legacyScript() . '?' . http_build_query($screen->editQuery()));
        } else {
            expect($html)->not->toContain('>Create</a>');
        }
        if ($screen->editable()) {
            expect($links)->toContain('/monitor/' . $screen->legacyScript() . '?' . http_build_query($screen->editQuery(7)));
        } else {
            expect($html)->not->toContain('class="linkEditMain"');
        }
        if ($screen->legacyScript() !== 'utilities.php') {
            expect($links)->toContain('/monitor/' . $screen->legacyScript() . '?' . http_build_query($screen->legacyQuery() + ['filter' => 'Router', 'rows' => '10']));
        } else {
            // utilities.php only forwards to these lists now, so no link leads back to it.
            expect($html)->not->toContain('Bulk actions and advanced filters')
                ->not->toContain('utilities.php');
        }
    }
    expect($this->authorized)->toBe(array_merge(...array_map(static fn(ListScreen $screen): array => [$screen, $screen], ListScreen::cases())));
});

test('snmp option sets are selected for the symfony bulk actions', function (): void {
    $this->empty = true;
    $empty = new \DOMDocument();
    expect(@$empty->loadHTML((string) get(ListScreen::SnmpOptions)->getContent()))->toBeTrue()
        ->and((new \DOMXPath($empty))->query('//table[@id="administration-list"]/tbody/tr/td')->item(0)?->getAttribute('colspan'))->toBe((string) (count(ListScreen::SnmpOptions->columns()) + 1));
    $this->empty = false;

    // A subdirectory installation: every generated link stays below its front controller.
    $server = ['SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/srv/monitor/app.php'];
    $response = $this->kernel->handle(Request::create('/monitor/app.php/automation/snmp-options?rows=5000', server: $server));
    expect($response->getStatusCode())->toBe(200);
    $html = (string) $response->getContent();
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML($html))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    // CSP: no inline script and no event handler attribute.
    expect($xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length)->toBe(0);
    $form = $xpath->query('//form[.//table[@id="administration-list"]]')->item(0);
    expect($form)->toBeInstanceOf(\DOMElement::class);
    // The selection only opens a confirmation page, so it is a GET form without a token.
    expect([strtolower($form->getAttribute('method')), $form->getAttribute('action')])->toBe(['get', '/monitor/app.php/automation/snmp-options/actions/delete'])
        ->and($xpath->query('.//input[@type="hidden"]', $form)->length)->toBe(0);
    $buttons = $xpath->query('.//button[@type="submit"]', $form);
    expect(array_map(static fn(\DOMNode $button): string => trim((string) $button->textContent), iterator_to_array($buttons)))->toBe(['Delete selected', 'Duplicate selected'])
        ->and($buttons->item(1)?->attributes?->getNamedItem('formaction')?->nodeValue)->toBe('/monitor/app.php/automation/snmp-options/actions/duplicate');
    // Every row of the largest page can be ticked; the action route enforces the limit the page states.
    $boxes = $xpath->query('.//tbody//input[@type="checkbox"][@name="ids[]"][@value="7"][not(@disabled)]', $form);
    expect($boxes->length)->toBe(5000)
        ->and($boxes->item(0)?->attributes?->getNamedItem('aria-label')?->nodeValue)->toBe('Select Router <img src=x onerror=alert(1)>')
        ->and($html)->toContain('Select up to 100 rows at a time.')
        ->and($xpath->query('//a[@class="linkEditMain"][@href="/monitor/app.php/automation/snmp-options/7/edit"]')->length)->toBe(5000)
        ->and($xpath->query('//a[@href="/monitor/app.php/automation/snmp-options/new"]')->length)->toBe(1);
    // Sorting and paging keep working from inside the selection form.
    expect((string) $xpath->query('.//th/a', $form)->item(0)?->attributes?->getNamedItem('href')?->nodeValue)->toStartWith('/monitor/app.php/automation/snmp-options?');

    foreach (['graph-rules', 'tree-rules'] as $screen) {
        $rules = new \DOMDocument();
        expect(@$rules->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/automation/' . $screen . '?rows=5000', server: $server))->getContent()))->toBeTrue();
        $rulesPath = new \DOMXPath($rules);
        expect($rulesPath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length)->toBe(0);
        $form = $rulesPath->query('//form[.//table[@id="administration-list"]]')->item(0);
        expect($form)->toBeInstanceOf(\DOMElement::class)
            ->and([strtolower($form->getAttribute('method')), $form->getAttribute('action')])->toBe(['get', '/monitor/app.php/automation/' . $screen . '/actions/delete'])
            ->and($rulesPath->query('.//input[@type="hidden"]', $form)->length)->toBe(0);
        $buttons = $rulesPath->query('.//button[@type="submit"]', $form);
        expect(array_map(static fn(\DOMNode $button): string => trim((string) $button->textContent), iterator_to_array($buttons)))->toBe(['Delete selected', 'Duplicate selected', 'Enable selected', 'Disable selected'])
            ->and(array_map(static fn(\DOMElement $button): string => $button->getAttribute('formaction'), iterator_to_array($buttons)))->toBe(['', '/monitor/app.php/automation/' . $screen . '/actions/duplicate', '/monitor/app.php/automation/' . $screen . '/actions/enable', '/monitor/app.php/automation/' . $screen . '/actions/disable'])
            ->and($rulesPath->query('.//tbody//input[@type="checkbox"][@name="ids[]"][@value="7"][not(@disabled)]', $form)->length)->toBe(5000)
            ->and(trim((string) $rulesPath->query('//p[@id="administration-list-selection"]')->item(0)?->textContent))->toBe('Select up to 100 rows at a time.')
            ->and($rulesPath->query('//a[@class="linkEditMain"][@href="/monitor/app.php/automation/' . $screen . '/7/edit"]')->length)->toBe(5000)
            ->and($rulesPath->query('//a[@href="/monitor/app.php/automation/' . $screen . '/new"]')->length)->toBe(1);
    }

    $networks = new \DOMDocument();
    expect(@$networks->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/automation/networks?rows=5000', server: $server))->getContent()))->toBeTrue();
    $networksPath = new \DOMXPath($networks);
    $form = $networksPath->query('//form[.//table[@id="administration-list"]]')->item(0);
    expect($form)->toBeInstanceOf(\DOMElement::class)
        ->and([strtolower($form->getAttribute('method')), $form->getAttribute('action')])->toBe(['get', '/monitor/app.php/automation/networks/actions/delete']);
    $buttons = $networksPath->query('.//button[@type="submit"]', $form);
    expect(array_map(static fn(\DOMNode $button): string => trim((string) $button->textContent), iterator_to_array($buttons)))->toBe(['Delete selected', 'Disable selected', 'Enable selected', 'Discover selected now', 'Cancel discovery of selected'])
        ->and(array_map(static fn(\DOMElement $button): string => $button->getAttribute('formaction'), iterator_to_array($buttons)))->toBe(['', '/monitor/app.php/automation/networks/actions/disable', '/monitor/app.php/automation/networks/actions/enable', '/monitor/app.php/automation/networks/actions/discover', '/monitor/app.php/automation/networks/actions/cancel'])
        ->and($networksPath->query('.//tbody//input[@type="checkbox"][@name="ids[]"][not(@disabled)]', $form)->length)->toBe(5000)
        ->and($networksPath->query('//a[@href="/monitor/app.php/automation/networks/new"]')->length)->toBe(1);

    $devices = new \DOMDocument();
    expect(@$devices->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/automation/discovered-devices?rows=5000', server: $server))->getContent()))->toBeTrue();
    $devicesPath = new \DOMXPath($devices);
    $form = $devicesPath->query('//form[.//table[@id="administration-list"]]')->item(0);
    expect($form)->toBeInstanceOf(\DOMElement::class)
        ->and([strtolower($form->getAttribute('method')), $form->getAttribute('action')])->toBe(['get', '/monitor/app.php/automation/discovered-devices/actions/delete']);
    $buttons = $devicesPath->query('.//button[@type="submit"]', $form);
    expect(array_map(static fn(\DOMNode $button): string => trim((string) $button->textContent), iterator_to_array($buttons)))->toBe(['Delete selected', 'Add selected as Devices'])
        ->and(array_map(static fn(\DOMElement $button): string => $button->getAttribute('formaction'), iterator_to_array($buttons)))->toBe(['', '/monitor/app.php/automation/discovered-devices/actions/add'])
        ->and($devicesPath->query('.//tbody//input[@type="checkbox"][@name="ids[]"][not(@disabled)]', $form)->length)->toBe(5000)
        ->and($devicesPath->query('//a[@href="/monitor/app.php/automation/discovered-devices/purge"]')->length)->toBe(1);

    $users = new \DOMDocument();
    expect(@$users->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/administration/users?rows=5000', server: $server))->getContent()))->toBeTrue();
    $usersPath = new \DOMXPath($users);
    $form = $usersPath->query('//form[.//table[@id="administration-list"]]')->item(0);
    expect($form)->toBeInstanceOf(\DOMElement::class)
        ->and([strtolower($form->getAttribute('method')), $form->getAttribute('action')])->toBe(['get', '/monitor/app.php/administration/users/actions/delete'])
        ->and($usersPath->query('//a[@href="/monitor/app.php/administration/users/new"]')->length)->toBe(1);

    $groups = new \DOMDocument();
    expect(@$groups->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/administration/user-groups?rows=5000', server: $server))->getContent()))->toBeTrue();
    $groupsPath = new \DOMXPath($groups);
    $form = $groupsPath->query('//form[.//table[@id="administration-list"]]')->item(0);
    expect($form)->toBeInstanceOf(\DOMElement::class)
        ->and([strtolower($form->getAttribute('method')), $form->getAttribute('action')])->toBe(['get', '/monitor/app.php/administration/user-groups/actions/delete'])
        ->and($groupsPath->query('//a[@href="/monitor/app.php/administration/user-groups/new"]')->length)->toBe(1);

    // A list whose changes are still the PHP forms.
    $other = (string) get(ListScreen::RrdCandidates)->getContent();
    expect($other)->not->toContain('type="checkbox"')
        ->not->toContain('Delete selected')
        ->toContain('Changes and advanced filters use the existing administration forms.')
        ->and($html)->not->toContain('Changes and advanced filters use the existing administration forms.');
});

test('discovery retains its OS selection across sorting, paging and export', function (): void {
    $screen = ListScreen::DiscoveredDevices;
    $this->choices = ['os' => ['Linux' => 'Linux', 'Router & OS' => 'Router & OS']];
    $dom = new \DOMDocument();
    $response = get($screen, '?filter=edge&os=Router%20%26%20OS');
    expect($response->getStatusCode())->toBe(200);
    expect(@$dom->loadHTML((string) $response->getContent()))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($this->lastFilters?->extra)->toBe(['os' => 'Router & OS'])
        ->and($xpath->query('//select[@name="os"]/option[@selected]')->item(0)?->getAttribute('value'))->toBe('Router & OS');
    foreach (['//a[@rel="next"]', '//th/a', '//a[contains(@href, "/discovered-devices/export")]'] as $query) {
        $url = (string) $xpath->query($query)->item(0)?->getAttribute('href');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        expect($params)->toMatchArray(['os' => 'Router & OS', 'filter' => 'edge']);
    }
    foreach (['os[]=x', 'os=', 'os=%00', 'os=' . str_repeat('x', 65)] as $query) {
        expect(get($screen, '?' . $query)->getStatusCode())->toBe(400);
    }
    expect(get(ListScreen::Networks, '?os=Linux')->getStatusCode())->toBe(400);
});

test('device template filters reach the catalog and stay on the links', function (): void {
    $this->choices = ['graph_template' => ['3' => 'Traffic <b>', '9' => 'CPU']];
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) get(ListScreen::DeviceTemplates, '?class=router&graph_template=3&has_hosts=true&rows=10')->getContent()))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($this->lastFilters?->extra)->toBe(['class' => 'router', 'graph_template' => '3', 'has_hosts' => 'true'])
        ->and($xpath->query('//select[@name="class"]/option[@selected]')->item(0)?->getAttribute('value'))->toBe('router')
        ->and($xpath->query('//select[@name="graph_template"]/option[@selected]')->item(0)?->getAttribute('value'))->toBe('3')
        ->and(array_map(static fn(\DOMElement $option): string => $option->getAttribute('value'), iterator_to_array($xpath->query('//select[@name="graph_template"]/option'))))->toBe(['-1', '3', '9'])
        ->and($xpath->query('//select[@name="graph_template"]/option[@value="3"]')->item(0)?->textContent)->toBe('Traffic <b>')
        ->and($xpath->query('//input[@id="has_hosts"][@type="checkbox"][@checked]')->length)->toBe(1)
        ->and($xpath->query('//form[@class="filterTable"]//input[@type="hidden"][@name="has_hosts"][@value="false"]')->length)->toBe(1);
    // The paging and sort links carry the filters, so a page or sort click does not widen the list.
    foreach (['//a[@rel="next"]', '//th/a'] as $query) {
        $href = (string) $xpath->query($query)->item(0)?->getAttribute('href');
        expect($href)->toInclude('class=router&graph_template=3&has_hosts=true', $query);
    }
    // The class choice narrows the graph templates offered, and there is one choice read.
    expect($this->choiceReads)->toBe(1);
    // A chosen graph template outside the offered choices is still shown as selected.
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) get(ListScreen::DeviceTemplates, '?graph_template=77')->getContent()))->toBeTrue()
        ->and((new \DOMXPath($dom))->query('//select[@name="graph_template"]/option[@selected]')->item(0)?->getAttribute('value'))->toBe('77');
});

test('the usage switch follows the configured default until it is submitted', function (): void {
    $checked = fn(string $query): int => (function () use ($query): int {
        $dom = new \DOMDocument();
        @$dom->loadHTML((string) get(ListScreen::DeviceTemplates, $query)->getContent());

        return (new \DOMXPath($dom))->query('//input[@id="has_hosts"][@checked]')->length;
    })();
    expect($checked(''))->toBe(0);
    $this->defaultHas = true;
    expect($checked(''))->toBe(1)
        ->and($this->lastFilters?->extra['has_hosts'])->toBe('true')
        ->and($checked('?has_hosts=false'))->toBe(0)
        ->and($this->lastFilters?->extra)->toBe(['class' => '-1', 'graph_template' => '-1', 'has_hosts' => 'false']);
});

test('other lists keep their filters and their query count', function (): void {
    foreach (ListScreen::cases() as $screen) {
        if ($screen->extraFilters() !== []) {
            continue;
        }
        $this->defaultHasReads = 0;
        expect(get($screen)->getStatusCode())->toBe(200, $screen->value)
            ->and($this->lastFilters?->extra)->toBe([], $screen->value)
            ->and($this->defaultHasReads)->toBe(0, $screen->value)
            ->and(array_keys($this->lastFilters?->query() ?? []))->toBe(['filter', 'rows', 'page', 'sort_column', 'sort_direction'], $screen->value);
        foreach (['class=router', 'graph_template=3', 'has_hosts=true', 'has_graphs=true'] as $query) {
            expect(get($screen, '?' . $query)->getStatusCode())->toBe(400, $screen->value . ' ' . $query);
        }
    }
    get(ListScreen::DeviceTemplates);
    expect($this->defaultHasReads)->toBe(1);
});

test('user filters reach the catalog stay on the links and are remembered', function (): void {
    $this->choices = ['group' => [5 => 'Operators <b>']];
    $chosen = function (string $query): array {
        $dom = new \DOMDocument();
        expect(@$dom->loadHTML((string) get(ListScreen::Users, $query)->getContent()))->toBeTrue();
        $xpath = new \DOMXPath($dom);
        $selected = [];
        foreach (['group', 'login', 'realm'] as $name) {
            expect($xpath->query('//label[@for="' . $name . '"]')->length)->toBe(1);
            $options = $xpath->query('//select[@id="' . $name . '"]/option[@selected]');
            expect($options->length)->toBe(1, $name);
            $selected[$name] = [$options->item(0)->getAttribute('value'), $options->item(0)->textContent];
        }
        $selected['sort'] = $xpath->query('//th/a')->item(0)?->getAttribute('href');

        return $selected;
    };
    expect(array_values(array_slice($chosen(''), 0, 3)))->toBe([['-1', 'All'], ['0', 'All'], ['-1', 'All']])
        ->and($this->preferenceSaves)->toBe([]);
    $selected = $chosen('?group=5&login=4&realm=0');
    expect(array_values(array_slice($selected, 0, 3)))->toBe([['5', 'Operators <b>'], ['4', '> 2 Months Ago'], ['0', 'Local']])
        ->and((string) $selected['sort'])->toContain('group=5&login=4&realm=0')
        ->and($this->lastFilters?->extra)->toBe(['group' => '5', 'login' => '4', 'realm' => '0']);
    // As on the old page, coming back to the list keeps the choice until it is cleared. A group deleted since is still shown as chosen.
    $this->choices = ['group' => []];
    expect(array_values(array_slice($chosen(''), 0, 3)))->toBe([['5', '5'], ['4', '> 2 Months Ago'], ['0', 'Local']])
        ->and(array_values(array_slice($chosen('?clear=1'), 0, 3)))->toBe([['-1', 'All'], ['0', 'All'], ['-1', 'All']]);

    $reads = $this->reads;
    foreach (['group=0', 'group=05', 'group[]=5', 'login=7', 'login=', 'login[]=1', 'realm=1', 'realm=5', 'realm=0%20OR%201', 'realm[]=0', 'class=router'] as $query) {
        expect(get(ListScreen::Users, '?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->reads)->toBe($reads);
});

test('template lists keep the has graphs switch and remember it', function (ListScreen $screen, string $path): void {
    $checked = function (string $query) use ($screen): int {
        $dom = new \DOMDocument();
        @$dom->loadHTML((string) get($screen, $query)->getContent());

        return (new \DOMXPath($dom))->query('//input[@id="has_graphs"][@type="checkbox"][@checked]')->length;
    };
    // Starts from the configured default until a choice is made; the hidden false keeps an unchecked box unchecked.
    expect($checked(''))->toBe(0);
    $this->defaultHas = true;
    expect($checked(''))->toBe(1)
        ->and($this->lastFilters?->extra)->toBe(['has_graphs' => 'true']);
    $dom = new \DOMDocument();
    @$dom->loadHTML((string) get($screen, '?has_graphs=false')->getContent());
    $xpath = new \DOMXPath($dom);
    expect($xpath->query('//form[@class="filterTable"]//input[@type="hidden"][@name="has_graphs"][@value="false"]')->length)->toBe(1)
        ->and(trim($xpath->query('//label[@for="has_graphs"]')->item(0)?->textContent ?? ''))->toBe('Has Graphs')
        ->and($xpath->query('//form[@class="filterTable"]/a')->item(0)?->getAttribute('href'))->toBe($path . '?clear=1');
    // Paging and sorting keep it, and it is remembered per user like the device template filters.
    expect((string) $xpath->query('//th/a')->item(0)?->getAttribute('href'))->toContain('has_graphs=false')
        ->and($this->preferenceSaves)->toBe([[$screen->value, ['filter' => '', 'rows' => '-1', 'page' => '1', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'has_graphs' => 'false']]]);
    $this->defaultHas = false;
    get($screen);
    expect($this->lastFilters?->extra['has_graphs'])->toBe('false');
    foreach (['has_graphs=1', 'has_graphs=TRUE', 'has_graphs[]=true', 'has_hosts=true'] as $query) {
        expect(get($screen, '?' . $query)->getStatusCode())->toBe(400, $query);
    }
    // The lists remember separately.
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('device-templates', $this->remembered);
})->with('has graphs screens');

dataset('has graphs screens', function (): iterable {
    yield 'aggregate templates' => [ListScreen::AggregateTemplates, '/templates/aggregates'];
    yield 'graph templates' => [ListScreen::GraphTemplates, '/templates/graphs'];
});

test('a visit without parameters restores the remembered device template filters', function (): void {
    $this->remembered['device-templates'] = ['filter' => 'Edge', 'rows' => '50', 'page' => '2', 'sort_column' => 'hosts', 'sort_direction' => 'DESC', 'class' => 'router', 'graph_template' => '3', 'has_hosts' => 'true'];
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) get(ListScreen::DeviceTemplates)->getContent()))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($this->lastFilters?->query())->toBe($this->remembered['device-templates'])
        ->and($xpath->query('//input[@id="filter"]')->item(0)?->getAttribute('value'))->toBe('Edge')
        ->and($xpath->query('//select[@name="class"]/option[@selected]')->item(0)?->getAttribute('value'))->toBe('router')
        ->and($xpath->query('//input[@id="has_hosts"][@checked]')->length)->toBe(1);
    // Opening the list is not a choice: nothing is written back.
    expect($this->preferenceSaves)->toBe([]);
});

test('explicit device template parameters override and are remembered', function (): void {
    $this->remembered['device-templates'] = ['filter' => 'Edge', 'rows' => '50', 'class' => 'router', 'has_hosts' => 'true'];
    expect(get(ListScreen::DeviceTemplates, '?class=switch&page=3')->getStatusCode())->toBe(200);
    // Named values win; the ones the request leaves out keep their remembered value.
    $expected = ['filter' => 'Edge', 'rows' => '50', 'page' => '3', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'class' => 'switch', 'graph_template' => '-1', 'has_hosts' => 'true'];
    expect($this->lastFilters?->query())->toBe($expected)
        ->and($this->preferenceSaves)->toBe([['device-templates', $expected]]);
    // The next bare visit restores what was just chosen.
    get(ListScreen::DeviceTemplates);
    expect($this->lastFilters?->query())->toBe($expected)
        ->and($this->preferenceSaves)->toHaveCount(1);
});

test('a changed filter starts at page one instead of the remembered page', function (): void {
    $this->remembered['device-templates'] = ['filter' => 'Edge', 'page' => '5', 'rows' => '50'];
    get(ListScreen::DeviceTemplates, '?filter=Core');
    expect([$this->lastFilters?->filter, (string) $this->lastFilters?->page, (string) $this->lastFilters?->rows])->toBe(['Core', '1', '50'])
        ->and($this->remembered['device-templates']['page'])->toBe('1');
    // A bare visit still reopens the page the user was on.
    $this->remembered['device-templates']['page'] = '5';
    get(ListScreen::DeviceTemplates);
    expect($this->lastFilters?->page)->toBe(5);
});

test('a head request reads the remembered filters but never writes them', function (): void {
    $this->remembered['device-templates'] = ['filter' => 'Edge'];
    foreach (['?filter=Core', '?clear=1'] as $query) {
        $response = $this->kernel->handle(Request::create('/templates/devices' . $query, 'HEAD'));
        expect($response->getStatusCode())->toBe(200, $query);
    }
    expect($this->preferenceSaves)->toBe([])
        ->and($this->remembered['device-templates'])->toBe(['filter' => 'Edge']);
});

test('clear forgets the remembered filters and starts from the defaults', function (): void {
    $this->remembered['device-templates'] = ['filter' => 'Edge', 'class' => 'router', 'has_hosts' => 'true'];
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) get(ListScreen::DeviceTemplates, '?clear=1')->getContent()))->toBeTrue()
        ->and($this->lastFilters?->query())->toBe(['filter' => '', 'rows' => '-1', 'page' => '1', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'class' => '-1', 'graph_template' => '-1', 'has_hosts' => 'false'])
        ->and($this->preferenceSaves)->toBe([['device-templates', []]])
        ->and($this->preferenceLoads)->toBe(0);
    // The Clear link of the rendered page asks for exactly that.
    expect((new \DOMXPath($dom))->query('//form[@class="filterTable"]/a')->item(0)?->getAttribute('href'))->toBe('/templates/devices?clear=1');
    // A later bare visit finds nothing remembered, so the configured usage default decides again.
    $this->defaultHas = true;
    get(ListScreen::DeviceTemplates);
    expect($this->lastFilters?->extra['has_hosts'])->toBe('true');
});

test('a malformed clear flag or one mixed with filters is refused before any read', function (): void {
    $reads = $this->reads;
    foreach (['clear=0', 'clear=', 'clear[]=1', 'clear=1&filter=x'] as $query) {
        expect(get(ListScreen::DeviceTemplates, '?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->reads)->toBe($reads)
        ->and($this->preferenceSaves)->toBe([]);
});

test('an invalid explicit filter is never remembered', function (): void {
    expect(get(ListScreen::DeviceTemplates, '?class=Router')->getStatusCode())->toBe(400)
        ->and($this->preferenceSaves)->toBe([]);
});

test('lists without remembered filters never touch the preferences', function (): void {
    foreach (ListScreen::cases() as $screen) {
        if ($screen->remembersFilters()) {
            continue;
        }
        expect(get($screen, '?filter=x')->getStatusCode())->toBe(200, $screen->value)
            ->and(get($screen, '?clear=1')->getStatusCode())->toBe(200, $screen->value)
            ->and((string) get($screen)->getContent())->not->toInclude('clear=1', $screen->value);
    }
    expect([$this->preferenceLoads, $this->preferenceSaves])->toBe([0, []]);
});

test('the remembered list costs one read and a failed save is an unknown outcome', function (): void {
    get(ListScreen::DeviceTemplates);
    expect($this->preferenceLoads)->toBe(1);
    $this->preferenceFailure = true;
    $response = get(ListScreen::DeviceTemplates, '?filter=x');
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->not->toContain('credentials');
});

test('malformed device template filters never reach the catalog', function (): void {
    $reads = $this->reads;
    foreach (['class=Router', 'class=', 'class[]=router', 'class=a%00', 'graph_template=0', 'graph_template=03', 'graph_template=1.5', 'graph_template=12345678901', 'graph_template[]=3', 'has_hosts=1', 'has_hosts=TRUE', 'has_hosts[]=true'] as $query) {
        expect(get(ListScreen::DeviceTemplates, '?' . $query)->getStatusCode())->toBe(400, $query);
    }
    expect($this->reads)->toBe($reads);
});

test('device template filters render below a subdirectory in french', function (): void {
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
    expect($response->getStatusCode())->toBe(200);
    $html = (string) $response->getContent();
    foreach (['>Classe<', 'Modèle de graphique', 'Appareils utilisés', '>Tous<', 'Routeur réseau'] as $text) {
        expect($html)->toContain($text);
    }
    expect($html)->toContain('action="/monitor/app.php/templates/devices"');
});

test('the has graphs switch renders below a subdirectory in french', function (ListScreen $screen, string $path): void {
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
    expect($response->getStatusCode())->toBe(200);
    $html = (string) $response->getContent();
    expect($html)->toContain('A des graphiques')
        ->toContain('action="/monitor/app.php' . $path . '"')
        ->toContain('href="/monitor/app.php' . $path . '?clear=1"');
})->with('has graphs screens');

test('trees are selected for the symfony actions and moved in display order', function (): void {
    $server = ['SCRIPT_NAME' => '/monitor/app.php', 'SCRIPT_FILENAME' => '/srv/monitor/app.php'];
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) $this->kernel->handle(Request::create('/monitor/app.php/graphing/trees?rows=10', server: $server))->getContent()))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length)->toBe(0);
    $form = $xpath->query('//form[.//table[@id="administration-list"]]')->item(0);
    expect($form)->toBeInstanceOf(\DOMElement::class)
        ->and([strtolower($form->getAttribute('method')), $form->getAttribute('action')])->toBe(['get', '/monitor/app.php/graphing/trees/actions/delete']);
    $buttons = $xpath->query('./p/following-sibling::button[@type="submit"] | ./button[@type="submit"]', $form);
    expect(array_map(static fn(\DOMNode $button): string => trim((string) $button->textContent), iterator_to_array($buttons)))->toBe(['Delete selected', 'Publish selected', 'Un-publish selected', 'Un-lock selected'])
        ->and($xpath->query('.//tbody//input[@type="checkbox"][@name="ids[]"][@value="7"]', $form)->length)->toBe(10)
        ->and($xpath->query('//a[@class="linkEditMain"][@href="/monitor/app.php/graphing/trees/7/edit"]')->length)->toBe(10)
        ->and($xpath->query('//a[@href="/monitor/app.php/graphing/trees/new"]')->length)->toBe(1);
    // The default order is the display order, so each row has its arrows; the first row of the first page cannot move up.
    $arrows = $xpath->query('.//tbody//button[@form]', $form);
    expect($arrows->length)->toBe(19)
        ->and($arrows->item(0) instanceof \DOMElement ? $arrows->item(0)->getAttribute('form') : null)->toBe('tree-move-7-down');
    $moves = $xpath->query('//form[@id="tree-move-7-up"][@method="post"][@hidden]');
    expect($moves->item(0) instanceof \DOMElement ? $moves->item(0)->getAttribute('action') : null)->toBe('/monitor/app.php/graphing/trees/7/move/up')
        ->and(array_map(static fn(\DOMElement $input): string => $input->getAttribute('name'), iterator_to_array($xpath->query('.//input', $moves->item(0)))))->toBe(['graph_tree_order[_token]', 'graph_tree_order[sequence]'])
        ->and($xpath->query('.//input[@name="graph_tree_order[sequence]"]', $moves->item(0))->item(0)?->attributes?->getNamedItem('value')?->nodeValue)->toBe('example <script>alert(1)</script>');
    foreach (['asc' => 'Sort Trees Ascending', 'desc' => 'Sort Trees Descending'] as $direction => $label) {
        expect(trim((string) $xpath->query('//form[@method="post"][@action="/monitor/app.php/graphing/trees/sort/' . $direction . '"]/button')->item(0)?->textContent))->toBe($label);
    }
    // Another order, or a later page, changes which arrows appear.
    $sorted = (string) get(ListScreen::Trees, '?sort_column=name&sort_direction=ASC')->getContent();
    expect($sorted)->not->toContain('tree-move-')
        ->toContain('Publish selected');
    $later = new \DOMDocument();
    expect(@$later->loadHTML((string) get(ListScreen::Trees, '?rows=10&page=2')->getContent()))->toBeTrue()
        ->and((new \DOMXPath($later))->query('//tbody//button[@form]')->length)->toBe(20);
});

test('authorization precedes parsing and catalog access', function (): void {
    foreach ([null, new Actor(42, 'operator')] as $actor) {
        $this->actor = $actor;
        $this->denied = $actor !== null;
        foreach (ListScreen::cases() as $screen) {
            expect(get($screen, '?filter[]=x')->getStatusCode())->toBe($actor === null ? 401 : 403);
        }
    }
    expect($this->reads)->toBe(0);
});

test('malformed filters never reach a catalog', function (): void {
    foreach (['filter[]=x', 'rows=0', 'rows=-2', 'rows=01', 'rows=1e2', 'rows=5001', 'page=0', 'page=1e2', 'page=1.5', 'page=100000', 'page=01', 'sort_column=password', 'sort_direction=desc', 'action=delete', 'filter=%00', 'filter=' . str_repeat('a', 256)] as $query) {
        foreach (ListScreen::cases() as $screen) {
            expect(get($screen, '?' . $query)->getStatusCode())->toBe(400, $screen->value . ': ' . $query);
        }
    }
    expect($this->reads)->toBe(0);
});

test('head and post and empty and failure outcomes', function (): void {
    foreach (ListScreen::cases() as $screen) {
        $path = substr($screen->path(), 7);
        expect($this->kernel->handle(Request::create($path, 'HEAD'))->getContent())->toBe('')
            ->and($this->kernel->handle(Request::create($path, 'POST', ['action' => 'delete']))->getStatusCode())->toBe(405);
    }
    expect($this->reads)->toBe(count(ListScreen::cases()));
    $this->empty = true;
    $html = (string) get(ListScreen::DataQueries)->getContent();
    expect($html)->toContain('No records found.')
        ->not->toContain('rel="next"');
    $this->failure = true;
    $response = get(ListScreen::SnmpOptions);
    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->not->toContain('credentials');
});

test('all routes select and render the user locale', function (): void {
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
        expect($response->getStatusCode())->toBe(200)
            ->and($request->getLocale())->toBe('fr');
        if ($screen === ListScreen::DiscoveredDevices) {
            expect((string) $response->getContent())->not->toContain('Actions groupées et filtres avancés')
                ->and((string) $response->getContent())->toContain('Ajouter la sélection comme appareils')
                ->and((string) $response->getContent())->toContain('Purger');
        } elseif ($screen === ListScreen::Networks) {
            expect((string) $response->getContent())->not->toContain('Actions groupées et filtres avancés')
                ->and((string) $response->getContent())->toContain('Découvrir la sélection maintenant')
                ->and((string) $response->getContent())->toContain('Sélectionnez jusqu’à 100 lignes à la fois.');
        } elseif ($screen === ListScreen::AggregateTemplates || $screen === ListScreen::GraphTemplates) {
            expect((string) $response->getContent())->not->toContain('Actions groupées et filtres avancés')
                ->and((string) $response->getContent())->toContain('Supprimer la sélection')
                ->and((string) $response->getContent())->toContain('Sélectionnez jusqu’à 100 lignes à la fois.')
                ->and((string) $response->getContent())->toContain('aria-label="Sélectionner Router &lt;img');
        } elseif (in_array($screen, [ListScreen::Users, ListScreen::UserGroups], true)) {
            expect((string) $response->getContent())->not->toContain('Actions groupées et filtres avancés')
                ->and((string) $response->getContent())->toContain('Copier la sélection')
                ->and((string) $response->getContent())->toContain('Sélectionnez jusqu’à 100 lignes à la fois.')
                ->and((string) $response->getContent())->toContain('aria-label="Sélectionner Router &lt;img');
        } elseif (in_array($screen, [ListScreen::SnmpOptions, ListScreen::GraphRules, ListScreen::TreeRules, ListScreen::DeviceTemplates, ListScreen::DataTemplates, ListScreen::DataQueries, ListScreen::UserDomains], true)) {
            expect((string) $response->getContent())->not->toContain('Actions groupées et filtres avancés')
                ->and((string) $response->getContent())->toContain('Dupliquer la sélection')
                ->and((string) $response->getContent())->toContain('Sélectionnez jusqu’à 100 lignes à la fois.')
                ->and((string) $response->getContent())->toContain('aria-label="Sélectionner Router &lt;img');
        } elseif (in_array($screen, [ListScreen::NotificationReceivers, ListScreen::Collectors], true)) {
            expect((string) $response->getContent())->not->toContain('Actions groupées et filtres avancés')
                ->and((string) $response->getContent())->toContain('Sélectionnez jusqu’à 100 lignes à la fois.')
                ->and((string) $response->getContent())->toContain('aria-label="Sélectionner Router &lt;img');
        } elseif ($screen === ListScreen::Trees) {
            expect((string) $response->getContent())->not->toContain('Actions groupées et filtres avancés')
                ->and((string) $response->getContent())->toContain('Publier la sélection')
                ->and((string) $response->getContent())->toContain('Sélectionnez jusqu’à 100 lignes à la fois.')
                ->and((string) $response->getContent())->toContain('aria-label="Sélectionner Router &lt;img');
        } elseif ($screen->legacyScript() !== 'utilities.php') {
            expect((string) $response->getContent())->toContain('Actions groupées et filtres avancés');
        }
        if ($screen->creatable()) {
            expect((string) $response->getContent())->toContain('Créer');
        } else {
            expect((string) $response->getContent())->not->toContain('>Créer</a>');
        }
    }
});

test('absent and default rows use the configured page size', function (): void {
    foreach (['', '?rows=-1'] as $query) {
        $response = get(ListScreen::DataQueries, $query);
        expect($response->getStatusCode())->toBe(200)
            ->and($this->lastFilters?->rows)->toBe(40);
        $dom = new \DOMDocument();
        expect(@$dom->loadHTML((string) $response->getContent()))->toBeTrue();
        $xpath = new \DOMXPath($dom);
        expect($xpath->query('//table[@id="administration-list"]/tbody/tr')->length)->toBe(40);
        $selected = $xpath->query('//select[@name="rows"]/option[@selected]')->item(0);
        expect($selected?->getAttribute('value'))->toBe('-1')
            ->and(trim((string) $selected?->textContent))->toBe('Default (40)');
        // Pagination keeps asking for the configured size.
        expect($xpath->query('//a[@rel="next"]')->item(0)->getAttribute('href'))->toContain('rows=-1')
            ->and($xpath->query('//form[@aria-describedby="administration-list-selection"]')->item(0)?->getAttribute('action'))->toBe('/data-collection/queries/actions/delete');
    }
    expect(get(ListScreen::DataQueries, '?rows=5000')->getStatusCode())->toBe(200)
        ->and($this->lastFilters?->rows)->toBe(5000);
});

test('network counts are grouped and runtime is rounded', function (): void {
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) get(ListScreen::Networks, '?rows=10')->getContent()))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    $columns = array_keys(ListScreen::Networks->columns());
    // The first cell holds the row's selection checkbox.
    $cells = array_map(static fn(\DOMNode $cell): string => trim($cell->textContent), iterator_to_array($xpath->query('//table[@id="administration-list"]/tbody/tr[1]/td[not(.//input[@type="checkbox"])]')));
    $row = array_combine($columns, $cells);
    expect($row['total_ips'])->toBe('65,536')
        ->and($row['up_hosts'])->toBe('1,234')
        ->and($row['pending'])->toBe('1,000')
        ->and($row['snmp_hosts'])->toBe('0')
        ->and($row['last_runtime'])->toBe('12.35');
});

function preferences(): ListPreferences
{
    $preferences = test()->createStub(ListPreferences::class);
    $preferences->method('load')->willReturnCallback(function (ListScreen $screen): ?array {
        ++test()->preferenceLoads;

        return test()->remembered[$screen->value] ?? null;
    });
    $preferences->method('save')->willReturnCallback(function (ListScreen $screen, array $filters): void {
        if (test()->preferenceFailure) {
            throw new \RuntimeException('settings table credentials must stay private');
        }
        test()->preferenceSaves = [...test()->preferenceSaves, [$screen->value, $filters]];
        test()->remembered = array_replace(test()->remembered, [$screen->value => $filters]);
    });

    return $preferences;
}

function get(ListScreen $screen, string $query = ''): Response
{
    return test()->kernel->handle(Request::create(substr($screen->path(), 7) . $query));
}
