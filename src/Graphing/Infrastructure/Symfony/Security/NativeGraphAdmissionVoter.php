<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Security;

use Kadupul\Graphing\Infrastructure\Legacy\GraphDisplayPage;
use Kadupul\Graphing\Infrastructure\Legacy\GraphViewRequest;
use Kadupul\Graphing\Infrastructure\Legacy\RealtimeGraphRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The physical page has already checked its session and realm. Only its
 * server-created request attributes admit the internal rendering route; query
 * and form parameters cannot supply them. Per-graph/action checks remain in
 * the native page and controller. No second Symfony login is required.
 *
 * @extends Voter<string, Request>
 */
final class NativeGraphAdmissionVoter extends Voter
{
    public const string ATTRIBUTE = 'KADUPUL_NATIVE_GRAPH_PAGE';
    public const array ROUTES = ['graphing_browser', 'graphing_display_detail', 'graphing_display_export', 'graphing_viewer_realtime'];

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return $attribute === self::ATTRIBUTE;
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::ATTRIBUTE && $subject instanceof Request;
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $route = $subject->attributes->get('_route');
        if ($route === 'graphing_browser') {
            $context = $subject->attributes->get(GraphViewRequest::class);
            return $context instanceof GraphViewRequest && $context->actorId > 0;
        }
        if ($route === 'graphing_viewer_realtime') {
            $context = $subject->attributes->get(RealtimeGraphRequest::class);
            return $context instanceof RealtimeGraphRequest && $context->actorId > 0;
        }
        $page = match ($route) {
            'graphing_display_detail' => GraphDisplayPage::Detail,
            'graphing_display_export' => GraphDisplayPage::Export,
            default => null,
        };
        $actor = $subject->attributes->get('graph_display_actor');
        return $page !== null && $subject->attributes->get(GraphDisplayPage::class) === $page && is_int($actor) && $actor > 0;
    }
}
