<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\GraphViewerAdmission;

use Kadupul\Graphing\Infrastructure\Clock\SymfonyClock;
use Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage;
use Kadupul\Graphing\Infrastructure\Legacy\NativeGraphDetail;
use Kadupul\Graphing\Infrastructure\Legacy\GraphViewRequest;
use Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphRequest;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\GraphDisplayController;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\GraphViewController;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\RealtimeGraphController;
use Kadupul\Graphing\Infrastructure\Symfony\Security\NativeGraphAdmissionVoter;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

dataset('destinations', function (): iterable {
    foreach (['browser', 'display/detail', 'display/export', 'viewer/realtime'] as $path) {
        foreach (['GET', 'HEAD', 'POST'] as $method) {
            yield $path . ' ' . $method => [$path, $method];
        }
    }
});

test('internal routes require admission at the physical page', function (string $path, string $method): void {
    $kernel = new Kernel('test', false);
    try {
        $request = Request::create('/graphing/' . $path, $method, [
            'graph_display_actor' => 1, 'actorId' => 1, 'action' => 'view', 'local_graph_id' => 7,
        ]);
        $response = $kernel->handle($request);
        expect($response->getStatusCode())->toBe(403)
            ->and($response->getContent())->toBe('')
            ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    } finally {
        $kernel->shutdown();
    }
})->with('destinations');

test('admission is bound to the physical pages context and actor', function (): void {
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
            expect($voter->vote(new NullToken(), $request, [NativeGraphAdmissionVoter::ATTRIBUTE]))->toBe($source === $destination ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED, $source . ' to ' . $destination);
        }
    }
    foreach ([0, -1, '3', null] as $actor) {
        $request = new Request(attributes: ['_route' => 'graphing_display_detail', GraphDisplayPage::class => GraphDisplayPage::Detail, 'graph_display_actor' => $actor]);
        expect($voter->vote(new NullToken(), $request, [NativeGraphAdmissionVoter::ATTRIBUTE]))->toBe(VoterInterface::ACCESS_DENIED);
    }
    $unrouted = new Request(attributes: ['_route' => 'graphing_other', GraphDisplayPage::class => GraphDisplayPage::Detail, 'graph_display_actor' => 3]);
    expect($voter->vote(new NullToken(), $unrouted, [NativeGraphAdmissionVoter::ATTRIBUTE]))->toBe(VoterInterface::ACCESS_DENIED);
    foreach ([0, -1] as $actor) {
        $request = new Request(attributes: ['_route' => 'graphing_browser', GraphViewRequest::class => new GraphViewRequest('list', $actor, [], [], [], [])]);
        expect($voter->vote(new NullToken(), $request, [NativeGraphAdmissionVoter::ATTRIBUTE]))->toBe(VoterInterface::ACCESS_DENIED);
        $request = new Request(attributes: ['_route' => 'graphing_viewer_realtime', RealtimeGraphRequest::class => new RealtimeGraphRequest($actor, 'fixture', 'view', 7, '', static fn(): array => [])]);
        expect($voter->vote(new NullToken(), $request, [NativeGraphAdmissionVoter::ATTRIBUTE]))->toBe(VoterInterface::ACCESS_DENIED);
    }
});

// The controllers repeat the admission check, so a request without the physical page's context reads nothing.
test('controllers refuse a request without the physical page context', function (): void {
    $twig = new Environment(new ArrayLoader());
    $display = new GraphDisplayController();
    $detail = new NativeGraphDetail(new SymfonyClock(new \Symfony\Component\Clock\MockClock()), $twig);
    $mismatched = new Request(attributes: [GraphDisplayPage::class => GraphDisplayPage::Export, 'graph_display_actor' => 3]);
    $responses = [
        $display->detail(new Request(), $detail, $twig),
        $display->detail($mismatched, $detail, $twig),
        $display->export(new Request(), $twig),
        $display->export(new Request(attributes: [GraphDisplayPage::class => GraphDisplayPage::Export, 'graph_display_actor' => '3']), $twig),
        (new GraphViewController())(new Request(attributes: [GraphViewRequest::class => new GraphViewRequest('list', 0, [], [], [], [])]), $twig),
        (new RealtimeGraphController())(new Request(attributes: [RealtimeGraphRequest::class => new \stdClass()]), $twig),
    ];
    foreach ($responses as $response) {
        expect($response->getStatusCode())->toBe(403)
            ->and($response->getContent())->toBe('')
            ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    }
});
