<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/* Bootstrap also checks realms. Ordinary link navigation must refresh stale
 * permission caches synchronously; header=false retains the AJAX retry marker. */
define('CACTI_LINK_SYNC_PERMISSIONS', !isset($_REQUEST['header']) || $_REQUEST['header'] !== 'false');

include_once('./include/global.php');

/* This viewer owns a dynamic link realm and must validate identity even when
 * header=false suppresses the normal authenticated page header. */
if (auth_session_check_eligibility(read_config_option('auth_method')) !== 0) {
    http_response_code(403);
    exit;
}

$header = get_nfilter_request_var('header');
if (is_array($header)) {
    http_response_code(400);
    exit;
}

$page = db_fetch_row_prepared(
    'SELECT
	id, title, style, contentfile, enabled, refresh
	FROM external_links AS el
	WHERE id = ?',
    array(get_filter_request_var('id'))
);

if (!cacti_sizeof($page)) {
    raise_message('page_not_defined');
    header('Location: index.php');
    exit;
} else {
    global $link_nav;

    if (is_realm_allowed($page['id'] + 10000)) {
        unset($refresh);

        if (!empty($page['refresh'])) {
            $refresh['seconds'] = $page['refresh'];
            $refresh['page']    = $config['url_path'] . 'link.php?id=' . get_request_var('id');
        }

        if ($page['style'] == 'TAB') {
            $link_nav['link.php:']['title']   = $page['title'];
            $link_nav['link.php:']['mapping'] = '';
            general_header();
        } else {
            $link_nav['link.php:']['title']   = $page['title'];
            $link_nav['link.php:']['mapping'] = 'index.php:';
            top_header();
        }

        $linkKernel = (static fn(): \Kadupul\Kernel => require __DIR__ . '/config/bootstrap.php')();
        $linkKernel->boot();
        $linkTemplate = $linkKernel->getContainer()->get(\Kadupul\Navigation\Infrastructure\Symfony\NativeLinkPage::class);

        if (preg_match('/^((((ht|f)tp(s?))\:\/\/){1}\S+)/i', $page['contentfile'])) {
            if (filter_var($page['contentfile'], FILTER_VALIDATE_URL)) {
                print $linkTemplate->frame($page['contentfile'], $page['title']);
            } else {
                $message = __esc("External Link ID '%s' with Title '%s' attempted to inject an invalid URL and was blocked!", $page['id'], $page['title']);
                cacti_log($message, false, 'SECURITY');
                raise_message('invalid_url', $message, MESSAGE_LEVEL_ERROR);
            }
        } else {
            print $linkTemplate->begin();

            $basepath = $config['base_path'] . '/include/content';
            $file     = realpath($basepath . '/' . $page['contentfile']);

            if ($file !== false && cacti_path_is_within($file, $basepath) && is_file($file)) {
                include_once($file);
            } else {
                print $linkTemplate->missing($page['contentfile']);
            }

            print $linkTemplate->end();
        }

        bottom_footer();
    } else {
        raise_message('permission_denied');
        header('Location: index.php');
        exit;
    }
}
