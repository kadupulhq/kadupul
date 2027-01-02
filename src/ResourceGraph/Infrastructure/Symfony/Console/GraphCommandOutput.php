<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Console;

use Kadupul\ResourceGraph\Application\Command\GraphOperatorDenied;
use Kadupul\ResourceGraph\Application\Error\GraphRpcException;
use Kadupul\ResourceGraph\Domain\GraphId;
use Kadupul\ResourceGraph\Domain\Scope;
use Kadupul\ResourceGraph\Domain\Source;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/** One JSON document or a text form per run, and a non-zero exit on every failure. */
final class GraphCommandOutput
{
    /**
     * @param callable(): array<string, mixed> $run
     */
    public static function run(SymfonyStyle $io, bool $json, callable $run): int
    {
        try {
            $document = $run();
        } catch (\Throwable $error) {
            [$status, $message, $code] = match (true) {
                $error instanceof \InvalidArgumentException => ['INVALID_ARGUMENT', $error->getMessage(), Command::INVALID],
                $error instanceof GraphOperatorDenied => ['PERMISSION_DENIED', $error->getMessage(), Command::FAILURE],
                // The operator is shown the daemon's own text, which the API never is.
                $error instanceof GraphRpcException => [$error->status(), $error->getMessage(), Command::FAILURE],
                default => ['INTERNAL', 'The command failed.', Command::FAILURE],
            };
            if ($json) {
                self::write($io, ['error' => ['status' => $status, 'message' => $message]]);
            } else {
                $io->getErrorStyle()->error(trim($status . ': ' . $message));
            }

            return $code;
        }
        if ($json) {
            self::write($io, $document);
        } else {
            $io->writeln(json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
        }

        return Command::SUCCESS;
    }

    /** @param array<string, mixed> $document */
    private static function write(SymfonyStyle $io, array $document): void
    {
        $io->writeln(json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
    }

    /** The caller's key, so that a repeat returns the first result, or a new one. */
    public static function key(?string $idempotencyKey): string
    {
        if ($idempotencyKey === null) {
            return Uuid::v4()->toRfc4122();
        }

        return preg_match('/\A[\x21-\x7e]{1,128}\z/D', $idempotencyKey) === 1
            ? $idempotencyKey
            : throw new \InvalidArgumentException('--idempotency-key must be 1 to 128 printable characters.');
    }

    public static function scopeId(string $id, string $name): string
    {
        return GraphId::Scope->matches($id) ? $id : throw new \InvalidArgumentException("$name must be a scope id.");
    }

    public static function text(string $value, string $name): string
    {
        return $value !== '' && strlen($value) <= 1024 && mb_check_encoding($value, 'UTF-8')
            ? $value
            : throw new \InvalidArgumentException("$name is required and must be UTF-8 text of at most 1024 bytes.");
    }

    /** @return array<string, string> */
    public static function scope(Scope $scope): array
    {
        return ['id' => $scope->id, 'parentId' => $scope->parentId, 'name' => $scope->name, 'kind' => $scope->kind, 'path' => $scope->path, 'revision' => $scope->revision];
    }

    /** @return array<string, mixed> */
    public static function source(Source $source): array
    {
        $definition = $source->definition;

        return [
            'id' => $source->id,
            'name' => $definition->name,
            'connector' => $definition->connector,
            'scopeId' => $definition->scopeId,
            'endpoint' => $definition->endpoint,
            'credentialRef' => $definition->credentialRef,
            'enabled' => $definition->enabled,
            // An empty map is an object in JSON.
            'settings' => (object) $definition->settings,
            'revision' => $source->revision,
        ];
    }

    private function __construct() {}
}
