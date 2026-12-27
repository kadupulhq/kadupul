<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security\Api;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * The error envelope of the REST API (ADR 0016), with google.rpc.Code names.
 * Messages are fixed text: no exception message ever reaches a client.
 */
enum ApiError: string
{
    case InvalidArgument = 'INVALID_ARGUMENT';
    case Unauthenticated = 'UNAUTHENTICATED';
    case PermissionDenied = 'PERMISSION_DENIED';
    case NotFound = 'NOT_FOUND';
    case ResourceExhausted = 'RESOURCE_EXHAUSTED';
    case Internal = 'INTERNAL';
    case Unavailable = 'UNAVAILABLE';

    /** Any other client error is the caller's request, and any other server error is ours. */
    public static function fromStatusCode(int $status): self
    {
        return match (true) {
            $status === 401 => self::Unauthenticated,
            $status === 403 => self::PermissionDenied,
            $status === 404 => self::NotFound,
            $status === 429 => self::ResourceExhausted,
            $status === 503 => self::Unavailable,
            $status >= 400 && $status < 500 => self::InvalidArgument,
            default => self::Internal,
        };
    }

    /** @param array<string, string> $headers */
    public function response(array $headers = [], ?int $status = null): JsonResponse
    {
        [$default, $message] = match ($this) {
            self::InvalidArgument => [400, 'The request is not valid.'],
            self::Unauthenticated => [401, 'The request needs a valid API token.'],
            self::PermissionDenied => [403, 'The account of this API token may not do this.'],
            self::NotFound => [404, 'The resource was not found.'],
            self::ResourceExhausted => [429, 'Too many requests. Try again later.'],
            self::Internal => [500, 'The request failed.'],
            self::Unavailable => [503, 'The service is unavailable. Try again later.'],
        };
        $status ??= $default;
        if ($status === 401) {
            $headers['WWW-Authenticate'] = 'Bearer';
        }

        return new JsonResponse(
            ['error' => ['code' => $status, 'message' => $message, 'status' => $this->value]],
            $status,
            $headers + ['Cache-Control' => 'private, no-store'],
        );
    }
}
