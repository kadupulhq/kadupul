<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony;

use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Twig\Environment;
use Twig\TemplateWrapper;

/** Render only the chrome around installed content, which needs native scope. */
#[Autoconfigure(public: true)]
final readonly class NativeLinkPage
{
    private TemplateWrapper $template;

    public function __construct(Environment $twig)
    {
        $this->template = $twig->load('navigation/native_link.html.twig');
    }

    public function frame(string $url, string $title): string
    {
        return $this->template->renderBlock('frame', ['url' => $url, 'title' => $title]);
    }

    public function begin(): string
    {
        return $this->template->renderBlock('begin');
    }

    public function missing(string $filename): string
    {
        return $this->template->renderBlock('missing', ['filename' => $filename]);
    }

    public function end(): string
    {
        return $this->template->renderBlock('end');
    }
}
