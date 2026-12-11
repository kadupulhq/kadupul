<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Port\GraphTemplateResizeDefaults;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Reads the three settings graph_templates.php offered in its Change Settings form. */
#[AsAlias(GraphTemplateResizeDefaults::class)]
final readonly class DbalGraphTemplateResizeDefaults implements GraphTemplateResizeDefaults
{
    /** The defaults include/global_settings.php declares, which read_config_option() fell back to. */
    private const array FALLBACK = ['default_graph_width' => '700', 'default_graph_height' => '200', 'default_image_format' => '3'];

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
    ) {}

    #[\Override]
    public function read(): array
    {
        $stored = $this->database->fetchAllKeyValue('SELECT name, value FROM settings WHERE name IN (?, ?, ?)', array_keys(self::FALLBACK));
        $value = static fn(string $name): string => is_scalar($stored[$name] ?? null) && (string) $stored[$name] !== '' ? (string) $stored[$name] : self::FALLBACK[$name];

        return ['width' => $value('default_graph_width'), 'height' => $value('default_graph_height'), 'image_format' => $value('default_image_format')];
    }
}
