<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class GraphViewerAdmissionTest extends TestCase
{
    public static function destinations(): iterable
    {
        foreach (['browser', 'display/detail', 'display/export', 'viewer/realtime'] as $path) {
            foreach (['GET', 'HEAD', 'POST'] as $method) {
                yield $path . ' ' . $method => [$path, $method];
            }
        }
    }

    #[DataProvider('destinations')]
    public function testInternalRoutesRequireAdmissionAtThePhysicalPage(string $path, string $method): void
    {
        $kernel = new Kernel('test', false);
        try {
            $request = Request::create('/graphing/' . $path, $method, [
                'graph_display_actor' => 1, 'actorId' => 1, 'action' => 'view', 'local_graph_id' => 7,
            ]);
            $response = $kernel->handle($request);
            self::assertSame(403, $response->getStatusCode());
            self::assertSame('', $response->getContent());
        } finally {
            $kernel->shutdown();
        }
    }
}
