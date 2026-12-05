<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony;

use Kadupul\Alerting\Application\Port\AlertingLog;
use Kadupul\Alerting\Application\Port\Clock;
use Kadupul\Alerting\Application\PruneHistory;
use Kadupul\Alerting\Domain\HistoryRetention;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'kadupul:alerting:prune', description: 'Preview or delete one bounded page of ended alert history.')]
final class PruneHistoryCommand extends Command
{
    public function __construct(private readonly PruneHistory $prune, private readonly Clock $clock, private readonly AlertingLog $logger)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('before', null, InputOption::VALUE_REQUIRED, 'Required exclusive cutoff, YYYY-MM-DD at midnight UTC, earlier than now.');
        $this->addOption('after-id', null, InputOption::VALUE_REQUIRED, 'Continue after this incident id; start each new sweep at 0.', '0');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Incidents to inspect (1-500), including retained incidents.', '100');
        $this->addOption('execute', null, InputOption::VALUE_NONE, 'Delete eligible history. Without this flag, preview only.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $value = $input->getOption('before');
            $date = is_string($value) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) === 1
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC')) : false;
            if ($date === false || $date->format('Y-m-d') !== $value || $date >= $this->clock->now()) {
                throw new \InvalidArgumentException('--before must be a past date in YYYY-MM-DD format (UTC).');
            }
            $retention = new HistoryRetention($date->getTimestamp(), self::integer($input->getOption('after-id')), self::integer($input->getOption('limit')));
        } catch (\InvalidArgumentException $error) {
            $output->writeln('<error>' . $error->getMessage() . '</error>');

            return Command::INVALID;
        }
        $execute = $input->getOption('execute') === true;
        try {
            $report = ($this->prune)($retention, $execute);
        } catch (\Throwable $error) {
            $this->logger->error('Alert history maintenance failed: {error}', ['error' => $error::class]);
            $output->writeln('<error>Alert history maintenance failed. Check the primary database and ALERTING log; inspect again before retrying. A page over 1000 notifications requires a smaller --limit.</error>');

            return Command::FAILURE;
        }
        $output->writeln(sprintf('%s: %d incidents, %d notifications; %d incidents examined; cutoff %s UTC.', $execute ? 'Deleted' : 'Would delete', $report->incidents, $report->notifications, $report->examined, $date->format('Y-m-d')));
        $output->writeln($report->examined === 0 ? 'End of sweep. Start the next sweep with --after-id=0.' : 'Continue with the same cutoff and --after-id=' . $report->afterId . '.');

        return Command::SUCCESS;
    }

    private static function integer(mixed $value): int
    {
        if (!is_string($value) || preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value) !== 1) {
            throw new \InvalidArgumentException('--after-id and --limit must be canonical nonnegative whole numbers.');
        }

        return (int) $value;
    }
}
