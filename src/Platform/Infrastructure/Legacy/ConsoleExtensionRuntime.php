<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/** Called only by the isolated, authenticated browser worker. */
final class ConsoleExtensionRuntime
{
    /** @return array<string, mixed> */
    public function capture(): array
    {
        global $config, $local_db_cnn_id;

        $headerVar = \isset_request_var('header') ? \get_nfilter_request_var('header') : null;
        $fullPage = !\isset_request_var('header') || $headerVar === 'true' || $headerVar === true;
        $headerContent = \isset_request_var('headercontent');
        $rawTitle = \api_plugin_hook_function('page_title', \draw_navigation_text('title'));
        $title = is_scalar($rawTitle) ? (string) $rawTitle : '';
        $head = $fullPage && !$headerContent ? $this->output(static fn() => \html_common_header($title)) : '';
        $breadcrumb = $fullPage ? \draw_navigation_text() : '';
        $chrome = [
            'title' => \html_escape($title),
            'tabs' => $fullPage && !$headerContent ? $this->output(static fn() => \html_show_tabs_left()) : '',
            'graph_tabs' => $fullPage && !$headerContent ? $this->output(static fn() => \html_graph_tabs_right()) : '',
            'breadcrumb' => is_scalar($breadcrumb) ? (string) $breadcrumb : '',
            'login' => $fullPage && !$headerContent && !in_array(\read_config_option('auth_method'), [0, '0', null, false], true) ? $this->output(static fn() => \draw_login_status(false)) : '',
            'menu' => $fullPage ? $this->output(static fn() => \draw_menu()) : '',
        ];
        $before = $this->output(function (): void {
            \api_plugin_hook('console_before');
            $this->links('FRONTTOP');
        });
        $show = \read_config_option('hide_console') !== 'on';
        $collector = null;
        $cfg = is_array($config) ? $config : [];
        $pollerId = is_numeric($cfg['poller_id'] ?? null) ? (int) $cfg['poller_id'] : 1;
        if ($show && $pollerId > 1) {
            $state = $cfg['connection'] ?? null;
            $queued = $state === 'online' ? null : \db_fetch_cell('SELECT COUNT(*) FROM poller_output_boost', '', true, $local_db_cnn_id);
            if ($queued === false) {
                throw new \RuntimeException('Collector queue could not be read.');
            }
            $collector = ['connection' => $state, 'queued' => $queued === null ? null : (is_numeric($queued) ? (int) $queued : 0)];
        }
        $after = $this->output(function (): void {
            $this->links('FRONT');
            \api_plugin_hook('console_after');
        });

        $bottom = $this->output(static function () use ($fullPage): void {
            require_once __DIR__ . '/../../../../include/global_session.php';
            if ($fullPage && !\isset_request_var('pagecontent')) {
                \api_plugin_hook('page_bottom');
            }
            \kill_session_var('sess_field_values');
            \debug_log_clear();
        });
        // include/csrf.js, loaded by the head, adds the CSRF token to plugin forms.
        $fragments = ['head' => $head, 'before' => $before, 'after' => $after, 'bottom' => $bottom];

        return [
            'full_page' => $fullPage,
            'header_content' => $headerContent,
            'chrome' => $chrome,
            'show_introduction' => $show,
            'collector' => $collector,
            'policies' => \CactiSecureHeaders::contentSecurityPolicies(),
            'nonce' => \CactiSecureHeaders::getNonce(),
        ] + $fragments;
    }

    private function output(\Closure $render): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            $render();
            if (ob_get_level() <= $level) {
                throw new \RuntimeException('Console extension closed its output boundary.');
            }
            while (ob_get_level() > $level + 1) {
                if (!ob_end_flush()) {
                    throw new \RuntimeException('Console extension output could not be collected.');
                }
            }

            return (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                if (!ob_end_clean()) {
                    break;
                }
            }
        }
    }

    private function links(string $style): void
    {
        global $config;

        $consoles = \db_fetch_assoc_prepared('SELECT id, contentfile FROM external_links WHERE enabled = "on" AND style = ?', [$style]);
        if (!is_array($consoles)) {
            throw new \RuntimeException('Console links could not be read.');
        }
        $basePath = is_array($config) && is_string($config['base_path'] ?? null) ? $config['base_path'] : '';
        foreach ($consoles as $page) {
            if (!is_array($page)) {
                continue;
            }
            $pageId = is_numeric($page['id'] ?? null) ? (int) $page['id'] : 0;
            if (!\is_realm_allowed($pageId + 10000)) {
                continue;
            }
            $contentFile = is_scalar($page['contentfile'] ?? null) ? (string) $page['contentfile'] : '';
            if (preg_match('/^((((ht|f)tp(s?))\:\/\/){1}\S+)/i', $contentFile) === 1) {
                print '<iframe class="content" src="' . \html_escape($contentFile) . '" frameborder="0"></iframe>';
            } else {
                print '<div id="content">';
                $file = $basePath . '/include/content/' . $contentFile;
                if (\cacti_path_is_within($file, $basePath . '/include/content')) {
                    $resolved = realpath($file);
                    if ($resolved !== false) {
                        include_once $resolved;
                    }
                } else {
                    print '<h1>The file \'' . \html_escape($contentFile) . '\' does not exist!!</h1>';
                }
                print '</div>';
            }
        }
    }
}
