<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Console;

use Kadupul\IdentityAccess\Application\Command\RotateSecondFactorKey;
use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;
use Kadupul\IdentityAccess\Infrastructure\Crypto\TwoFactorKeyFile;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Create or rotate the second-factor key file (docs/upgrading-authentication.md).
 * A rotation can be interrupted and run again; it keeps the old key until every
 * secret is re-encrypted. Run it as the account that owns the key file.
 */
#[AsCommand(name: 'kadupul:security:two-factor-key', description: 'Create or rotate the key that encrypts second-factor secrets.')]
final readonly class TwoFactorKeyCommand
{
    public function __construct(
        private TwoFactorKeyFile $keys,
        private RotateSecondFactorKey $rotate,
        private ?int $effectiveUser = null,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('generate (create the key if there is none), rotate, or status.')]
        string $action = 'status',
        #[Option('Stop a rotation after this many secrets (testing an interruption).')]
        ?int $limit = null,
    ): int {
        try {
            return match ($action) {
                'generate' => $this->generate($io),
                'rotate' => $this->rotate($io, $limit),
                'status' => $this->status($io),
                default => $this->usage($io),
            };
        } catch (TwoFactorUnavailable $error) {
            $io->error($error->getMessage());

            return Command::FAILURE;
        }
    }

    private function generate(SymfonyStyle $io): int
    {
        $this->warnAsRoot($io);
        $io->success($this->keys->generate()
            ? sprintf('Created the second-factor key %s. Copy it, keeping mode 0600, to every remote collector that serves the web interface.', $this->keys->path())
            : sprintf('The second-factor key %s already exists; it was not changed.', $this->keys->path()));

        return Command::SUCCESS;
    }

    private function rotate(SymfonyStyle $io, ?int $limit): int
    {
        if ($limit !== null && $limit < 0) {
            return $this->usage($io);
        }
        $this->warnAsRoot($io);
        $this->keys->keys();
        $result = ($this->rotate)($limit);
        if (!$result['completed']) {
            $io->warning(sprintf('Re-encrypted %d secrets and stopped; run the rotation again to finish. Both keys stay in use until then.', $result['reencrypted']));

            return Command::FAILURE;
        }
        $io->success(sprintf('Re-encrypted %d secrets; %s now holds only the new key. Copy it to every remote collector that serves the web interface.', $result['reencrypted'], $this->keys->path()));

        return Command::SUCCESS;
    }

    private function status(SymfonyStyle $io): int
    {
        $this->keys->keys();
        $io->writeln(sprintf('Key file: %s (%s)', $this->keys->path(), $this->keys->rotationInProgress() ? 'rotation in progress' : 'readable'));

        return Command::SUCCESS;
    }

    /** A key file root creates is unreadable to the web server, which then fails closed. */
    private function warnAsRoot(SymfonyStyle $io): void
    {
        if (TwoFactorKeyFile::runsAsRoot($this->effectiveUser)) {
            $io->warning('Running as root: the key file will belong to root. Run this command as the web server account, or change the owner of the key file afterwards.');
        }
    }

    private function usage(SymfonyStyle $io): int
    {
        $io->error('Use generate, rotate [--limit=N] or status.');

        return Command::INVALID;
    }
}
