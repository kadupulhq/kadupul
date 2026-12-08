<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Legacy;

/**
 * link.php's content-file branch, called only by the isolated, authenticated
 * browser worker. Content files are trusted PHP below include/content; they
 * run with the installation's privileges and are not sandboxed.
 */
final class ExternalLinkContentRuntime
{
    /**
     * @param array<array-key, mixed> $config the worker's $config, for content files that read it
     * @return array{found: bool, html: string}
     */
    public function render(int $id, string $basePath, array $config = []): array
    {
        // The parent admitted the viewer; recheck the link realm in this session.
        if (!\is_realm_allowed($id + 10000)) {
            throw new \RuntimeException('External link access was revoked.');
        }
        $link = \db_fetch_row_prepared('SELECT contentfile FROM external_links WHERE id = ?', [$id]);
        if (!is_array($link) || !isset($link['contentfile'])) {
            throw new \RuntimeException('External link was removed.');
        }
        $directory = $basePath . '/include/content';
        $file = $directory . '/' . $link['contentfile'];
        // Unlike link.php's prefix test, the resolved file must lie below the
        // directory itself, not a sibling such as include/content2.
        if (!\cacti_path_is_within($file, $directory) || !is_file($file)) {
            return ['found' => false, 'html' => ''];
        }
        $level = ob_get_level();
        ob_start();
        try {
            self::includeContent((string) realpath($file), $config);
            if (ob_get_level() <= $level) {
                throw new \RuntimeException('External link content closed its output boundary.');
            }
            // Fold buffers the content left open into the runtime's own. A buffer
            // it made non-removable cannot be closed, so each loop stops there
            // instead of retrying forever.
            while (ob_get_level() > $level + 1 && ob_end_flush()) {
            }

            return ['found' => true, 'html' => (string) ob_get_contents()];
        } finally {
            while (ob_get_level() > $level && ob_end_clean()) {
            }
        }
    }

    /**
     * link.php included content files at global scope. They now run in this
     * function with a copy of $config, the global they commonly read; any
     * other global a content file uses needs its own `global` statement.
     *
     * @param array<array-key, mixed> $config
     */
    private static function includeContent(string $path, array $config): void
    {
        include $path;
    }
}
