<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\SecurityActor;
use Kadupul\IdentityAccess\Contract\ViewerAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use Kadupul\IdentityAccess\Contract\RealmGrants;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\PluginConsoleMenu;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * The console menu for Symfony pages, exposed to Twig as console_menu().
 *
 * The menu is display only. Every route still authorizes its own request, so
 * hiding an entry here never grants or removes access.
 */
final class LegacyConsoleMenu
{
    /**
     * The online $menu from include/global_arrays.php, keyed by
     * page with the realm $user_auth_realm_filenames assigns it. Symfony
     * requests do not load the legacy bootstrap that builds that array, so
     * ConsoleMenuTest keeps this copy in step with the source.
     */
    public const array SECTIONS = [
        'Main Console' => [
            'index.php' => ['Console Page', 8],
        ],
        'Create' => [
            'graphs_new.php' => ['New Graphs', 5],
            'app.php/inventory/devices/new' => ['New Device', 3],
        ],
        'Management' => [
            'host.php' => ['Devices', 3],
            'sites.php' => ['Sites', 3],
            'tree.php' => ['Trees', 4],
            'graphs.php' => ['Graphs', 5],
            'data_sources.php' => ['Data Sources', 3],
            'aggregate_graphs.php' => ['Aggregates', 5],
            'app.php/alerting/rules' => ['Alert Rules', 29],
            'app.php/alerting/incidents' => ['Alert Incidents', 30],
        ],
        'Data Collection' => [
            'pollers.php' => ['Data Collectors', 3],
            'data_queries.php' => ['Data Queries', 13],
            'data_input.php' => ['Data Input Methods', 2],
        ],
        'Templates' => [
            'host_templates.php' => ['Device', 12],
            'graph_templates.php' => ['Graph', 10],
            'data_templates.php' => ['Data Source', 11],
            'aggregate_templates.php' => ['Aggregate', 5],
            'color_templates.php' => ['Color', 5],
        ],
        'Automation' => [
            'automation_networks.php' => ['Networks', 23],
            'automation_devices.php' => ['Discovered Devices', 23],
            'automation_templates.php' => ['Device Rules', 23],
            'automation_graph_rules.php' => ['Graph Rules', 23],
            'automation_tree_rules.php' => ['Tree Rules', 23],
        ],
        'Presets' => [
            'data_source_profiles.php' => ['Data Profiles', 9],
            'automation_snmp.php' => ['SNMP', 23],
            'cdef.php' => ['CDEFs', 14],
            'vdef.php' => ['VDEFs', 14],
            'color.php' => ['Colors', 5],
            'gprint_presets.php' => ['GPRINTs', 5],
        ],
        'Import/Export' => [
            'templates_import.php' => ['Import Templates', 17],
            'package_import.php' => ['Import Packages', 17],
            'templates_export.php' => ['Export Templates', 16],
        ],
        'Configuration' => [
            'settings.php' => ['Settings', 15],
            'user_admin.php' => ['Users', 1],
            'user_group_admin.php' => ['User Groups', 1],
            'user_domains.php' => ['User Domains', 1],
        ],
        'Utilities' => [
            'utilities.php' => ['System Utilities', 15],
            'links.php' => ['External Links', 15],
        ],
        'Troubleshooting' => [
            'data_debug.php' => ['Data Sources', 15],
        ],
    ];

    /** The $menu global_arrays.php builds for a collector that is not online. */
    public const array OFFLINE_SECTIONS = [
        'Management' => [
            'app.php/inventory/devices' => ['Devices', 3],
        ],
        'Data Collection' => [
            'pollers.php' => ['Data Collectors', 3],
        ],
        'Configuration' => [
            'settings.php' => ['Settings', 15],
        ],
        'Utilities' => [
            'utilities.php' => ['System Utilities', 15],
        ],
    ];

    /** Console-style external links use realm 10000 + link id, as in draw_menu(). */
    private const int LINK_REALM_OFFSET = 10000;

    /** @var list<array{label: string, items: list<array{label: string, path: string}>}>|null */
    private ?array $sections = null;

    /** Wires the console access, configuration, database, translator, plugin menu entries and logger the menu is built from. */
    public function __construct(
        private readonly ConsoleAccess $console,
        private readonly LegacyConfiguration $configuration,
        private readonly DatabaseConnection $database,
        private readonly TranslatorInterface $translator,
        private readonly PluginConsoleMenu $plugins,
        private readonly LoggerInterface $logger,
        private readonly ?SecurityActor $security = null,
        private readonly ?ViewerAccess $viewers = null,
    ) {}

    /**
     * Sections the signed-in console user may see, with translated labels.
     * Sections without a visible item are omitted.
     *
     * @return list<array{label: string, items: list<array{label: string, path: string}>}>
     */
    #[AsTwigFunction('console_menu')]
    public function sections(): array
    {
        return $this->sections ??= $this->build();
    }

    /**
     * Accept only a page below the installation root: a PHP script name with an
     * optional route path and query. Schemes, protocol-relative and absolute
     * paths, traversal, backslashes and control characters are rejected.
     */
    public static function isAppPath(string $path): bool
    {
        return preg_match('~\A[a-z0-9_]+\.php(?:/[a-z0-9_-]+)*(?:\?[a-z0-9_]+=[0-9]+)?\z~D', $path) === 1;
    }

    /**
     * Accept a plugin script as plugins add it to $menu: plugins/<name>/ and a
     * PHP file, with an optional query of plain names and values.
     */
    public static function isPluginPath(string $path): bool
    {
        return preg_match('~\Aplugins/[A-Za-z0-9_-]+/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.php(?:\?[A-Za-z0-9_]+=[A-Za-z0-9_-]*(?:&[A-Za-z0-9_]+=[A-Za-z0-9_-]*)*)?\z~D', $path) === 1;
    }

    /** Existing PHP URLs remain available for forms and advanced operations. */
    public static function listPath(string $script): string
    {
        foreach (ListScreen::cases() as $screen) {
            if ($screen->legacyScript() === $script && $screen->legacyQuery() === []) {
                return $screen->path();
            }
        }
        foreach (CatalogScreen::cases() as $screen) {
            if (!$screen->scoped() && !$screen->metadataView() && $screen->legacyScript() === $script) {
                return $screen->path();
            }
        }
        return $script;
    }

    /** @return list<array{label: string, items: list<array{label: string, path: string}>}> */
    private function build(): array
    {
        // Grants come from the adapter that identified the console actor, so a
        // replacement that cannot report them hides the menu.
        if (!$this->console instanceof RealmGrants) {
            return [];
        }
        // A guest page's guest session has no console; checking it as a
        // console account would revoke the session it is browsing with.
        $current = $this->security?->current();
        if ($current !== null && $this->viewers?->isGuest($current) === true) {
            return [];
        }
        $online = $this->primaryOnline();
        $definition = $online ? self::SECTIONS : self::OFFLINE_SECTIONS;
        try {
            $actor = $this->console->consoleActor();
            if ($actor === null) {
                return [];
            }
            $links = $this->consoleLinks();
            $plugins = $this->pluginEntries($actor->id);
            $realms = array_column($plugins, 'realm');
            foreach ($definition as $items) {
                foreach ($items as [, $realm]) {
                    $realms[] = $realm;
                }
            }
            if ($definition === self::SECTIONS) {
                array_push($realms, 21, 22, 101);
            }
            foreach ($links as $link) {
                $realms[] = self::LINK_REALM_OFFSET + $link['id'];
            }
            $granted = array_flip($this->console->grantedRealms($actor, $realms));
        } catch (\RuntimeException) {
            // The page's own authorization has already passed; a failed
            // display lookup hides the menu instead of failing the page.
            return [];
        }

        $sections = [];
        foreach ($definition as $section => $items) {
            $visible = [];
            foreach ($items as $path => [$label, $realm]) {
                if (isset($granted[$realm])) {
                    $destination = $online ? self::listPath($path) : $path;
                    if ($online && $path === 'utilities.php') {
                        $destination = 'app.php/utilities';
                    }
                    $visible[] = ['label' => $this->translator->trans($label, [], 'menu'), 'path' => $destination];
                }
            }
            $sections[$section] = ['label' => $this->translator->trans($section, [], 'menu'), 'items' => $visible];
        }

        if ($definition === self::SECTIONS) {
            foreach ([CatalogScreen::AdminReports, CatalogScreen::MyReports, CatalogScreen::Plugins] as $screen) {
                if (isset($granted[$screen->realm()])) {
                    $section = $screen === CatalogScreen::Plugins ? 'Configuration' : 'Reports';
                    $sections[$section] ??= ['label' => $this->translator->trans($section, [], 'menu'), 'items' => []];
                    $sections[$section]['items'][] = ['label' => $this->translator->trans($screen->title(), [], 'management'), 'path' => $screen->path()];
                }
            }
        }

        foreach ($links as $link) {
            if (!isset($granted[self::LINK_REALM_OFFSET + $link['id']])) {
                continue;
            }
            // Operator-entered names are shown as stored, never translated.
            $section = $link['section'] !== '' ? $link['section'] : 'External Links';
            $sections[$section] ??= ['label' => $link['section'] !== '' ? $link['section'] : $this->translator->trans('External Links', [], 'menu'), 'items' => []];
            $sections[$section]['items'][] = ['label' => $link['title'], 'path' => 'link.php?id=' . $link['id']];
        }

        foreach ($plugins as $entry) {
            if (!isset($granted[$entry['realm']])) {
                continue;
            }
            // Plugin labels are shown as given; Twig escapes them like any text.
            $label = in_array($entry['section'], self::namedSections(), true) ? $this->translator->trans($entry['section'], [], 'menu') : $entry['section'];
            $sections[$entry['section']] ??= ['label' => $label, 'items' => []];
            $sections[$entry['section']]['items'][] = ['label' => $entry['label'], 'path' => $entry['path']];
        }

        $menu = [];
        foreach ($sections as $section) {
            $section['items'] = array_values(array_filter($section['items'], static fn(array $item): bool => self::isAppPath($item['path']) || self::isPluginPath($item['path'])));
            if ($section['items'] !== []) {
                $menu[] = $section;
            }
        }

        return $menu;
    }

    /**
     * Legacy pages show the full menu on the primary and on a remote collector
     * whose $config['connection'] is online. For a remote collector, values()
     * normally refuses unavailable primary routes. The home page also admits
     * offline/recovery sessions and reports their connection state explicitly.
     */
    private function primaryOnline(): bool
    {
        try {
            $values = $this->configuration->values();
        } catch (\RuntimeException) {
            return false;
        }

        return ($values['connection_status'] ?? 'online') === 'online';
    }

    /**
     * What plugins added to the legacy $menu. Built-in items, plugins.php and
     * console links are already drawn above, and an entry needs a positive realm
     * and a relative script path. A failing worker leaves the built-in menu.
     *
     * @return list<array{section: string, label: string, path: string, realm: int}>
     */
    private function pluginEntries(int $actorId): array
    {
        try {
            $entries = $this->plugins->entries($actorId, self::namedSections());
        } catch (\RuntimeException $error) {
            $this->logger->warning('Plugin console menu entries are unavailable; showing the built-in menu. class={class}', ['class' => $error::class]);
            return [];
        }
        $builtIn = ['plugins.php' => true];
        foreach ([self::SECTIONS, self::OFFLINE_SECTIONS] as $definition) {
            foreach ($definition as $items) {
                $builtIn += array_fill_keys(array_keys($items), true);
            }
        }
        $added = [];
        foreach ($entries as $entry) {
            if (isset($builtIn[$entry['path']]) || str_starts_with($entry['path'], 'link.php?')
                || $entry['realm'] === null || $entry['realm'] <= 0
                || !self::isAppPath($entry['path']) && !self::isPluginPath($entry['path'])) {
                continue;
            }
            $added[] = $entry;
        }

        return $added;
    }

    /**
     * Sections this menu labels itself, which a plugin entry joins in any locale.
     *
     * @return list<string>
     */
    private static function namedSections(): array
    {
        return [...array_keys(self::SECTIONS), 'Reports', 'External Links'];
    }

    /** @return list<array{id: int, title: string, section: string}> */
    private function consoleLinks(): array
    {
        try {
            $query = $this->database->get()->query("SELECT id, title, extendedstyle FROM external_links
                WHERE style = 'CONSOLE' AND enabled = 'on'
                ORDER BY extendedstyle, sortorder, id");
        } catch (\RuntimeException) {
            // draw_menu() skips links when the table is absent; so does this.
            return [];
        }
        if ($query === false) {
            return [];
        }
        $links = [];
        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = $row['id'] ?? 0;
            $title = $row['title'] ?? '';
            $section = $row['extendedstyle'] ?? '';
            $links[] = [
                'id' => is_scalar($id) ? (int) $id : 0,
                'title' => is_scalar($title) ? (string) $title : '',
                'section' => is_scalar($section) ? (string) $section : '',
            ];
        }

        return $links;
    }
}
