<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Platform\Infrastructure\Logging;

use Doctrine\DBAL\Connection;
use Kadupul\Platform\Infrastructure\Legacy\LegacyLogText;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Psr\Log\AbstractLogger;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * The PSR-3 logger behind the `logger` service, so Symfony services and
 * framework components write to the destinations cacti_log() uses: cacti.log,
 * syslog or both, as the local database's log settings select, in the line
 * format the log viewer reads. Records take the SYMFONY category.
 *
 * Errors and warnings are always written, as cacti_log() writes unlevelled
 * lines; notice, info and debug records wait for the Medium, High and Debug
 * log_verbosity levels. Context values whose key names a secret are redacted,
 * and the messages of exceptions in the context are withheld;
 * the rest fill {placeholders} or follow the message as JSON, with the process
 * id so lines from one request or command can be told apart.
 *
 * Logging never fails the caller. A warning or error that cannot reach its
 * destination goes to PHP's error_log instead, where Symfony's default logger
 * sent it before.
 */
final class OperatorLogger extends AbstractLogger
{
    public const string CATEGORY = 'SYMFONY';

    /**
     * PSR-3 level => cacti.log marker and the POLLER_VERBOSITY_* level that
     * enables it, or null for always. The markers are the ones the log viewer
     * filters on and cacti_log() maps to syslog priorities.
     */
    private const array LEVELS = [
        LogLevel::EMERGENCY => ['ERROR', null],
        LogLevel::ALERT => ['ERROR', null],
        LogLevel::CRITICAL => ['ERROR', null],
        LogLevel::ERROR => ['ERROR', null],
        LogLevel::WARNING => ['WARNING', null],
        LogLevel::NOTICE => ['NOTICE', 3],
        LogLevel::INFO => ['INFO', 4],
        LogLevel::DEBUG => ['DEBUG', 5],
    ];

    /**
     * Matched against a context key lower-cased with everything but letters and
     * digits removed. `params` is where Doctrine's logging middleware puts bound
     * query values, which can include credentials.
     */
    private const string SECRET_KEY = '/password|passwd|passphrase|^pass$|^pwd?$|secret|token|credential|authori[sz]ation|cookie|session|sessid|^sid$|apikey|privatekey|csrf|dsn|^otp$|^params$/';

    private const string REDACTED = '[redacted]';

    private const string WITHHELD = '[exception message withheld]';

    private const int SHORTEST_WITHHELD = 4;

    private const int JSON = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR;

    /** Nested context arrays deeper than this are summarized, so one record stays bounded. */
    private const int DEPTH = 3;

    private ?string $verbosity = null;

    private bool $writing = false;

    /**
     * @param \Closure(): Connection $settings the connection whose settings table
     *     cacti_log() reads; resolved on first use, because the connection's own
     *     logging middleware depends on this logger
     * @param \Closure(): LegacyOperatorLog $log resolved on first write, so building
     *     the logger, which most services and listeners receive, creates nothing else
     */
    public function __construct(
        #[AutowireServiceClosure('doctrine.dbal.local_connection')]
        private readonly \Closure $settings,
        #[AutowireServiceClosure(LegacyOperatorLog::class)]
        private readonly \Closure $log,
    ) {}

    /**
     * @param mixed $level
     * @param array<mixed> $context
     */
    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (!\is_string($level) || !isset(self::LEVELS[$level])) {
            throw new InvalidArgumentException('Unknown log level: ' . get_debug_type($level));
        }
        [$marker, $gate] = self::LEVELS[$level];
        $line = $marker . ': ' . self::format(self::text($message), $context);
        // A record raised while one is written, such as a query the settings
        // connection logs, must not query the database again.
        if ($this->writing) {
            $this->fallback($gate, $line);

            return;
        }
        $this->writing = true;
        try {
            if ($gate !== null && !LegacyOperatorLog::loudEnough($gate, $this->verbosity())) {
                return;
            }
            if (($this->log)()->record(($this->settings)(), self::CATEGORY, $line, $gate)) {
                return;
            }
        } catch (\Throwable) {
            // The destination could not be read or written; fall back below.
        } finally {
            $this->writing = false;
        }
        $this->fallback($gate, $line);
    }

    /**
     * Re-reads log_verbosity for the next request or message a long-running
     * worker handles; config/services.yaml tags it kernel.reset.
     */
    public function reset(): void
    {
        $this->verbosity = null;
    }

    /**
     * log_verbosity, read once rather than for every record a request skips.
     * An unreadable value is the declared default, Low, which read_config_option()
     * also returns while the database is down.
     */
    private function verbosity(): string
    {
        if ($this->verbosity === null) {
            try {
                $found = ($this->settings)()->fetchOne('SELECT value FROM settings WHERE name = ?', ['log_verbosity']);
            } catch (\Throwable) {
                $found = false;
            }
            // A missing row reads as false; values are stored as strings.
            $this->verbosity = \is_string($found) || \is_int($found) ? (string) $found : '2';
        }

        return $this->verbosity;
    }

    /** Warnings and errors are kept in PHP's error_log; quieter records are dropped. */
    private function fallback(?int $gate, string $line): void
    {
        if ($gate === null) {
            error_log(self::CATEGORY . ' ' . LegacyLogText::neutralize($line));
        }
    }

    /**
     * Exception messages can quote DSNs, SQL values or URLs with tokens, so the
     * message of every top-level Throwable in the context, and of its previous
     * exceptions, of four bytes or more, is replaced wherever it appears: in the message itself, such
     * as HttpKernel's "Uncaught PHP Exception" text, and in string values.
     *
     * @param array<mixed> $context
     */
    private static function format(string $message, array $context): string
    {
        $withheld = [];
        foreach ($context as $value) {
            for ($error = $value instanceof \Throwable ? $value : null; $error !== null; $error = $error->getPrevious()) {
                // Shorter messages cannot hold a usable credential, and replacing
                // them would mangle every word that contains them.
                foreach ([$error->getMessage(), self::flattened($error->getMessage())] as $text) {
                    if (\strlen($text) >= self::SHORTEST_WITHHELD) {
                        $withheld[$text] = self::WITHHELD;
                    }
                }
            }
        }
        $message = strtr($message, $withheld);
        $replacements = [];
        $rest = [];
        foreach ($context as $key => $value) {
            $key = (string) $key;
            $value = self::secret($key) ? self::REDACTED : self::normalize($value, 0, $withheld);
            if (str_contains($message, '{' . $key . '}')) {
                $replacements['{' . $key . '}'] = \is_array($value) ? (string) json_encode($value, self::JSON) : self::scalar($value);
            } else {
                $rest[$key] = $value;
            }
        }
        $rest['pid'] ??= getmypid();

        return strtr($message, $replacements) . ' ' . json_encode($rest, self::JSON);
    }

    /**
     * The message as Symfony's FlattenException, which HttpKernel logs, spells
     * it: an anonymous class name loses its NUL byte and file path and becomes
     * "Parent@anonymous", "Interface@anonymous" or "class@anonymous". The pattern
     * and naming follow FlattenException::setMessage(); a test compares the two.
     */
    private static function flattened(string $message): string
    {
        if (!str_contains($message, "@anonymous\0")) {
            return $message;
        }

        return preg_replace_callback(
            '/[a-zA-Z_\x7f-\xff][\\\\a-zA-Z0-9_\x7f-\xff]*+@anonymous\x00.*?\.php(?:0x?|:[0-9]++\$)?[0-9a-fA-F]++/',
            static fn(array $match): string => class_exists($match[0], false) ? self::anonymousName($match[0]) : $match[0],
            $message,
        ) ?? $message;
    }

    /** @param class-string $class */
    private static function anonymousName(string $class): string
    {
        $parent = get_parent_class($class);
        if ($parent !== false) {
            return $parent . '@anonymous';
        }
        $interfaces = class_implements($class);

        return ($interfaces === [] || $interfaces === false ? 'class' : array_key_first($interfaces)) . '@anonymous';
    }

    private static function secret(string $key): bool
    {
        return preg_match(self::SECRET_KEY, (string) preg_replace('/[^a-z0-9]/', '', strtolower($key))) === 1;
    }

    /**
     * @param array<string, string> $withheld exception messages => marker
     *
     * @return scalar|array<mixed>|null
     */
    private static function normalize(mixed $value, int $depth, array $withheld): mixed
    {
        return match (true) {
            \is_float($value) && !is_finite($value) => (string) $value,
            \is_string($value) => strtr($value, $withheld),
            $value === null, \is_scalar($value) => $value,
            \is_array($value) => $depth >= self::DEPTH ? '[array(' . \count($value) . ')]' : self::normalizeArray($value, $depth + 1, $withheld),
            // The message is left out: it may quote input or credentials.
            // get_debug_type() names an anonymous class without its file path.
            $value instanceof \Throwable => get_debug_type($value) . ' at ' . basename($value->getFile()) . ':' . $value->getLine(),
            $value instanceof \SensitiveParameterValue => self::REDACTED,
            $value instanceof \DateTimeInterface => $value->format(\DATE_ATOM),
            $value instanceof \UnitEnum => $value::class . '::' . $value->name,
            $value instanceof \Stringable => strtr(self::text($value), $withheld),
            \is_object($value) => '[object ' . $value::class . ']',
            default => '[' . get_debug_type($value) . ']',
        };
    }

    /**
     * @param array<mixed> $value
     * @param array<string, string> $withheld
     *
     * @return array<mixed>
     */
    private static function normalizeArray(array $value, int $depth, array $withheld): array
    {
        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[$key] = self::secret((string) $key) ? self::REDACTED : self::normalize($item, $depth, $withheld);
        }

        return $normalized;
    }

    /** A __toString() that throws must not fail the caller either. */
    private static function text(string|\Stringable $value): string
    {
        try {
            return (string) $value;
        } catch (\Throwable) {
            return '[unprintable ' . get_debug_type($value) . ']';
        }
    }

    private static function scalar(string|int|float|bool|null $value): string
    {
        return match (true) {
            $value === null => 'null',
            \is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };
    }
}
