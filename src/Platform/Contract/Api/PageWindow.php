<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Contract\Api;

/**
 * The rows one API list request asks for.
 *
 * The page token is not signed. It only picks a position in rows the caller may
 * already read, and every value in it is checked.
 */
final readonly class PageWindow
{
    public const int DEFAULT_SIZE = 25;
    public const int MAX_SIZE = 100;
    public const int MAX_OFFSET = 10_000_000;

    private const int VERSION = 1;

    /**
     * @param int<0, self::MAX_OFFSET> $offset
     * @param int<1, self::MAX_SIZE> $limit
     */
    private function __construct(public int $offset, public int $limit, private string $list) {}

    /**
     * @param array<string, string> $filters the filters the list applies, which its token is tied to
     * @throws InvalidPageRequest
     */
    public static function fromRequest(string $resource, array $filters, ?string $pageSize, ?string $pageToken): self
    {
        ksort($filters);
        $list = hash('sha256', json_encode([$resource, $filters], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return new self(self::offset($pageToken ?? '', $list), self::limit($pageSize ?? ''), $list);
    }

    /** The token for the page after this one, or null when there is none. */
    public function next(bool $more): ?string
    {
        $offset = $this->offset + $this->limit;

        if (!$more || $offset > self::MAX_OFFSET) {
            return null;
        }

        $claims = json_encode(['v' => self::VERSION, 'o' => $offset, 'f' => $this->list], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($claims), '+/', '-_'), '=');
    }

    /** @return int<1, self::MAX_SIZE> */
    private static function limit(string $pageSize): int
    {
        if ($pageSize === '') {
            return self::DEFAULT_SIZE;
        }

        if (!ctype_digit($pageSize) || strlen($pageSize) > 9) {
            throw new InvalidPageRequest('pageSize', 'pageSize must be a whole number that is not negative.');
        }

        $size = (int) $pageSize;

        return $size < 1 ? self::DEFAULT_SIZE : min($size, self::MAX_SIZE);
    }

    /** @return int<0, self::MAX_OFFSET> */
    private static function offset(string $pageToken, string $list): int
    {
        if ($pageToken === '') {
            return 0;
        }

        $claims = preg_match('/\A[A-Za-z0-9_-]{1,200}\z/', $pageToken) === 1
            ? json_decode((string) base64_decode(strtr($pageToken, '-_', '+/'), true), true, 2)
            : null;

        if (
            !is_array($claims)
            || ($claims['v'] ?? null) !== self::VERSION
            || ($claims['f'] ?? null) !== $list
            || !is_int($offset = $claims['o'] ?? null)
            || $offset < 0
            || $offset > self::MAX_OFFSET
        ) {
            throw new InvalidPageRequest('pageToken', 'pageToken is not valid for this list.');
        }

        return $offset;
    }
}
