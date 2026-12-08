<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\Platform\Infrastructure\Legacy\UtilityFragments;

// worker-io.php refuses a non-CLI request before anything else runs.
require_once __DIR__ . '/worker-io.php';

// The System Utilities parts that plugins still shape. utilities.php ran
// these hooks; the menu definition below is its utilities() function, with
// links to the Symfony views and maintenance forms that replaced its actions.
// Started by LegacyUtilityExtensions for GET and HEAD requests only; only
// the page mode receives the request's query, for utilities_action plugins.
define('CACTI_LINK_SYNC_PERMISSIONS', true);
$consoleHandoff = [
    'page' => 'utilities.php',
    'path' => 'page_path',
    'suffix' => '/utilities.php',
    'keys' => ['mode', 'action', 'tab', 'term', 'any'],
    'valid' => static fn(array $command): bool => kadupul_utilities_valid($command),
    'realm' => 15,
    'run' => static fn(array $command): array => kadupul_utilities_run($command),
    'json' => JSON_INVALID_UTF8_SUBSTITUTE,
    'realm_denial' => true,
    // The checked action wins over the forwarded query a plugin action reads.
    'query' => static fn(array $command): array => ($command['mode'] ?? null) === 'page' && is_string($command['action'] ?? null) ? ['action' => $command['action']] : [],
];
require __DIR__ . '/legacy-console-handoff.php';

/** @param array<string, mixed> $command */
function kadupul_utilities_valid(array $command): bool
{
    $text = static fn(mixed $value, int $limit): bool => is_string($value) && strlen($value) <= $limit && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1;

    return match ($command['mode'] ?? null) {
        'page' => $text($command['action'] ?? null, 255) && !array_key_exists('tab', $command) && !array_key_exists('term', $command),
        // The tab names utilities.php accepted: get_filter_request_var('tab') with /^([a-z_A-Z]+)$/.
        'tech' => is_string($command['tab'] ?? null) && preg_match('/\A[a-z_A-Z]{1,64}\z/D', $command['tab']) === 1 && !array_key_exists('action', $command),
        'hosts' => $text($command['term'] ?? null, 255) && is_bool($command['any'] ?? null) && !array_key_exists('action', $command),
        default => false,
    };
}

/**
 * @param array<string, mixed> $command
 * @return array<string, mixed>
 */
function kadupul_utilities_run(array $command): array
{
    require_once __DIR__ . '/../lib/snmpagent.php';

    if ($command['mode'] === 'hosts') {
        // get_allowed_ajax_hosts() reads the term from the request and prints JSON.
        set_request_var('term', $command['term']);
        $json = UtilityFragments::capture(static fn() => get_allowed_ajax_hosts($command['any']));
        $hosts = json_decode($json === '' ? '[]' : $json, true, 4, JSON_THROW_ON_ERROR);

        return ['hosts' => is_array($hosts) ? $hosts : []];
    }

    $result = $command['mode'] === 'tech' ? kadupul_utilities_tech($command['tab']) : kadupul_utilities_page($command['action']);

    return $result + ['policies' => CactiSecureHeaders::contentSecurityPolicies()];
}

/** @return array<string, mixed> */
function kadupul_utilities_tech(string $tab): array
{
    // The request state view_tech left for the hooks.
    set_request_var('action', 'view_tech');
    set_request_var('tab', $tab);
    $_SESSION['sess_ts_tabs'] = $tab;

    $fragments = ['tabs' => UtilityFragments::capture(static fn() => api_plugin_hook('utilities_tab'))];
    // view_tech ran this hook, with no argument, only on the summary tab.
    $fragments['version'] = $tab === 'summary' ? UtilityFragments::capture(static fn() => api_plugin_hook_function('custom_version_info')) : '';

    return kadupul_utilities_protect($fragments);
}

/** @return array<string, mixed> */
function kadupul_utilities_page(string $action): array
{
    // utilities_array plugins read and extend the global $utilities, as before.
    $config = $GLOBALS['config'];

    set_request_var('action', $action);
    $handled = null;
    $output = UtilityFragments::capture(static function () use ($action, &$handled): void {
        $handled = api_plugin_hook_function('utilities_action', $action);
    });

    // utilities.php drew the menu only when the hook returned a false value;
    // otherwise the plugin's own output was the whole page.
    if ($handled) {
        return kadupul_utilities_protect(['document' => $output]);
    }

    $GLOBALS['utilities'] = kadupul_utilities_define(is_array($GLOBALS['utilities'] ?? null) ? $GLOBALS['utilities'] : [], (int) $config['poller_id'] === 1, snmpagent_enabled());
    $before = $output . UtilityFragments::capture(static fn() => api_plugin_hook('utilities_array'));

    $sections = [];
    foreach (is_array($GLOBALS['utilities']) ? $GLOBALS['utilities'] : [] as $header => $content) {
        if (!is_array($content)) {
            continue;
        }
        $entries = [];
        foreach ($content as $title => $details) {
            if (!is_array($details)) {
                continue;
            }
            // The same online filter utilities() applied while printing.
            if ((isset($details['mode']) && $details['mode'] == 'online' && $config['connection'] == 'online') || !isset($details['mode'])) {
                $note = is_array($details['note'] ?? null) ? $details['note'] : [];
                $entries[] = [
                    'title' => (string) $title,
                    'description' => is_scalar($details['description'] ?? null) ? (string) $details['description'] : '',
                    'link' => is_string($details['link'] ?? null) ? $details['link'] : '',
                    'post' => ($details['post'] ?? false) === true,
                    'note' => is_scalar($note['message'] ?? null) ? (string) $note['message'] : '',
                    'note_class' => is_scalar($note['class'] ?? null) ? (string) $note['class'] : '',
                ];
            }
        }
        if ($entries !== []) {
            $sections[] = ['header' => (string) $header, 'entries' => $entries];
        }
    }
    // utilities_list printed rows into the menu table after the last entry.
    $after = UtilityFragments::capture(static fn() => api_plugin_hook('utilities_list'));

    $csrf = ['name' => '', 'token' => ''];
    if (empty($GLOBALS['csrf']['disable'])) {
        $csrf = ['name' => (string) $GLOBALS['csrf']['input-name'], 'token' => (string) csrf_get_tokens()];
    }

    return [
        'heading' => __('Kadupul System Utilities'),
        'sections' => $sections,
        'messages' => kadupul_utilities_messages(),
        'csrf' => $csrf,
    ] + kadupul_utilities_protect(['before' => $before, 'after' => $after]);
}

/**
 * The messages raise_message() stored for the next page, which top_header()
 * would have shown here. Reading them clears them, as it did.
 *
 * @return list<array{text: string, error: bool}>
 */
function kadupul_utilities_messages(): array
{
    $stored = $_SESSION['sess_messages'] ?? [];
    $messages = [];
    if (is_string($stored)) {
        $messages[] = ['text' => $stored, 'error' => true];
    } elseif (is_array($stored)) {
        foreach ($stored as $message) {
            if (is_array($message) && is_scalar($message['message'] ?? null)) {
                $messages[] = ['text' => (string) $message['message'], 'error' => (int) ($message['level'] ?? MESSAGE_LEVEL_NONE) >= MESSAGE_LEVEL_ERROR];
            }
        }
    }
    clear_messages();

    return $messages;
}

/**
 * @param array<string, string> $fragments
 * @return array<string, string>
 */
function kadupul_utilities_protect(array $fragments): array
{
    if (!empty($GLOBALS['csrf']['disable']) || empty($GLOBALS['csrf']['rewrite'])) {
        return $fragments;
    }

    return UtilityFragments::protect($fragments, static fn(string $html): string => csrf_ob_handler($html, PHP_OUTPUT_HANDLER_FINAL));
}

/**
 * utilities() from utilities.php. Plugins see and may change these entries
 * in utilities_array, as before. View User Log's Clear and the notification
 * log's Purge were buttons on views that Symfony now serves; they are entries
 * here. Maintenance entries post to the Symfony form for the operation.
 *
 * @param array<mixed> $utilities
 * @return array<mixed>
 */
function kadupul_utilities_define(array $utilities, bool $mainCollector, bool $snmpAgent): array
{
    $utilities[__('Technical Support')] = array(
        __('Technical Support') => array(
            'link'  => 'app.php/utilities/system/summary',
            'description' => __('Kadupul technical support page.  Used by developers and technical support persons to assist with issues in Kadupul.  Includes checks for common configuration issues.')
        ),
        __('Log Administration') => array(
            'link'  => 'clog.php',
            'description' => __('The Kadupul Log stores statistics, error and other messages depending on system settings.  This information can be used to identify problems with the poller and application.')
        ),
        __('View User Log') => array(
            'link'  => 'app.php/utilities/login-history',
            'description' => __('Allows Administrators to browse the user log.  Administrators can filter and export the log as well.')
        ),
        __('Clear User Log') => array(
            'link'  => 'app.php/utilities/maintenance/user-log',
            'post'  => true,
            'description' => ''
        ),
    );

    $utilities[__('Poller Cache Administration')] = array(
        __('View Poller Cache') => array(
            'link'  => 'app.php/utilities/system/poller-cache',
            'description' => __('This is the data that is being passed to the poller each time it runs. This data is then in turn executed/interpreted and the results are fed into the RRDfiles for graphing or the database for display.')
        ),
        __('View Data Query Cache') => array(
            'link'  => 'app.php/utilities/system/data-query-cache',
            'description' => __('The Data Query Cache stores information gathered from Data Query input types. The values from these fields can be used in the text area of Graphs for Legends, Vertical Labels, and GPRINTs as well as in CDEFs.')
        ),
        __('Rebuild Poller Cache') => array(
            'link'  => 'app.php/utilities/maintenance/poller-cache',
            'post'  => true,
            'mode'  => 'online',
            'description' => __('The Poller Cache will be re-generated if you select this option. Use this option only in the event of a database crash if you are experiencing issues after the crash and have already run the database repair tools.  Alternatively, if you are having problems with a specific Device, simply re-save that Device to rebuild its Poller Cache.  There is also a command line interface equivalent to this command that is recommended for large systems.'),
            'note'        => array(
                'message' => __('NOTE: On large systems, this command may take several minutes to hours to complete and therefore should not be run from the Kadupul UI.  You can simply run \'php -q cli/rebuild_poller_cache.php --help\' at the command line for more information.'),
                'class'   => 'textWarning'
            )
        ),
        __('Rebuild Resource Cache') => array(
            'link'  => 'app.php/utilities/maintenance/resource-cache',
            'post'  => true,
            'mode'  => 'online',
            'description' => __('When operating multiple Data Collectors in Kadupul, Kadupul will attempt to maintain state for key files on all Data Collectors.  This includes all core, non-install related website and plugin files.  When you force a Resource Cache rebuild, Kadupul will clear the local Resource Cache, and then rebuild it at the next scheduled poller start.  This will trigger all Remote Data Collectors to recheck their website and plugin files for consistency.')
        ),
    );

    $utilities[__('Boost Utilities')] = array(
        __('View Boost Status') => array(
            'link'  => 'app.php/utilities/system/boost',
            'description' => __('This menu pick allows you to view various boost settings and statistics associated with the current running Boost configuration.')
        ),
    );

    $utilities[__('Data Source Statistics Utilities')] = array(
        __('Purge Data Source Statistics') => array(
            'link'  => 'app.php/utilities/maintenance/data-source-statistics',
            'post'  => true,
            'mode'  => 'online',
            'description' => __('This menu pick will purge all existing Data Source Statistics from the Database.  If Data Source Statistics is enabled, the Data Sources Statistics will start collection again on the next Data Collector pass.')
        ),
    );

    if ($mainCollector) {
        $utilities[__('RRD Utilities')] = array(
            __('RRDfile Cleaner') => array(
                'link'  => 'app.php/utilities/rrd-candidates',
                'mode'  => 'online',
                'description' => __('When you delete Data Sources from Kadupul, the corresponding RRDfiles are not removed automatically.  Use this utility to facilitate the removal of these old files.')
            ),
            __('RRDfile Checker') => array(
                'link'  => 'rrdcheck.php',
                'mode'  => 'online',
                'description' => __('Use this utility to display problems with missing rrd files or missing values in rrdfiles. You need to enable rrdcheck in Configuration->Settings->Data')
            ),
        );
    }

    if ($snmpAgent) {
        $utilities[__('SNMP Agent Utilities')] = array(
            __('View SNMP Agent Cache') => array(
                'link'  => 'app.php/utilities/snmp-objects',
                'mode'  => 'online',
                'description' => __('This shows all objects being handled by the SNMP Agent.')
            ),
            __('Rebuild SNMP Agent Cache') => array(
                'link'  => 'app.php/utilities/maintenance/snmp-agent-cache',
                'post'  => true,
                'mode'  => 'online',
                'description' => __('The SNMP cache will be cleared and re-generated if you select this option. Note that it takes another poller run to restore the SNMP cache completely.')
            ),
            __('View SNMP Agent Notification Log') => array(
                'link'  => 'app.php/utilities/snmp-notifications',
                'mode'  => 'online',
                'description' => __('This menu pick allows you to view the latest events SNMP Agent has handled in relation to the registered notification receivers.')
            ),
            __('Purge Notification Log') => array(
                'link'  => 'app.php/utilities/maintenance/snmp-notifications',
                'post'  => true,
                'mode'  => 'online',
                'description' => ''
            ),
            __('SNMP Notification Receivers') => array(
                'link'  => 'app.php/utilities/notification-receivers',
                'mode'  => 'online',
                'description' => __('Allows Administrators to maintain SNMP notification receivers.')
            ),
        );
    }

    return $utilities;
}
