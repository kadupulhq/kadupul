<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Mcp;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\Platform\Contract\Api\InvalidPageRequest;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gives a refused tool call the fixed text of the REST API. The MCP handler
 * shows an HTTP exception's message to the client; any other error is
 * "Internal server error."
 *
 * @implements ProviderInterface<object>
 */
#[AsDecorator('api_platform.mcp.state_provider', priority: -100, onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]
final readonly class ToolErrorProvider implements ProviderInterface
{
    /** @param ProviderInterface<object> $inner */
    public function __construct(private ProviderInterface $inner) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        try {
            return $this->inner->provide($operation, $uriVariables, $context);
        } catch (InvalidPageRequest $error) {
            throw new BadRequestHttpException($error->field . ': ' . $error->getMessage(), $error);
        } catch (AccessDeniedHttpException $error) {
            throw new AccessDeniedHttpException('This request is not allowed.', $error);
        } catch (NotFoundHttpException $error) {
            throw new NotFoundHttpException('The resource was not found.', $error);
        }
    }
}
