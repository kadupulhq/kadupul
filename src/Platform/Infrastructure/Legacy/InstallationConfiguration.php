<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Package\PackageVerifier;
use Symfony\Component\HttpFoundation\RequestStack;

final class InstallationConfiguration implements LegacyConfiguration
{
    /** @var array<string, mixed>|null */
    private ?array $configuration = null;

    /** @var array<string, mixed>|null */
    private ?array $settings = null;

    public function __construct(private readonly string $projectDir, private readonly ?RequestStack $requests = null) {}

    /** @return array<string, mixed> */
    #[\Override]
    public function values(): array
    {
        if ($this->configuration !== null) {
            if (isset($this->configuration['connection_status']) && !in_array(
                $this->requests?->getCurrentRequest()?->attributes->get('_route'),
                ['platform_console', 'platform_help'],
                true,
            )) {
                throw new \RuntimeException('Console collector routing cannot be reused by another workflow.');
            }
            if (($this->configuration['collector_id'] ?? 1) !== 1 && !isset($this->configuration['connection_status'])) {
                $this->requireOnlinePrimaryRoute();
            }
            return $this->configuration;
        }
        $settings = $this->load();
        $pollerId = $settings['poller_id'] ?? 1;
        $values = [
            'collector_id' => is_scalar($pollerId) ? (int) $pollerId : 0,
            'root' => $this->projectDir,
            'forced_locale' => $settings['i18n_force_language'] ?? null,
            'host' => $settings['database_hostname'] ?? 'localhost', 'port' => $settings['database_port'] ?? 3306,
            'database' => $settings['database_default'] ?? '', 'username' => $settings['database_username'] ?? '', 'password' => $settings['database_password'] ?? '',
            'read_username' => $settings['database_read_username'] ?? '', 'read_password' => $settings['database_read_password'] ?? '',
            'ssl' => $settings['database_ssl'] ?? false, 'ssl_key' => $settings['database_ssl_key'] ?? '',
            'ssl_cert' => $settings['database_ssl_cert'] ?? '', 'ssl_ca' => $settings['database_ssl_ca'] ?? '',
            'session_name' => $settings['cacti_session_name'] ?? 'Cacti', 'database_sessions' => (bool) ($settings['cacti_db_session'] ?? false),
            'cookie_domain' => $settings['cacti_cookie_domain'] ?? '', 'url_path' => $settings['url_path'] ?? '/',
            'proxy_headers' => $settings['proxy_headers'] ?? [],
            'proxy_trusted_addresses' => $settings['proxy_trusted_addresses'] ?? [],
            'auth_login_timing_floor_ms' => $settings['auth_login_timing_floor_ms'] ?? null,
            'path_two_factor_key' => $settings['path_two_factor_key'] ?? null,
        ];
        if ($values['collector_id'] < 1) {
            throw new \RuntimeException('Invalid collector identity.');
        }
        if (in_array($this->requests?->getCurrentRequest()?->attributes->get('_route'), ['platform_console', 'platform_help'], true)) {
            return $this->configuration = ConsoleInstallation::select($values, $this->databaseTargets());
        }
        if ($values['collector_id'] !== 1) {
            $this->requireOnlinePrimaryRoute();
            if (($settings['rdatabase_type'] ?? 'mysql') !== 'mysql' || self::isBlank($settings['rdatabase_hostname'] ?? null) || self::isBlank($settings['rdatabase_default'] ?? null) || !isset($settings['rdatabase_username'], $settings['rdatabase_password']) || ($settings['conn_mode'] ?? '') === 'offline') {
                throw new \RuntimeException('Online primary configuration is required for collector administration.');
            }
            $primary = array_replace($values, [
                'host' => $settings['rdatabase_hostname'], 'database' => $settings['rdatabase_default'],
                'username' => $settings['rdatabase_username'], 'password' => $settings['rdatabase_password'],
                'port' => $settings['rdatabase_port'] ?? 3306, 'ssl' => $settings['rdatabase_ssl'] ?? false,
                'ssl_key' => $settings['rdatabase_ssl_key'] ?? '', 'ssl_cert' => $settings['rdatabase_ssl_cert'] ?? '', 'ssl_ca' => $settings['rdatabase_ssl_ca'] ?? '',
            ]);
            CollectorSiteDatabase::verify($values, $primary);
            $values = $primary;
        }
        return $this->configuration = $values;
    }

    /**
     * Credential sets for command-line tools. Unlike values(), this never
     * swaps in the primary for the local set: a collector-side tool must be
     * able to address either database explicitly.
     *
     * @return array{collector_id: int, local: array<string, mixed>, main: ?array<string, mixed>}
     */
    public function databaseTargets(): array
    {
        $settings = $this->load();
        $local = [
            'host' => $settings['database_hostname'] ?? 'localhost', 'port' => $settings['database_port'] ?? 3306,
            'database' => $settings['database_default'] ?? '', 'username' => $settings['database_username'] ?? '', 'password' => $settings['database_password'] ?? '',
            'ssl' => $settings['database_ssl'] ?? false, 'ssl_key' => $settings['database_ssl_key'] ?? '', 'ssl_cert' => $settings['database_ssl_cert'] ?? '', 'ssl_ca' => $settings['database_ssl_ca'] ?? '',
        ];
        $rawCollector = $settings['poller_id'] ?? 1;
        $collector = is_scalar($rawCollector) ? (int) $rawCollector : 0;
        if ($collector < 1) {
            throw new \RuntimeException('Invalid collector identity.');
        }
        if ($collector === 1) {
            return ['collector_id' => 1, 'local' => $local, 'main' => $local];
        }
        $main = null;
        // An offline collector must not reach the main database, even when
        // its remote credentials are still present in config.php.
        if (($settings['conn_mode'] ?? '') !== 'offline' && ($settings['rdatabase_type'] ?? 'mysql') === 'mysql' && !self::isBlank($settings['rdatabase_hostname'] ?? null) && !self::isBlank($settings['rdatabase_default'] ?? null) && isset($settings['rdatabase_username'], $settings['rdatabase_password'])) {
            $main = [
                'host' => $settings['rdatabase_hostname'], 'port' => $settings['rdatabase_port'] ?? 3306, 'database' => $settings['rdatabase_default'],
                'username' => $settings['rdatabase_username'], 'password' => $settings['rdatabase_password'],
                'ssl' => $settings['rdatabase_ssl'] ?? false, 'ssl_key' => $settings['rdatabase_ssl_key'] ?? '', 'ssl_cert' => $settings['rdatabase_ssl_cert'] ?? '', 'ssl_ca' => $settings['rdatabase_ssl_ca'] ?? '',
            ];
        }

        return ['collector_id' => $collector, 'local' => $local, 'main' => $main];
    }

    /** Public URL metadata only; never opens a database for a login redirect. */
    public function urlPath(): string
    {
        $path = $this->load()['url_path'] ?? '/';
        if (!is_string($path) || !str_starts_with($path, '/') || str_starts_with($path, '//')
            || str_contains($path, '\\') || preg_match('/[\x00-\x20?#]/', $path) !== 0) {
            throw new \RuntimeException('Invalid installation URL path.');
        }

        return rtrim($path, '/');
    }

    private static function isBlank(mixed $value): bool
    {
        return \in_array($value, [null, false, 0, 0.0, '', '0', []], true);
    }

    /**
     * The package verifier, with the expanded-size limit lib/import.php uses:
     * include/config.php may raise it with IMPORT_PACKAGE_MAX_EXPANDED_BYTES.
     */
    public function packageVerifier(): PackageVerifier
    {
        $this->load();
        $limit = defined('IMPORT_PACKAGE_MAX_EXPANDED_BYTES') ? constant('IMPORT_PACKAGE_MAX_EXPANDED_BYTES') : null;
        // lib/import.php casts the constant to an integer; a value that is not a number keeps the default.
        $limit = is_numeric($limit) ? (int) $limit : PackageVerifier::DEFAULT_MAX_EXPANDED_BYTES;

        return new PackageVerifier(maxExpandedBytes: $limit);
    }

    /**
     * config.php is read once per instance, so values() and databaseTargets()
     * derive from the same load. A refused load is not kept and is refused
     * again on the next call.
     *
     * @return array<string, mixed>
     */
    private function load(): array
    {
        return $this->settings ??= $this->read();
    }

    /**
     * Variables that include/config.php defines. Trusted installation
     * configuration only; never load global.php or a page.
     *
     * @return array<string, mixed>
     */
    private function read(): array
    {
        // config.php may write into $config, as it does under global.php.
        $config = [];
        $path = $this->projectDir . '/include/config.php';
        if (!is_file($path)) {
            throw new \RuntimeException('Installation configuration is required.');
        }
        require $path;
        if (($database_type ?? 'mysql') !== 'mysql') {
            throw new \RuntimeException('The Symfony application requires the primary MySQL installation.');
        }
        unset($path);

        return get_defined_vars();
    }

    private function requireOnlinePrimaryRoute(): void
    {
        $route = $this->requests?->getCurrentRequest()?->attributes->get('_route');
        if (!in_array($route, [
            'inventory_sites', 'inventory_sites_json', 'inventory_sites_legacy', 'inventory_site_edit', 'inventory_site_create', 'inventory_site_action',
            'navigation_links', 'navigation_links_legacy', 'navigation_link_create', 'navigation_link_edit', 'navigation_link_action',
            'platform_help', 'platform_about', 'platform_about_legacy',
            'platform_utilities', 'platform_utilities_legacy', 'platform_utility_maintenance',
            // clog.php, clog_user.php, link.php and help.php served collectors too.
            'platform_logs', 'platform_logs_user', 'platform_logs_legacy', 'platform_logs_user_legacy', 'platform_log_purge', 'platform_help_legacy',
            'navigation_link_view', 'navigation_link_view_legacy',
            'platform_diagnostics_menu', 'platform_diagnostics_summary', 'platform_diagnostics_database', 'platform_diagnostics_database_settings', 'platform_diagnostics_database_status', 'platform_diagnostics_php', 'platform_diagnostics_changelog', 'platform_diagnostics_boost', 'platform_diagnostics_poller_cache', 'platform_diagnostics_data_query_cache',
            'management_graph_items', 'management_graph_data_sources', 'management_aggregate_members', 'management_data_source_definitions', 'management_data_source_graphs', 'management_report_items', 'management_my_report_items', 'management_tree_items', 'management_collector_devices', 'management_network_devices', 'management_graph_input_items', 'management_query_data_sources', 'management_query_graph_suggestions', 'management_query_data_suggestions', 'management_query_device_templates', 'management_graph_device_templates', 'management_snmp_mibs', 'management_mib_objects', 'management_mib_conventions', 'management_mib_notification_attributes', 'management_graphs', 'management_data_sources', 'management_aggregate_graphs', 'management_reports', 'management_my_reports', 'management_plugins', 'management_graph_template_items', 'management_graph_template_inputs', 'management_device_template_graphs', 'management_data_query_graphs',
            'relationships_user_group_memberships', 'relationships_group_members', 'relationships_user_graphs_permissions', 'relationships_user_devices_permissions', 'relationships_user_templates_permissions', 'relationships_user_trees_permissions', 'relationships_group_graphs_permissions', 'relationships_group_devices_permissions', 'relationships_group_templates_permissions', 'relationships_group_trees_permissions', 'relationships_user_realm_grants', 'relationships_user_display_preferences', 'relationships_user_graph_preferences', 'relationships_user_time_preferences', 'relationships_user_login_options', 'relationships_group_realm_grants', 'relationships_group_display_preferences', 'relationships_group_graph_preferences', 'relationships_group_time_preferences', 'relationships_group_login_options', 'relationships_device_template_queries', 'relationships_data_template_definitions', 'relationships_aggregate_template_items', 'relationships_snmp_option_entries', 'relationships_graph_rule_device_criteria', 'relationships_graph_rule_query_criteria', 'relationships_tree_rule_device_criteria', 'relationships_tree_rule_steps', 'relationships_receiver_subscriptions', 'relationships_receiver_history',
            'admin_users', 'admin_user_groups', 'admin_user_domains', 'admin_discovered_devices', 'admin_collectors', 'admin_trees', 'admin_rrd_candidates', 'admin_snmp_objects', 'admin_snmp_notifications', 'admin_login_history', 'admin_device_templates', 'admin_graph_templates', 'admin_data_templates', 'admin_aggregate_templates',
            'account_profile', 'account_profile_reset', 'account_profile_logout_everywhere', 'account_profile_legacy', 'account_api_tokens', 'account_api_token_revoke',
            'user_domain_create', 'user_domain_edit', 'user_domain_action', 'user_domain_legacy',
            'user_admin_create', 'user_admin_edit', 'user_admin_permissions', 'user_admin_action', 'user_admin_legacy',
            'user_group_create', 'user_group_edit', 'user_group_permissions', 'user_group_action', 'user_group_legacy',
            'admin_data_queries', 'admin_snmp_options', 'admin_graph_rules', 'admin_tree_rules', 'admin_networks', 'admin_notification_receivers',
            'platform_settings', 'platform_settings_tab', 'platform_settings_test_email', 'platform_settings_legacy',
            'reporting_reports_admin', 'reporting_reports_user', 'reporting_report_create', 'reporting_report_edit', 'reporting_report_preview', 'reporting_report_send', 'reporting_report_item_create', 'reporting_report_item_edit', 'reporting_report_item_operation', 'reporting_report_options', 'reporting_report_action', 'reporting_reports_legacy',
            // pollers.php and managers.php served collectors from the online primary; their replacements do too.
            'collection_collectors_legacy', 'collection_collector_edit', 'collection_collector_connection_test', 'collection_collector_timezones', 'collection_collector_action',
            'notification_receivers_legacy', 'notification_receiver_create', 'notification_receiver_edit', 'notification_receiver_action', 'notification_receiver_notifications', 'notification_receiver_forwarding', 'notification_receiver_logs', 'notification_receiver_log_purge',
            'extensions_plugins', 'extensions_plugins_legacy', 'extensions_plugin_action', 'extensions_plugin_uninstall',
            // Spike removal works on the collector's own RRD files, as spikekill.php did; the RRD Cleaner answers 409 there.
            'graphing_spike_removal', 'graphing_spike_removal_legacy', 'platform_rrd_cleaner', 'platform_rrd_cleaner_action', 'platform_rrd_cleaner_rescan', 'platform_rrd_cleaner_legacy',
            'graph_vdefs', 'graph_vdef_create', 'graph_vdef_edit', 'graph_vdef_item_edit', 'graph_vdef_item_delete', 'graph_vdef_item_reorder', 'graph_vdef_action', 'graph_vdef_legacy',
        ], true)) {
            throw new \RuntimeException('The Symfony application requires the primary MySQL installation outside supported online collector administration routes.');
        }
    }

    /**
     * The values global.php derives from this installation's include/
     * directory and config.php. The include path is the directory global.php
     * runs from, so it is resolved the way __FILE__ is.
     */
    public function platform(): \Kadupul\Platform\Contract\PlatformConfiguration
    {
        $settings = $this->load();
        $includeDirectory = realpath($this->projectDir . '/include');
        if ($includeDirectory === false) {
            throw new \RuntimeException('Installation include directory is required.');
        }

        return \Kadupul\Platform\Contract\PlatformConfiguration::fromBootstrap(
            $includeDirectory,
            $settings['poller_id'] ?? null,
            \array_key_exists('url_path', $settings) ? $settings['url_path'] : '/cacti/',
            PHP_OS,
        );
    }
}
