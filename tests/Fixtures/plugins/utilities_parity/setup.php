<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Synthetic plugin that extends System Utilities through each of its hooks. */
function plugin_utilities_parity_version()
{
    return ['name' => 'utilities_parity', 'longname' => 'System Utilities Parity Fixture',
        'version' => '1.0.0', 'author' => 'Kadupul', 'homepage' => 'https://example.invalid'];
}

function plugin_utilities_parity_install()
{
    api_plugin_register_hook('utilities_parity', 'utilities_action', 'utilities_parity_action', 'setup.php');
    api_plugin_register_hook('utilities_parity', 'utilities_array', 'utilities_parity_array', 'setup.php');
    api_plugin_register_hook('utilities_parity', 'utilities_list', 'utilities_parity_list', 'setup.php');
    api_plugin_register_hook('utilities_parity', 'utilities_tab', 'utilities_parity_tab', 'setup.php');
    api_plugin_register_hook('utilities_parity', 'custom_version_info', 'utilities_parity_version_info', 'setup.php');
}

function plugin_utilities_parity_check_config()
{
    return true;
}

function plugin_utilities_parity_uninstall()
{
}

/** Claims parity_page and reads its own request variable, as utilities.php let it. */
function utilities_parity_action($action)
{
    if ($action === 'parity_malformed' || $action === 'parity_unflushable') {
        // Not claimed: the menu is drawn, with the malformed entries utilities_array adds for this action.
        return false;
    }
    if ($action !== 'parity_page') {
        return $action;
    }
    print '<p id="parity-page">' . html_escape(get_nfilter_request_var('probe')) . '</p>';
    print '<form method="post" action="utilities.php?action=parity_page"><input type="submit" value="Go"></form>';

    return true;
}

function utilities_parity_array()
{
    global $utilities;

    $utilities[__('Parity <Tools>')] = [
        __('Parity Post') => ['link' => 'plugins/utilities_parity/tool.php', 'post' => true, 'description' => __('Posts to the plugin.')],
        __('Parity Remote') => ['link' => 'https://parity.example.invalid/run', 'post' => true, 'description' => __('Posts elsewhere.')],
        __('Parity Legacy Post') => ['link' => 'utilities.php?action=parity_page', 'post' => true, 'description' => __('Posts to the legacy page.')],
        __('Parity Script') => ['link' => 'javascript:alert(1)', 'description' => __('Has no destination.')],
        __('Parity Online') => ['link' => 'plugins/utilities_parity/online.php', 'mode' => 'online', 'description' => __('Online only.')],
    ];
    if (get_nfilter_request_var('action') === 'parity_malformed') {
        // Plugins written for the legacy array may leave entries that are not arrays, a stored message that is a
        // string, and the CSRF rewriter off; the menu must survive each of them.
        $utilities[__('Parity Malformed')] = 'not a section';
        $utilities[__('Parity <Tools>')][__('Parity Bad')] = 'not an entry';
        $_SESSION['sess_messages'] = 'Parity stored message';
        $GLOBALS['csrf']['disable'] = true;
    }
    if (get_nfilter_request_var('action') === 'parity_unflushable') {
        // A buffer that is neither flushable nor removable: the page cannot collect this plugin's output.
        ob_start(null, 0, 0);
    }
    print '<p id="parity-array">array</p>';
}

function utilities_parity_list()
{
    print '<tr id="parity-list"><td colspan="2">list</td></tr>';
}

function utilities_parity_tab()
{
    print '<li id="parity-tab"><a href="plugins/utilities_parity/tab.php">Parity</a></li>';
}

function utilities_parity_version_info()
{
    print '<tr id="parity-version"><td>Parity</td><td>1.0.0</td></tr>';
}
