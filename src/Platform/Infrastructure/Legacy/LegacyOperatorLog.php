<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * cacti_log() for level-less messages, without the legacy bootstrap. Operators
 * grep cacti.log for these lines, so format and destinations follow
 * lib/functions.php; the write stays best effort, as it is there.
 */
final readonly class LegacyOperatorLog
{
    private const array DATE = [0 => 'm%1$sd%1$sY', 1 => 'M%1$sd%1$sY', 2 => 'd%1$sm%1$sY', 3 => 'd%1$sM%1$sY', 4 => 'Y%1$sm%1$sd', 5 => 'Y%1$sM%1$sd'];
    private const array SEPARATOR = [0 => '-', 1 => '/', 2 => '.'];

    /**
     * @param string $os PHP_OS, which include/global.php reads to set cacti_server_os
     * @param (\Closure(int, int, string): void)|null $syslog test-only: receives the
     *     facility, priority and line instead of the system logger
     */
    public function __construct(
        private string $projectDir,
        private Filesystem $filesystem,
        private ClockInterface $clock,
        private string $os = PHP_OS,
        private ?\Closure $syslog = null,
    ) {}

    /**
     * Callers must not pass $environ = 'POLLER': there is no poller id here, so
     * cacti_log()'s "Poller[id] PID[pid]" prefix for that environ cannot be reproduced.
     *
     * @param ?int $level cacti_log()'s fourth argument, a POLLER_VERBOSITY_* value, or null for none
     *
     * @return bool false only when the settings select the log file and the
     *     line could not be appended to it; a line the settings suppress counts
     *     as handled, as it does in cacti_log()
     */
    public function record(Connection $settings, string $environ, string $message, ?int $level = null): bool
    {
        if (trim($message) === '') {
            return true;
        }
        // While the database is down, read_config_option() reads every row
        // as missing, so cacti_log() still writes with the declared defaults;
        // a refused or failed connection does the same here. After one, the
        // rest read as missing too, rather than reconnecting for each setting.
        // Other read failures, such as a missing settings table, still mean
        // the destination is unknown and nothing is written.
        $unreadable = false;
        $row = static function (string $name) use ($settings, &$unreadable): ?string {
            if ($unreadable) {
                return null;
            }
            try {
                $found = $settings->fetchOne('SELECT value FROM settings WHERE name = ?', [$name]);
            } catch (ConnectionException) {
                $unreadable = true;

                return null;
            }

            return $found === false || !is_scalar($found) ? null : (string) $found;
        };
        $value = static fn(string $name, string $default): string => $row($name) ?? $default;
        if ($level !== null && !self::loudEnough($level, $value('log_verbosity', '2'))) {
            return true;
        }
        $written = true;
        $environ = LegacyLogText::neutralize($environ);
        $text = LegacyLogText::neutralize((string) preg_replace('/\s*[\r\n]+\s*/', ' ', $message));
        $destination = (int) $value('log_destination', '1');
        if (($destination === 1 || $destination === 2) && $value('log_verbosity', '2') !== '1') {
            $format = self::dateFormat($row('default_date_format'), $row('default_datechar'));
            $file = $value('path_cactilog', '');
            $file = $file === '' ? $this->projectDir . '/log/cacti.log' : $file;
            // cacti_log() never creates the log directory, and appendToFile()
            // would; path_cactilog comes from the database, so it must not be
            // able to create one anywhere the process can write.
            $written = false;
            if (is_dir(dirname($file))) {
                try {
                    $this->filesystem->appendToFile($file, $this->clock->now()->format($format) . ' - ' . $environ . ' ' . $text . PHP_EOL, true);
                    $written = true;
                } catch (IOException) {
                    // Best effort, as in cacti_log(): a log failure must not fail the command.
                }
            }
        }
        if ($destination === 2 || $destination === 3) {
            // Type is picked by marker precedence first, exactly like cacti_log()'s
            // if/elseif chain, and only that type's gate is then consulted; a gate
            // that is off must not fall through to a lower-precedence marker.
            // cacti_log() tests each gate for PHP truthiness, so '0' is off too,
            // and the defaults are those declared in include/global_settings.php.
            $priority = match (true) {
                str_contains($message, 'ERROR:') => (bool) $value('log_perror', 'on') ? LOG_CRIT : null,
                str_contains($message, 'WARNING:') => (bool) $value('log_pwarn', '') ? LOG_WARNING : null,
                str_contains($message, 'STATS:'), str_contains($message, 'NOTICE:') => (bool) $value('log_pstats', '') ? LOG_INFO : null,
                default => null,
            };
            if ($priority !== null) {
                $this->send($priority, $environ . ': ' . LegacyLogText::neutralize($message));
            }
        }

        return $written;
    }

    /**
     * date_time_format() as include/global.php:528 runs it. That line comes
     * before global_settings.php, so a missing row reads as null rather than
     * the declared default. The loose comparisons and the key lookup are
     * PHP's own, so every value maps as it does there: null matches format 0
     * and misses every separator.
     */
    private static function dateFormat(?string $format, ?string $separator): string
    {
        $character = isset(self::SEPARATOR[$separator]) ? self::SEPARATOR[$separator] : self::SEPARATOR[1];
        foreach (self::DATE as $code => $layout) {
            if (($format <=> $code) === 0) {
                return sprintf($layout, $character) . ' H:i:s';
            }
        }

        return sprintf(self::DATE[4], $character) . ' H:i:s';
    }

    /**
     * cacti_log()'s level gate (lib/functions.php:1343-1359), compared as
     * loosely as there. Selective debug is not honoured: it keys on the running
     * script's file name, which a command does not have.
     *
     * @param int $level a POLLER_VERBOSITY_* value
     * @param string $verbosity the log_verbosity setting as stored
     */
    public static function loudEnough(int $level, string $verbosity): bool
    {
        // POLLER_VERBOSITY_DEVDBG (6) passes its own level and LOW (2) and below.
        if (($verbosity <=> 6) === 0) {
            return $level === 6 || $level <= 2;
        }

        return !($level > $verbosity);
    }

    private function send(int $priority, string $line): void
    {
        // cacti_log() logs to LOG_USER when cacti_server_os is 'win32', which
        // global.php sets whenever PHP_OS contains "WIN".
        $facility = str_contains($this->os, 'WIN') ? LOG_USER : LOG_SYSLOG;
        if ($this->syslog !== null) {
            ($this->syslog)($facility, $priority, $line);

            return;
        }
        openlog('Cacti', LOG_NDELAY | LOG_PID, $facility);
        syslog($priority, $line);
        closelog();
    }
}
