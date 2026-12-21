<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** Versioned literal-text exports preserve exact UTF-8 values on reimport. */
final class PaletteCsv
{
    public const int MAX_BYTES = 1048576;
    public const int MAX_ROWS = 5000;
    public const string LITERAL_MARKER = 'kadupul_literal_v1';
    /** @return list<array{name: string, hex: string}> */
    public static function parse(string $csv): array
    {
        if ($csv === '' || strlen($csv) > self::MAX_BYTES || preg_match('//u', $csv) !== 1 || str_contains($csv, "\0")) {
            throw new \InvalidArgumentException('CSV must be valid UTF-8 and no larger than 1 MiB.');
        }
        self::assertSyntax($csv);
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open temporary CSV stream.');
        }
        try {
            fwrite($stream, $csv);
            rewind($stream);
            $rawHeaders = fgetcsv($stream, null, ',', '"', '');
            $headers = is_array($rawHeaders) ? self::strings($rawHeaders) : null;
            $literal = $headers !== null && count($headers) === 3 && in_array(self::LITERAL_MARKER, $headers, true);
            $expected = $literal ? ['name', 'hex', self::LITERAL_MARKER] : ['name', 'hex'];
            if ($headers === null || count($headers) !== count($expected) || count(array_unique($headers)) !== count($expected) || array_diff($headers, $expected) !== []) {
                throw new \InvalidArgumentException('CSV requires name and hex columns, with only the supported literal-text marker.');
            }
            $rows = [];
            $hexes = [];
            while (($rawValues = fgetcsv($stream, null, ',', '"', '')) !== false) {
                $values = self::strings($rawValues);
                if ($values === null || count($values) !== count($expected)) {
                    throw new \InvalidArgumentException('CSV contains an invalid row.');
                }
                $row = array_combine($headers, $values);
                $name = $row['name'] ?? '';
                $hex = $row['hex'] ?? '';
                if ($literal) {
                    if (($row[self::LITERAL_MARKER] ?? '') !== '1' || !str_starts_with($name, "'") || !str_starts_with($hex, "'")) {
                        throw new \InvalidArgumentException('CSV contains an invalid literal-text marker.');
                    }
                    $name = substr($name, 1);
                    $hex = substr($hex, 1);
                    unset($row[self::LITERAL_MARKER]);
                }
                $row['name'] = $name;
                $row['hex'] = $hex;
                PaletteColor::validate($name, $hex);
                $key = strtolower($hex);
                if (isset($hexes[$key])) {
                    throw new \InvalidArgumentException('CSV contains a duplicate hex value.');
                }
                $hexes[$key] = true;
                /** @var array{name: string, hex: string} $entry */
                $entry = $row;
                $rows[] = $entry;
                if (count($rows) > self::MAX_ROWS) {
                    throw new \InvalidArgumentException('CSV may contain at most 5000 colors.');
                }
            }
            if ($rows === []) {
                throw new \InvalidArgumentException('CSV contains no colors.');
            }
            return $rows;
        } finally {
            fclose($stream);
        }
    }
    /**
     * @param list<string|null> $values
     * @return list<string>|null
     */
    private static function strings(array $values): ?array
    {
        $strings = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                return null;
            }
            $strings[] = $value;
        }
        return $strings;
    }
    private static function assertSyntax(string $csv): void
    {
        $state = 'start';
        $length = strlen($csv);
        for ($i = 0; $i < $length; $i++) {
            $char = $csv[$i];
            if ($state === 'quoted') {
                if ($char === '"') {
                    if (($csv[$i + 1] ?? '') === '"') {
                        $i++;
                    } else {
                        $state = 'closed';
                    }
                }
                continue;
            }
            if ($char === ',' || $char === "\r" || $char === "\n") {
                $state = 'start';
                continue;
            }
            if ($state === 'closed' || ($state === 'unquoted' && $char === '"')) {
                throw new \InvalidArgumentException('CSV contains invalid quoting.');
            }
            $state = $state === 'start' && $char === '"' ? 'quoted' : 'unquoted';
        }
        if ($state === 'quoted') {
            throw new \InvalidArgumentException('CSV contains invalid quoting.');
        }
    }
    /** @param list<PaletteColor> $colors */
    public static function export(array $colors): string
    {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open temporary CSV stream.');
        }
        try {
            fputcsv($stream, ['name', 'hex', self::LITERAL_MARKER], ',', '"', '', "\r\n");
            foreach ($colors as $color) {
                // Match the existing device exporter: all operator-controlled
                // cells are spreadsheet text, even after whitespace/control prefixes.
                // Only the explicit versioned marker permits reversing this encoding.
                fputcsv($stream, ["'" . $color->name, "'" . $color->hex, '1'], ',', '"', '', "\r\n");
            }
            rewind($stream);
            $contents = stream_get_contents($stream);
            if ($contents === false) {
                throw new \RuntimeException('Unable to read temporary CSV stream.');
            }
            return $contents;
        } finally {
            fclose($stream);
        }
    }
}
