<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/catalog-render.php';
$theme = $argv[1] ?? 'modern';
$kernel = bootCatalog($theme);
try {
    $container = $kernel->getContainer()->get('test.service_container');
    $container->set(Kadupul\Navigation\Application\Port\ConfigurationDetailsAccess::class, new class implements Kadupul\Navigation\Application\Port\ConfigurationDetailsAccess {
        public function authorize(Kadupul\Navigation\Contract\ConfigurationView $view): void {}
    });
    $container->set(Kadupul\Navigation\Contract\ConfigurationDetails::class, new class implements Kadupul\Navigation\Contract\ConfigurationDetails {
        public function read(Kadupul\Navigation\Contract\ConfigurationView $view, Kadupul\Navigation\Contract\Administration\ListFilters $filters, int $parentId): Kadupul\Navigation\Contract\Management\CatalogPage
        {
            $row = array_fill_keys(array_keys($view->columns()), '<script>window.bad = 1</script>');
            $row['label'] = 'Stored label';
            $row['name'] = 'Router <img src=x onerror=alert(1)>';
            return new Kadupul\Navigation\Contract\Management\CatalogPage([$row], 'Parent <b>');
        }
    });
    $uris = [];
    foreach (Kadupul\Navigation\Contract\ConfigurationView::cases() as $screen) {
        $uris[$screen->value] = '/configuration/' . $screen->value . '/4';
    }
    renderCatalog($kernel, $theme, $uris);
} finally {
    $kernel->shutdown();
}
