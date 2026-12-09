<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony;

use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The plain responses every tree editor route gives, private and uncached. */
final readonly class TreeResponses
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(private TranslatorInterface $translator) {}

    public function denied(TreeAccessDenied $error): Response
    {
        return $this->text('Access denied.', $error->unauthenticated ? 401 : 403);
    }

    public function text(string $message, int $status): Response
    {
        return new Response($this->translator->trans($message, [], 'tree'), $status, self::HEADERS);
    }

    public function redirect(string $url): RedirectResponse
    {
        return new RedirectResponse($url, 303, self::HEADERS);
    }

    /** A refusal the user can correct: a stale form or a lock held by someone else is a conflict. */
    public static function refusalStatus(\InvalidArgumentException $error): int
    {
        return match (true) {
            $error->getMessage() === 'Tree not found.' => 404,
            str_contains($error->getMessage(), 'changed since'), str_contains($error->getMessage(), 'locked'), str_contains($error->getMessage(), 'Lock the tree') => 409,
            default => 422,
        };
    }
}
