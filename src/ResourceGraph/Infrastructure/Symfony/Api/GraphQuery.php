<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use Kadupul\Platform\Contract\Api\InvalidPageRequest;
use Kadupul\Platform\Contract\Api\PageWindow;
use Kadupul\ResourceGraph\Domain\GraphId;
use Kadupul\ResourceGraph\Domain\GraphTime;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Symfony\Component\HttpFoundation\Request;

/**
 * The query string of one graph request, checked before the daemon is asked.
 * It follows ListRequest, but the page token is the daemon's own and is not
 * read here.
 */
final readonly class GraphQuery
{
    private const int MAX_FILTER_BYTES = 200;
    private const int MAX_PATH_BYTES = 4096;
    private const int MAX_TOKEN_BYTES = 2048;
    public const array TIMES = ['effectiveTime', 'knownAt'];

    /** @param array<string, string> $values */
    private function __construct(private array $values) {}

    /**
     * @param array<string, mixed> $context a state provider's context
     * @param list<string> $names the parameters the operation has
     * @throws InvalidPageRequest
     */
    public static function from(array $context, array $names): self
    {
        $request = $context['request'] ?? null;

        return new self(self::checked($request instanceof Request ? $request->query->all() : [], $names));
    }

    /**
     * @param array<array-key, mixed> $query
     * @param list<string> $names
     * @return array<string, string>
     */
    private static function checked(array $query, array $names): array
    {
        $values = [];
        foreach ($query as $name => $value) {
            $name = (string) $name;
            if (!in_array($name, $names, true)) {
                throw new InvalidPageRequest(preg_match('/\A\w{1,64}\z/', $name) === 1 ? $name : 'query string', 'This request has no such parameter.');
            }
            if (!is_string($value)) {
                throw new InvalidPageRequest($name, "$name must have one value.");
            }
            $limit = match ($name) {
                'path' => self::MAX_PATH_BYTES,
                'pageToken' => self::MAX_TOKEN_BYTES,
                default => self::MAX_FILTER_BYTES,
            };
            if (strlen($value) > $limit || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                throw new InvalidPageRequest($name, "$name must be UTF-8 text of at most $limit bytes.");
            }
            if ($value !== '') {
                $values[$name] = $value;
            }
        }

        return $values;
    }

    public function text(string $name): string
    {
        return $this->values[$name] ?? '';
    }

    public function flag(string $name): bool
    {
        return match ($this->text($name)) {
            '', 'false' => false,
            'true' => true,
            default => throw new InvalidPageRequest($name, "$name must be one of true, false."),
        };
    }

    /** An id, alone or as its resource name such as graph/scopes/ks_..., or '' when absent. */
    public function id(string $name, GraphId $kind, string $collection): string
    {
        $value = $this->text($name);
        if ($value === '') {
            return '';
        }
        $id = str_starts_with($value, "graph/$collection/") ? substr($value, strlen("graph/$collection/")) : $value;

        return $kind->matches($id) ? $id : throw new InvalidPageRequest($name, "$name is not a valid identifier.");
    }

    public function type(): string
    {
        $type = $this->text('type');

        return $type === '' || preg_match('~\A[a-z][a-z0-9_.-]*/[A-Za-z][A-Za-z0-9_-]*\z~D', $type) === 1
            ? $type
            : throw new InvalidPageRequest('type', 'type must be a resource type such as ietf.network/Node.');
    }

    public function selection(): ReadSelection
    {
        return new ReadSelection($this->time('effectiveTime'), $this->time('knownAt'), $this->flag('includeAliases'));
    }

    public function page(): PageCursor
    {
        $size = $this->text('pageSize');
        if ($size !== '' && (!ctype_digit($size) || strlen($size) > 9)) {
            throw new InvalidPageRequest('pageSize', 'pageSize must be a whole number that is not negative.');
        }
        $token = $this->text('pageToken');
        if ($token !== '' && preg_match('/\A[\x21-\x7e]+\z/D', $token) !== 1) {
            throw new InvalidPageRequest('pageToken', 'pageToken is not valid for this list.');
        }
        $size = (int) $size;

        return new PageCursor($size < 1 ? PageWindow::DEFAULT_SIZE : min($size, PageWindow::MAX_SIZE), $token);
    }

    private function time(string $name): int
    {
        $value = $this->text($name);

        return $value === '' ? 0 : GraphTime::parse($value) ?? throw new InvalidPageRequest($name, "$name must be an RFC 3339 time such as 2027-01-01T00:00:00Z.");
    }
}
