<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Navigation\Domain\ExternalLink;
use Kadupul\Navigation\Infrastructure\Symfony\LinkListParameters;
use PHPUnit\Framework\TestCase;

abstract class ExternalLinkFixture extends TestCase
{
    public static function fields(): array
    {
        return ['title' => 'A <tag> 東京', 'style' => 'TAB', 'filename' => '0', 'fileurl' => 'https://example.org/?a=1&b=2', 'consolesection' => 'External Links', 'consolenewsection' => '', 'enabled' => true, 'refresh' => 60];
    }

    public static function invalid(): iterable
    {
        yield 'empty title' => [['title' => '']];
        yield 'invalid UTF-8' => [['title' => "bad\xff"]];
        yield 'long title' => [['title' => str_repeat('é', 21)]];
        yield 'style' => [['style' => 'BAD']];
        yield 'script scheme' => [['fileurl' => 'javascript:alert(1)']];
        yield 'data scheme' => [['fileurl' => 'data:text/html,x']];
        yield 'space' => [['fileurl' => 'https://example.org/ x']];
        yield 'relative file' => [['filename' => '../index.php']];
        yield 'unknown file' => [['filename' => 'unknown.php']];
        yield 'refresh' => [['refresh' => 61]];
        yield 'enabled' => [['enabled' => 'on']];
        yield 'new section' => [['style' => 'CONSOLE', 'consolesection' => ExternalLink::NEW_SECTION_SELECTION, 'consolenewsection' => str_repeat('x', 21)]];
        yield 'section' => [['style' => 'CONSOLE', 'consolesection' => str_repeat('x', 51)]];
        yield 'reserved section' => [['style' => 'CONSOLE', 'consolesection' => ExternalLink::NEW_SECTION_SELECTION, 'consolenewsection' => ExternalLink::NEW_SECTION_SELECTION]];
    }
}
