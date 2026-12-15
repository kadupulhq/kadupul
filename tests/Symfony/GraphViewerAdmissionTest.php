<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Kernel;
use Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage;
use Kadupul\Graphing\Infrastructure\Legacy\GraphViewRequest;
use Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphRequest;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\GraphDisplayController;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\GraphViewController;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\RealtimeGraphController;
use Kadupul\Graphing\Infrastructure\Symfony\Security\NativeGraphAdmissionVoter;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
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
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testAdmissionIsBoundToThePhysicalPagesContextAndActor(): void
    {
        $voter = new NativeGraphAdmissionVoter();
        $contexts = [
            'graphing_browser' => [GraphViewRequest::class => new GraphViewRequest('list', 3, [], [], [], [])],
            'graphing_viewer_realtime' => [RealtimeGraphRequest::class => new RealtimeGraphRequest(3, 'fixture', 'view', 7, '', static fn(): array => [])],
            'graphing_display_detail' => [GraphDisplayPage::class => GraphDisplayPage::Detail, 'graph_display_actor' => 3],
            'graphing_display_export' => [GraphDisplayPage::class => GraphDisplayPage::Export, 'graph_display_actor' => 3],
        ];
        foreach ($contexts as $source => $context) {
            foreach (array_keys($contexts) as $destination) {
                $request = new Request(attributes: ['_route' => $destination] + $context);
                self::assertSame(
                    $source === $destination ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                    $voter->vote(new NullToken(), $request, [NativeGraphAdmissionVoter::ATTRIBUTE]),
                    $source . ' to ' . $destination
                );
            }
        }
        foreach ([0, -1, '3', null] as $actor) {
            $request = new Request(attributes: ['_route' => 'graphing_display_detail', GraphDisplayPage::class => GraphDisplayPage::Detail, 'graph_display_actor' => $actor]);
            self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), $request, [NativeGraphAdmissionVoter::ATTRIBUTE]));
        }
        $unrouted = new Request(attributes: ['_route' => 'graphing_other', GraphDisplayPage::class => GraphDisplayPage::Detail, 'graph_display_actor' => 3]);
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), $unrouted, [NativeGraphAdmissionVoter::ATTRIBUTE]));
        foreach ([0, -1] as $actor) {
            $request = new Request(attributes: ['_route' => 'graphing_browser', GraphViewRequest::class => new GraphViewRequest('list', $actor, [], [], [], [])]);
            self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), $request, [NativeGraphAdmissionVoter::ATTRIBUTE]));
            $request = new Request(attributes: ['_route' => 'graphing_viewer_realtime', RealtimeGraphRequest::class => new RealtimeGraphRequest($actor, 'fixture', 'view', 7, '', static fn(): array => [])]);
            self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), $request, [NativeGraphAdmissionVoter::ATTRIBUTE]));
        }
    }

    /** The controllers repeat the admission check, so a request without the physical page's context reads nothing. */
    public function testControllersRefuseARequestWithoutThePhysicalPageContext(): void
    {
        $twig = new Environment(new ArrayLoader());
        $display = new GraphDisplayController();
        $mismatched = new Request(attributes: [GraphDisplayPage::class => GraphDisplayPage::Export, 'graph_display_actor' => 3]);
        $responses = [
            $display->detail(new Request(), $twig),
            $display->detail($mismatched, $twig),
            $display->export(new Request()),
            $display->export(new Request(attributes: [GraphDisplayPage::class => GraphDisplayPage::Export, 'graph_display_actor' => '3'])),
            (new GraphViewController())(new Request(attributes: [GraphViewRequest::class => new GraphViewRequest('list', 0, [], [], [], [])]), $twig),
            (new RealtimeGraphController())(new Request(attributes: [RealtimeGraphRequest::class => new \stdClass()]), $twig),
        ];
        foreach ($responses as $response) {
            self::assertSame(403, $response->getStatusCode());
            self::assertSame('', $response->getContent());
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        }
    }
}
