<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

global $menu, $config;

$page_title = api_plugin_hook_function('page_title', draw_navigation_text('title'));
$top_graph_tabs_attr = '';
$top_backdrop_attr   = " style='display:none;'";

include(__DIR__ . '/top_header_common.php');
?>
	<div id='cactiContent' class='cactiContent'>
		<?php if (get_current_page() == 'graph_view.php' && (get_nfilter_request_var('action') == 'tree' || (isset_request_var('view_type') && get_nfilter_request_var('view_type') == 'tree'))) { ?>
		<div style='display:none;' id='navigation' class='cactiTreeNavigationArea'><?php grow_dhtml_trees();?></div>
		<?php } ?>
		<div id='navigation_right' class='cactiGraphContentArea'>
			<main style='position:relative;display:none;' id='main'>
