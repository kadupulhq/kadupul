<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Contract\Api;

/** The filters and the page of one API list request, checked before any query runs. */
final readonly class ListRequest
{
    private const int MAX_FILTER_BYTES = 200;

    /** @param array<string, string> $filters */
    private function __construct(private array $filters, public PageWindow $window) {}

    /**
     * @param array<array-key, mixed> $query the parsed query string
     * @param mixed $arguments the arguments of an MCP tool, which take the place of the query string, or null
     * @param list<string> $names the filters this list has
     * @throws InvalidPageRequest
     */
    public static function fromRequest(string $resource, array $query, mixed $arguments, array $names): self
    {
        if (is_array($arguments)) {
            // A query string has only text, and leaves out what has no value.
            $query = array_map(static fn(mixed $value): mixed => match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                is_int($value) => (string) $value,
                default => $value,
            }, array_filter($arguments, static fn(mixed $value): bool => $value !== null));
        }

        return self::fromQuery($resource, $query, $names);
    }

    /**
     * @param array<array-key, mixed> $query the parsed query string
     * @param list<string> $names the filters this list has
     * @throws InvalidPageRequest for a value that cannot be used, or a parameter the list does not have
     */
    public static function fromQuery(string $resource, array $query, array $names): self
    {
        $filters = $page = [];
        foreach ($query as $name => $value) {
            $name = (string) $name;
            $isPage = in_array($name, ['pageSize', 'pageToken'], true);
            if (!$isPage && !in_array($name, $names, true)) {
                // The name is the caller's own text, so only a plain one is repeated.
                throw new InvalidPageRequest(preg_match('/\A\w{1,64}\z/', $name) === 1 ? $name : 'query string', 'This list has no such parameter.');
            }
            if (!is_string($value)) {
                throw new InvalidPageRequest($name, "$name must have one value.");
            }
            if ($isPage) {
                $page[$name] = $value;
                continue;
            }
            $value = trim($value, ' ');
            if (strlen($value) > self::MAX_FILTER_BYTES || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                throw new InvalidPageRequest($name, "$name must be UTF-8 text of at most " . self::MAX_FILTER_BYTES . ' bytes.');
            }
            if ($value !== '') {
                $filters[$name] = $value;
            }
        }

        return new self($filters, PageWindow::fromRequest($resource, $filters, $page['pageSize'] ?? null, $page['pageToken'] ?? null));
    }

    /** The filter's text, or an empty string when the request does not have it. */
    public function filter(string $name): string
    {
        return $this->filters[$name] ?? '';
    }

    /**
     * The value for a filter that takes one of a fixed set of words, or null when the request does not have it.
     *
     * @template T
     * @param non-empty-array<string, T> $choices value by word
     * @return T|null
     * @throws InvalidPageRequest
     */
    public function choice(string $name, array $choices): mixed
    {
        $value = $this->filter($name);
        if ($value === '') {
            return null;
        }

        return array_key_exists($value, $choices)
            ? $choices[$value]
            : throw new InvalidPageRequest($name, "$name must be one of " . implode(', ', array_keys($choices)) . '.');
    }

    /**
     * The ID in a filter that names a resource, such as "sites/3", or null when the request does not have it.
     *
     * @throws InvalidPageRequest
     */
    public function resourceId(string $name, string $collection): ?int
    {
        $value = $this->filter($name);
        if ($value === '') {
            return null;
        }
        // Resource IDs are unsigned 32-bit columns at most.
        if (preg_match('~\A' . $collection . '/([1-9][0-9]{0,9})\z~', $value, $match) !== 1 || (int) $match[1] > 4294967295) {
            throw new InvalidPageRequest($name, "$name must be a resource name such as $collection/3.");
        }

        return (int) $match[1];
    }
}
