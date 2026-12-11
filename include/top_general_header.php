<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

global $config, $menu, $user_menu;

$page_title = api_plugin_hook_function('page_title', draw_navigation_text('title'));
$top_graph_tabs_attr = " style='display:none'";
$top_backdrop_attr   = '';

include(__DIR__ . '/top_header_common.php');
?>
	<div id='cactiContent' class='cactiContent'>
		<?php if (isset($user_menu) && is_array($user_menu)) {?>
		<div style='display:none;' id='navigation' class='cactiConsoleNavigationArea'>
			<table role='presentation' style='width:100%;'>
				<?php draw_menu($user_menu);?>
				<tr>
					<td style='text-align:center;'>
						<a class='cactiLogo pic' href='<?php print html_escape($config['url_path'] . 'about.php');?>' aria-label='<?php print html_escape(__('About Kadupul'));?>'></a>
					</td>
				</tr>
			</table>
		</div>
		<?php } ?>
		<div id='navigation_right' class='cactiConsoleContentArea'>
			<main style='position:relative;' id='main'>
