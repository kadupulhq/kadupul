<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Event;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched before the login form renders. Replaces the custom_login,
 * login_title, login_before, login_after and login_realms plugin hooks.
 *
 * Markup added here is printed as given: plugins are trusted in-process code,
 * and must escape anything they did not write themselves.
 */
final class LoginFormEvent extends Event
{
    /** @var list<string> */
    private array $before = [];

    /** @var list<string> */
    private array $after = [];

    private ?Response $response = null;

    /**
     * @param array<array-key, array{name: string, selected: bool}> $realms keyed by the submitted realm value
     */
    public function __construct(
        public readonly Request $request,
        public string $title,
        public array $realms,
        public readonly ?string $error,
    ) {}

    /** HTML printed above the credentials (login_before). */
    public function addBefore(string $html): void
    {
        $this->before[] = $html;
    }

    /** HTML printed below the submit button (login_after). */
    public function addAfter(string $html): void
    {
        $this->after[] = $html;
    }

    /** @return list<string> */
    public function before(): array
    {
        return $this->before;
    }

    /** @return list<string> */
    public function after(): array
    {
        return $this->after;
    }

    /** Replaces the whole page, as custom_login returning OPER_MODE_RESKIN did. */
    public function setResponse(Response $response): void
    {
        $this->response = $response;
        $this->stopPropagation();
    }

    public function getResponse(): ?Response
    {
        return $this->response;
    }
}
