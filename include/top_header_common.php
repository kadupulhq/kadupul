<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/*
 * The page head the console, graph and general headers share, up to the
 * content wrapper. The including header sets $page_title,
 * $top_graph_tabs_attr and $top_backdrop_attr, the extra attributes its layout puts on the graph tab
 * background and on the console backdrop, before it includes this file.
 */

$using_guest_account = false;

if (!isset_request_var('headercontent')) {?>
<!DOCTYPE html>
<html lang='<?php print CACTI_LOCALE;?>'>
<head>
    <title><?php print html_escape($page_title);?></title>
    <?php html_common_header($page_title, '', false);?>
</head>
<body>
    <a class='skip-link' href='#main' style='display:none'>Skip to main</a>
    <header id='cactiPageHead' class='cactiPageHead'>
        <div id='tabs'><?php html_show_tabs_left();?></div>
        <div class='cactiGraphHeaderBackground'<?php print $top_graph_tabs_attr;?>><div id='gtabs'><?php html_graph_tabs_right();?></div></div>
        <div class='cactiConsolePageHeadBackdrop'<?php print $top_backdrop_attr;?>></div>
    </header>
    <div id='breadCrumbBar' class='breadCrumbBar'>
        <div id='navBar' class='navBar'><?php echo draw_navigation_text();?></div>
        <div class='scrollBar'></div>
        <?php if (read_config_option('auth_method') != 0) {?><div class='infoBar'><?php draw_login_status($using_guest_account);?></div><?php }?>
    </div>
    <div class='cactiShadow'></div>
    <?php } else {?>
    <div id='navBar' class='navBar'><?php echo draw_navigation_text();?></div>
    <title><?php print html_escape($page_title);?></title>
    <?php } ?>
