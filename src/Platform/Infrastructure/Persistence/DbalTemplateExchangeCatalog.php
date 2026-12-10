<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Platform\Application\Port\TemplateExchangeCatalog;
use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Kadupul\Platform\Domain\TemplateExchange\ImportOptions;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(TemplateExchangeCatalog::class)]
final readonly class DbalTemplateExchangeCatalog implements TemplateExchangeCatalog
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
    ) {}

    #[\Override]
    public function exportItems(ExportType $type): array
    {
        // One literal statement per kind; no identifier is built from input.
        return self::pairs($this->database->fetchAllAssociative(match ($type) {
            ExportType::DeviceTemplate => 'SELECT id, name FROM host_template ORDER BY name',
            ExportType::GraphTemplate => 'SELECT id, name FROM graph_templates ORDER BY name',
            ExportType::DataTemplate => 'SELECT id, name FROM data_template ORDER BY name',
            ExportType::DataQuery => 'SELECT id, name FROM snmp_query ORDER BY name',
        }));
    }

    #[\Override]
    public function dataSourceProfiles(): array
    {
        return self::pairs($this->database->fetchAllAssociative('SELECT id, name FROM data_source_profiles ORDER BY name'));
    }

    #[\Override]
    public function defaultProfile(): ?int
    {
        $id = self::integer($this->database->fetchOne("SELECT id FROM data_source_profiles WHERE `default` = 'on' LIMIT 1"));
        if ($id < 1) {
            $id = self::integer($this->database->fetchOne('SELECT id FROM data_source_profiles ORDER BY id LIMIT 1'));
        }

        return $id < 1 ? null : $id;
    }

    #[\Override]
    public function graphDefaults(): array
    {
        $settings = [];
        foreach ($this->database->fetchAllAssociative("SELECT name, value FROM settings WHERE name IN ('default_image_format', 'default_graph_width', 'default_graph_height')") as $row) {
            $settings[self::text($row['name'])] = self::integer($row['value']);
        }
        $format = $settings['default_image_format'] ?? 1;
        $size = static fn(string $name, int $fallback): int => ($settings[$name] ?? 0) >= 1 && $settings[$name] <= ImportOptions::MAX_GRAPH_SIZE ? $settings[$name] : $fallback;

        return [
            'image_format' => isset(ImportOptions::IMAGE_FORMATS[$format]) ? $format : 1,
            'graph_width' => $size('default_graph_width', 700),
            'graph_height' => $size('default_graph_height', 200),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, string>
     */
    private static function pairs(array $rows): array
    {
        $pairs = [];
        foreach ($rows as $row) {
            $pairs[self::integer($row['id'])] = self::text($row['name']);
        }

        return $pairs;
    }

    /** A database integer column, or 0 when the value is absent or not an integer. */
    private static function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/\A-?[0-9]{1,18}\z/D', $value) === 1 ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
    }
}
