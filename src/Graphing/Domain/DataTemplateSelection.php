<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * Validated selection of Data Templates for bulk Delete, Duplicate, or Change Profile.
 */
final readonly class DataTemplateSelection
{
    public const int MAX = 100;
    public const int ID_MAX = 16777215;
    public const int NAME_LENGTH = 150;
    public const string TITLE_FORMAT = '<template_title> (1)';
    /** @var list<string> */
    public const array REVISION_COLUMNS = ['id', 'hash', 'name'];

    /** @var array<int, string> */
    public array $revisions;

    /** @param array<int|string, mixed> $revisions */
    public function __construct(array $revisions)
    {
        if ($revisions === [] || count($revisions) > self::MAX) {
            throw new \InvalidArgumentException('Invalid Data Template selection.');
        }
        $normalized = [];
        foreach ($revisions as $id => $revision) {
            $parsedId = is_int($id) ? $id : (preg_match('/\A[1-9][0-9]{0,7}\z/D', $id) === 1 ? (int) $id : 0);
            if ($parsedId < 1 || $parsedId > self::ID_MAX || !is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
                throw new \InvalidArgumentException('Invalid Data Template selection.');
            }
            $normalized[$parsedId] = $revision;
        }
        ksort($normalized);
        $this->revisions = $normalized;
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_keys($this->revisions);
    }

    /**
     * @param array<mixed> $raw
     * @return list<int>
     */
    public static function validateIds(array $raw): array
    {
        if ($raw === [] || count($raw) > self::MAX) {
            throw new \InvalidArgumentException('Invalid Data Template selection.');
        }
        $ids = [];
        foreach ($raw as $item) {
            $id = is_int($item) ? $item : (is_string($item) && preg_match('/\A[1-9][0-9]{0,7}\z/D', $item) === 1 ? (int) $item : 0);
            if ($id < 1 || $id > self::ID_MAX) {
                throw new \InvalidArgumentException('Invalid Data Template selection.');
            }
            $ids[$id] = $id;
        }
        sort($ids);

        return $ids;
    }

    /** @param array<string, string> $row */
    public static function revision(array $row, int $usageCount): string
    {
        ksort($row);

        return hash('sha256', json_encode(['row' => $row, 'usage' => $usageCount], JSON_THROW_ON_ERROR));
    }

    /** @throws DataTemplateRejected */
    public static function titleFormat(string $raw): string
    {
        if (preg_match('/[\r\n\0]/', $raw) === 1 || !mb_check_encoding($raw, 'UTF-8')) {
            throw new DataTemplateRejected('Enter single-line text.', [], 'title_format');
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw new DataTemplateRejected('Enter a title format.', [], 'title_format');
        }
        if (mb_strlen($trimmed, 'UTF-8') > 255) {
            throw new DataTemplateRejected('Enter at most %count% characters.', ['%count%' => '255'], 'title_format');
        }

        return $trimmed;
    }

    /** @throws DataTemplateRejected */
    public static function duplicateName(string $format, string $sourceName): string
    {
        $title = trim(str_replace('<template_title>', $sourceName, $format));
        if ($title === '') {
            throw new DataTemplateRejected('Enter a title format.', [], 'title_format');
        }
        if (mb_strlen($title, 'UTF-8') > self::NAME_LENGTH) {
            throw new DataTemplateRejected('Duplicated Data Template names must be at most %count% characters.', ['%count%' => (string) self::NAME_LENGTH], 'title_format');
        }

        return $title;
    }
}
