<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony;

use Kadupul\Platform\Contract\IconRegistry;
use Twig\Attribute\AsTwigFunction;

/** html_icon_class() for Twig: the classes config/icons.json gives an icon in the user's theme. */
final class IconClasses
{
    private ?IconRegistry $registry = null;

    public function __construct(private readonly ThemeStylesheet $theme, private readonly string $projectDir) {}

    #[AsTwigFunction('icon_class')]
    public function classes(string $name): string
    {
        if ($this->registry === null) {
            $json = file_get_contents($this->projectDir . '/config/icons.json');
            $this->registry = IconRegistry::fromJson($json === false ? '' : $json);
        }

        return $this->registry->classes($name, $this->theme->theme());
    }
}
