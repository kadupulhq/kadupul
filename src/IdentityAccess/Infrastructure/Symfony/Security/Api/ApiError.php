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
 * Messages are fixed text: only InvalidPageRequest, written for clients, is shown.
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

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $violations what is wrong with each refused field, as fixed text
     */
    public function response(array $headers = [], ?int $status = null, array $violations = []): JsonResponse
    {
        [$default, $message] = match ($this) {
            self::InvalidArgument => [400, 'The request is not valid.'],
            self::Unauthenticated => [401, 'The request needs a valid API token.'],
            self::PermissionDenied => [403, 'This request is not allowed.'],
            self::NotFound => [404, 'The resource was not found.'],
            self::ResourceExhausted => [429, 'Too many requests. Try again later.'],
            self::Internal => [500, 'The request failed.'],
            self::Unavailable => [503, 'The service is unavailable. Try again later.'],
        };
        $status ??= $default;
        if ($status === 401) {
            $headers['WWW-Authenticate'] = 'Bearer';
        }

        $error = ['code' => $status, 'message' => $message, 'status' => $this->value];
        if ($violations !== []) {
            $error['details'] = [[
                '@type' => 'type.googleapis.com/google.rpc.BadRequest',
                'fieldViolations' => array_map(
                    static fn(string $field, string $description): array => ['field' => $field, 'description' => $description],
                    array_keys($violations),
                    $violations,
                ),
            ]];
        }

        return new JsonResponse(
            ['error' => $error],
            $status,
            $headers + ['Cache-Control' => 'private, no-store'],
        );
    }
}
