<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Console;

use Kadupul\IdentityAccess\Application\Command\GraphGrantRefused;
use Kadupul\IdentityAccess\Domain\GraphGrant;
use Kadupul\IdentityAccess\Domain\GraphPrincipalType;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** What the three grant commands share: the principal selectors and one JSON document per run. */
final class GraphGrantOutput
{
    /** @return ?array{GraphPrincipalType, string} null when neither selector is given */
    public static function principal(?string $user, ?string $group): ?array
    {
        if ($user !== null && $group !== null) {
            throw new GraphGrantRefused('Use --user or --group, not both.');
        }

        return match (true) {
            $user !== null => [GraphPrincipalType::User, $user],
            $group !== null => [GraphPrincipalType::Group, $group],
            default => null,
        };
    }

    /** @return array<string, int|string|bool|null> */
    public static function grant(GraphGrant $grant): array
    {
        return [
            'principalType' => $grant->principalType->value,
            'principalId' => $grant->principalId,
            'principalName' => $grant->principalName,
            'scope' => $grant->scopeId,
            'effect' => $grant->deny ? 'deny' : 'allow',
            'inherit' => $grant->inherit,
        ];
    }

    /**
     * @param callable(): array<string, mixed> $run returns the document
     * @param callable(SymfonyStyle, array<string, mixed>): void $render the text form
     */
    public static function run(SymfonyStyle $io, bool $json, callable $run, callable $render): int
    {
        try {
            $document = $run();
        } catch (\Throwable $error) {
            // Only a refusal is written for the operator; anything else may carry internal detail.
            $message = $error instanceof GraphGrantRefused ? $error->getMessage() : 'The command failed.';
            if ($json) {
                self::write($io, ['error' => ['message' => $message]]);
            } else {
                $io->getErrorStyle()->error($message);
            }

            return Command::FAILURE;
        }
        if ($json) {
            self::write($io, $document);
        } else {
            $render($io, $document);
        }

        return Command::SUCCESS;
    }

    /** @param array<string, mixed> $document */
    private static function write(SymfonyStyle $io, array $document): void
    {
        $io->writeln(json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
    }

    private function __construct() {}
}
