<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage;
use Kadupul\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class GraphDisplayRouteTest extends TestCase
{
    public function testOnlyTheMatchingAdmittedPhysicalPageCanEnterTheController(): void
    {
        $kernel = new Kernel('test', true);
        try {
            foreach (GraphDisplayPage::cases() as $page) {
                $url = '/graphing/display/' . $page->value;
                $spoofed = [GraphDisplayPage::class => $page->value, 'graph_display_actor' => 1, 'local_graph_id' => 4];
                foreach (['GET', 'POST', 'HEAD'] as $method) {
                    $reply = $kernel->handle(Request::create($url, $method, $spoofed));
                    self::assertSame(403, $reply->getStatusCode());
                    self::assertSame('', $reply->getContent());
                }
                $request = Request::create($url);
                $request->attributes->set(GraphDisplayPage::class, $page === GraphDisplayPage::Detail ? GraphDisplayPage::Export : GraphDisplayPage::Detail);
                $request->attributes->set('graph_display_actor', 1);
                self::assertSame(403, $kernel->handle($request)->getStatusCode());
            }
        } finally {
            $kernel->shutdown();
        }
    }
}
