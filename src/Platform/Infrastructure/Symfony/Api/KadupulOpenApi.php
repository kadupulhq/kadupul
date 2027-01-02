<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Api;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Components;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\Model\SecurityScheme;
use ApiPlatform\OpenApi\OpenApi;
use Kadupul\Platform\Contract\Api\PageWindow;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/** Adds what the resource classes do not say: the token, paging, the error body and this document. */
#[AsDecorator('api_platform.openapi.factory')]
final readonly class KadupulOpenApi implements OpenApiFactoryInterface
{
    public function __construct(private OpenApiFactoryInterface $inner) {}

    /** @param array<string, mixed> $context */
    #[\Override]
    public function __invoke(array $context = []): OpenApi
    {
        $document = ($this->inner)($context);
        $paths = new Paths();
        foreach ($document->getPaths()->getPaths() as $path => $item) {
            $get = $item instanceof PathItem ? $item->getGet() : null;
            if ($get !== null) {
                $paths->addPath((string) $path, $item->withGet($this->operation((string) $path, $get)));
            }
        }
        $paths->addPath('/v1/openapi.json', new PathItem(get: $this->operation('/v1/openapi.json', new Operation(
            operationId: 'getOpenApi',
            tags: ['OpenApi'],
            responses: [200 => new Response('', $this->json(['type' => 'object']))],
            summary: 'Get this document.',
        ))));

        return $document
            // Nothing here needs 3.2, and fewer tools read it.
            ->withOpenapi('3.1.0')
            ->withPaths($paths)
            ->withTags([])
            ->withSecurity([['apiToken' => []]])
            ->withComponents($this->components($document->getComponents()));
    }

    private function operation(string $path, Operation $operation): Operation
    {
        $success = ($operation->getResponses() ?? [])[200] ?? null;
        if (!$success instanceof Response) {
            throw new \LogicException(sprintf('The operation at %s has no response body.', $path));
        }
        $responses = [
            200 => $success->withDescription('The request succeeded.'),
            401 => $this->error('The token is missing or does not work.'),
            403 => $this->error('The account may not do this, or the request must use HTTPS.'),
        ];
        $id = (string) $operation->getOperationId();
        if (str_contains($path, '{') || str_starts_with($id, 'resolve')) {
            $responses[404] = $this->error('There is no such resource, or the account may not see it.');
        }
        // Graph identifiers and times are validated on every operation, not only on lists.
        if (str_starts_with($id, 'list') || str_starts_with($path, '/v1/graph/')) {
            $responses[400] = $this->error('A parameter is unknown or not valid.');
        }
        if (str_starts_with($id, 'list')) {
            $operation = $operation->withParameters([
                ...($operation->getParameters() ?? []),
                new Parameter('pageSize', 'query', sprintf('How many to return. 0 means %d. More than %d means %2$d.', PageWindow::DEFAULT_SIZE, PageWindow::MAX_SIZE), schema: ['type' => 'integer', 'minimum' => 0, 'default' => PageWindow::DEFAULT_SIZE]),
                new Parameter('pageToken', 'query', 'The nextPageToken of the page before. The filters must be the same.', schema: ['type' => 'string']),
            ]);
        }
        $responses[429] = $this->error('Too many requests.')->withHeaders(new \ArrayObject([
            'Retry-After' => ['description' => 'How many seconds to wait.', 'schema' => ['type' => 'integer', 'minimum' => 1]],
        ]));
        ksort($responses);
        $responses['default'] = $this->error('Any other error.');

        return $operation->withResponses($responses);
    }

    private function error(string $description): Response
    {
        return new Response($description, $this->json(['$ref' => '#/components/schemas/Error']));
    }

    /**
     * @param array<string, string> $schema
     * @return \ArrayObject<string, MediaType>
     */
    private function json(array $schema): \ArrayObject
    {
        return new \ArrayObject(['application/json' => new MediaType(new \ArrayObject($schema))]);
    }

    private function components(Components $components): Components
    {
        $schemas = [];
        foreach ($components->getSchemas() ?? [] as $name => $schema) {
            $fields = $schema instanceof \ArrayObject ? $schema->getArrayCopy() : [];
            // It describes the operations of the resource, not the type.
            unset($fields['description']);
            $properties = $fields['properties'] ?? [];
            $schemas[(string) $name] = new \ArrayObject($fields + ['required' => is_array($properties) ? array_keys($properties) : []]);
        }
        // In place of API Platform's own error, which this API never returns.
        $schemas['Error'] = new \ArrayObject(self::errorBody());
        ksort($schemas);

        return $components->withSchemas(new \ArrayObject($schemas))->withSecuritySchemes(new \ArrayObject([
            'apiToken' => new SecurityScheme('http', 'A token from the API Tokens page of an account.', scheme: 'bearer'),
        ]));
    }

    /** @return array<string, mixed> */
    private static function errorBody(): array
    {
        $string = ['type' => 'string'];

        return self::object(['error' => self::object([
            'code' => ['type' => 'integer', 'description' => 'The HTTP status.'],
            'message' => $string,
            'status' => $string + ['enum' => ['INVALID_ARGUMENT', 'UNAUTHENTICATED', 'PERMISSION_DENIED', 'NOT_FOUND', 'RESOURCE_EXHAUSTED', 'INTERNAL', 'UNAVAILABLE']],
            'details' => ['type' => 'array', 'description' => 'Only when a parameter is not valid.', 'items' => self::object([
                '@type' => $string,
                'fieldViolations' => ['type' => 'array', 'items' => self::object(['field' => $string, 'description' => $string])],
            ])],
        ], ['code', 'message', 'status'])]);
    }

    /**
     * @param non-empty-array<string, array<string, mixed>> $properties
     * @param ?list<string> $required every property when null
     * @return array<string, mixed>
     */
    private static function object(array $properties, ?array $required = null): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required ?? array_keys($properties)];
    }
}
