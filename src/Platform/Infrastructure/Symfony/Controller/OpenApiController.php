<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** The OpenAPI document of the REST API. */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final readonly class OpenApiController
{
    public function __construct(
        private OpenApiFactoryInterface $documents,
        #[Autowire(service: 'api_platform.openapi.normalizer')]
        private NormalizerInterface $normalizer,
    ) {}

    #[Route('/v1/openapi.json', name: 'api_openapi', methods: ['GET'], stateless: true)]
    public function __invoke(Request $request): JsonResponse
    {
        $document = ($this->documents)(['base_url' => $request->getBaseUrl()]);

        return (new JsonResponse(headers: ['Cache-Control' => 'private, no-store']))
            ->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            ->setData($this->normalizer->normalize($document, 'json'));
    }
}
