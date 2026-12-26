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
    $container->set(Kadupul\Navigation\Application\Port\ReportPluginDetailsAccess::class, new class implements Kadupul\Navigation\Application\Port\ReportPluginDetailsAccess {
        public function authorize(Kadupul\Navigation\Contract\ReportPluginView $view): Kadupul\IdentityAccess\Contract\Actor
        {
            return new Kadupul\IdentityAccess\Contract\Actor(42, 'fixture');
        }
    });
    $container->set(Kadupul\Navigation\Contract\ReportPluginDetails::class, new class implements Kadupul\Navigation\Contract\ReportPluginDetails {
        public function read(Kadupul\Navigation\Contract\ReportPluginView $view, Kadupul\Navigation\Contract\Administration\ListFilters $filters, int $parentId, int $viewerId): Kadupul\Navigation\Contract\Management\CatalogPage
        {
            $row = array_fill_keys(array_keys($view->columns()), '<script>window.bad = 1</script>');
            $row['id'] = 7;
            $row['name'] = 'Router <img src=x onerror=alert(1)>';
            return new Kadupul\Navigation\Contract\Management\CatalogPage([$row], 'Parent <b>');
        }
    });
    $uris = [];
    foreach (Kadupul\Navigation\Contract\ReportPluginView::cases() as $screen) {
        $uris[$screen->value] = '/report-plugin/' . $screen->value . '/4';
    }
    renderCatalog($kernel, $theme, $uris);
} finally {
    $kernel->shutdown();
}
