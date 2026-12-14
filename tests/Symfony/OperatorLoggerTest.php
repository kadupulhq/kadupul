<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Kernel;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Platform\Infrastructure\Logging\ConsoleErrorLog;
use Kadupul\Platform\Infrastructure\Logging\OperatorLogger;
use Kadupul\Reporting\Infrastructure\Symfony\ReportUnavailable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Process\Process;

final class OperatorLoggerTest extends TestCase
{
    private const string DATE = '03/04/2026 05:06:07';

    private string $root;
    private Connection $db;
    private string $errorLog;
    private string|false $previousErrorLog;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kadupul-logger-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/log', 0700, true);
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $this->errorLog = $this->root . '/php-error.log';
        $this->previousErrorLog = ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->previousErrorLog);
        (new Filesystem())->remove($this->root);
    }

    private function logger(?\Closure $settings = null): OperatorLogger
    {
        return new OperatorLogger($settings ?? fn(): Connection => $this->db, $this->operatorLog(...));
    }

    private function operatorLog(): LegacyOperatorLog
    {
        return new LegacyOperatorLog($this->root, new Filesystem(), new MockClock('2026-03-04 05:06:07'), 'Linux', static function (): void {});
    }

    private function set(string $name, string $value): void
    {
        $this->db->executeStatement('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
    }

    /** @return list<string> */
    private function lines(): array
    {
        $file = $this->root . '/log/cacti.log';

        return is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
    }

    private function errorLog(): string
    {
        return is_file($this->errorLog) ? (string) file_get_contents($this->errorLog) : '';
    }

    private static function pid(): string
    {
        return '{"pid":' . getmypid() . '}';
    }

    /** @param list<string> $expected markers written, in PSR-3 severity order */
    #[DataProvider('verbosity')]
    public function testLevelsMapToMarkersAndTheVerbositySetting(?string $verbosity, array $expected): void
    {
        if ($verbosity !== null) {
            $this->set('log_verbosity', $verbosity);
        }
        $logger = $this->logger();
        foreach ([LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR, LogLevel::WARNING, LogLevel::NOTICE, LogLevel::INFO, LogLevel::DEBUG] as $level) {
            $logger->log($level, $level);
        }

        self::assertSame(array_map(
            static fn(string $line): string => self::DATE . ' - SYMFONY ' . $line . ' ' . self::pid(),
            $expected,
        ), $this->lines());
        self::assertSame('', $this->errorLog());
    }

    /** @return iterable<string, array{?string, list<string>}> */
    public static function verbosity(): iterable
    {
        $always = ['ERROR: emergency', 'ERROR: alert', 'ERROR: critical', 'ERROR: error', 'WARNING: warning'];
        yield 'unset reads as Low' => [null, $always];
        yield 'None writes no file' => ['1', []];
        yield 'Low' => ['2', $always];
        yield 'Medium adds notices' => ['3', [...$always, 'NOTICE: notice']];
        yield 'High adds info' => ['4', [...$always, 'NOTICE: notice', 'INFO: info']];
        yield 'Debug adds debug' => ['5', [...$always, 'NOTICE: notice', 'INFO: info', 'DEBUG: debug']];
        // cacti_log()'s developer debug passes only Low and below and its own level.
        yield 'Developer debug' => ['6', $always];
    }

    public function testTheLogViewerClassifiesEachLevel(): void
    {
        $this->set('log_verbosity', '5');
        $logger = $this->logger();
        $logger->critical('Uncaught PHP Exception {class}', ['class' => 'RuntimeException']);
        $logger->warning('Directory authentication transport failure.', ['exception' => 'LdapException']);
        $logger->notice('Client error');
        $logger->info('Matched route');
        $logger->debug('Checking support');
        $lines = $this->lines();
        self::assertCount(5, $lines);

        // determine_display_log_entry() from lib/functions.php is the filter tail_file() applies for clog.php.
        $program = <<<'PHP'
function api_plugin_is_enabled($plugin) { return false; }
require 'lib/functions.php';
$lines = json_decode(stream_get_contents(STDIN), true);
$shown = [];
foreach ([1 => 'stats', 2 => 'warnings', 4 => 'errors', 6 => 'debug', 9 => 'non-stats', -1 => 'all'] as $type => $name) {
    $shown[$name] = array_keys(array_filter($lines, static fn(string $line): bool => determine_display_log_entry($type, $line . PHP_EOL, '')));
}
echo json_encode($shown);
PHP;
        $process = new Process([PHP_BINARY, '-n', '-r', $program], dirname(__DIR__, 2), null, json_encode($lines));
        $process->setTimeout(20);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame([
            'stats' => [],
            'warnings' => [1],
            'errors' => [0],
            'debug' => [4],
            'non-stats' => [0, 1, 2, 3, 4],
            'all' => [0, 1, 2, 3, 4],
        ], json_decode($process->getOutput(), true));
    }

    public function testContextFillsPlaceholdersAndTheRestFollowsAsJson(): void
    {
        $file = fopen('php://memory', 'r');
        $error = new \RuntimeException('contains a password=hunter2');
        $this->logger()->error('Report {id} failed for {user}: {flag} {none} {ratio} {list}', [
            'id' => 7,
            'user' => 'admin',
            'flag' => false,
            'none' => null,
            'ratio' => 0.5,
            'list' => [1, 'two'],
            'exception' => $error,
            'when' => new \DateTimeImmutable('2026-01-02 03:04:05 UTC'),
            'operation' => UtilityOperation::cases()[0],
            'label' => new class implements \Stringable {
                public function __toString(): string
                {
                    return 'shown';
                }
            },
            'object' => new \stdClass(),
            'stream' => $file,
            'infinite' => INF,
            'nested' => ['a' => ['b' => ['c' => ['d' => 1]]]],
            3 => 'numeric key',
            'pid' => 'caller pid',
        ]);
        fclose($file);

        $operation = str_replace('\\', '\\\\', UtilityOperation::class) . '::' . UtilityOperation::cases()[0]->name;
        self::assertSame([
            self::DATE . ' - SYMFONY ERROR: Report 7 failed for admin: false null 0.5 [1,"two"] '
            . '{"exception":"RuntimeException at OperatorLoggerTest.php:' . $error->getLine() . '",'
            . '"when":"2026-01-02T03:04:05+00:00","operation":"' . $operation . '","label":"shown",'
            . '"object":"[object stdClass]","stream":"[resource (stream)]","infinite":"INF",'
            . '"nested":{"a":{"b":{"c":"[array(1)]"}}},"3":"numeric key","pid":"caller pid"}',
        ], $this->lines());
        self::assertStringNotContainsString('hunter2', $this->lines()[0]);
    }

    public function testSecretsAreRedactedFromPlaceholdersAndContext(): void
    {
        $this->logger()->warning('Login for {user} with {password}', [
            'user' => 'admin',
            'password' => 'hunter2',
            'api_key' => 'k-1',
            'X-Auth-Token' => 't-1',
            'sessionId' => 's-1',
            'PHPSESSID' => 's-2',
            'Cookie' => 'c-1',
            'authorization' => 'Basic abc',
            'client_secret' => 'cs-1',
            'credentials' => ['user' => 'u', 'pass' => 'p-1'],
            'request' => ['headers' => ['private-key' => 'pk-1', 'host' => 'example.test'], 'pwd' => 'p-2', 'sid' => 's-3'],
            'parameter' => new \SensitiveParameterValue('sp-1'),
            'pw' => 'p-3',
            'params' => ['p-4'],
            '_csrf_token' => 'c-2',
            'dsn' => 'mysql://u:p-5@db',
            'otp' => '123456',
            'assessment' => 'kept',
        ]);

        $line = $this->lines()[0];
        foreach (['hunter2', 'k-1', 't-1', 's-1', 's-2', 's-3', 'c-1', 'abc', 'cs-1', 'p-1', 'p-2', 'p-3', 'p-4', 'p-5', 'c-2', '123456', 'pk-1', 'sp-1'] as $secret) {
            self::assertStringNotContainsString($secret, $line);
        }
        self::assertSame(self::DATE . ' - SYMFONY WARNING: Login for admin with [redacted] {"api_key":"[redacted]","X-Auth-Token":"[redacted]",'
            . '"sessionId":"[redacted]","PHPSESSID":"[redacted]","Cookie":"[redacted]","authorization":"[redacted]",'
            . '"client_secret":"[redacted]","credentials":"[redacted]",'
            . '"request":{"headers":{"private-key":"[redacted]","host":"example.test"},"pwd":"[redacted]","sid":"[redacted]"},'
            . '"parameter":"[redacted]","pw":"[redacted]","params":"[redacted]","_csrf_token":"[redacted]","dsn":"[redacted]","otp":"[redacted]","assessment":"kept","pid":' . getmypid() . '}', $line);
    }

    public function testAThrowingStringableNeverFailsTheCaller(): void
    {
        $broken = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('cannot render');
            }
        };
        $this->logger()->error($broken, ['value' => $broken]);

        self::assertSame([self::DATE . ' - SYMFONY ERROR: [unprintable Stringable@anonymous] {"value":"[unprintable Stringable@anonymous]","pid":' . getmypid() . '}'], $this->lines());
    }

    public function testExceptionMessagesAreWithheldFromTheMessageAndEveryStringValue(): void
    {
        $inner = new \RuntimeException('SQLSTATE: Access denied for user k@db using password p-inner');
        $error = new \LogicException('connect mysql://u:p-outer@db failed', 0, $inner);
        $short = new \RuntimeException('x');
        $label = new class implements \Stringable {
            public function __toString(): string
            {
                return 'wrapped: connect mysql://u:p-outer@db failed';
            }
        };
        $this->logger()->error('Uncaught PHP Exception LogicException: x "connect mysql://u:p-outer@db failed" ({reason})', [
            'exception' => $error,
            'short' => $short,
            'reason' => 'SQLSTATE: Access denied for user k@db using password p-inner',
            'nested' => ['detail' => ['text' => 'connect mysql://u:p-outer@db failed']],
            'label' => $label,
        ]);

        $line = $this->lines()[0];
        self::assertStringNotContainsString('p-outer', $line);
        self::assertStringNotContainsString('p-inner', $line);
        self::assertSame(self::DATE . ' - SYMFONY ERROR: Uncaught PHP Exception LogicException: x "[exception message withheld]" ([exception message withheld]) '
            . '{"exception":"LogicException at OperatorLoggerTest.php:' . $error->getLine() . '",'
            . '"short":"RuntimeException at OperatorLoggerTest.php:' . $short->getLine() . '",'
            . '"nested":{"detail":{"text":"[exception message withheld]"}},"label":"wrapped: [exception message withheld]","pid":' . getmypid() . '}', $line);
    }

    /** Symfony's own FlattenException spelling is the oracle, so a change in either is caught. */
    #[DataProvider('anonymousNames')]
    public function testAnonymousClassNamesInAMessageCannotDefeatWithholding(string $name, string $shortened): void
    {
        $error = new class ('Cannot autowire ' . $name . ' with password=p-anonymous') extends \RuntimeException {};
        $flattened = \Symfony\Component\ErrorHandler\Exception\FlattenException::createFromThrowable($error)->getMessage();
        self::assertSame('Cannot autowire ' . $shortened . ' with password=p-anonymous', $flattened);
        $this->logger()->critical('Uncaught PHP Exception: "' . $flattened . '"', ['exception' => $error]);

        $line = $this->lines()[0];
        self::assertStringNotContainsString('p-anonymous', $line);
        self::assertSame(self::DATE . ' - SYMFONY ERROR: Uncaught PHP Exception: "[exception message withheld]" '
            . '{"exception":"RuntimeException@anonymous at OperatorLoggerTest.php:' . $error->getLine() . '","pid":' . getmypid() . '}', $line);
    }

    /** @return iterable<string, array{string, string}> */
    public static function anonymousNames(): iterable
    {
        yield 'plain class' => [(new class {})::class, 'class@anonymous'];
        yield 'subclass' => [(new class extends \ArrayObject {})::class, 'ArrayObject@anonymous'];
        yield 'interface' => [(new class implements \Countable {
            public function count(): int
            {
                return 0;
            }
        })::class, 'Countable@anonymous'];
        // Text shaped like an anonymous class that is not loaded is left as written.
        $unloaded = "Missing@anonymous\0/tmp/missing.php:1\$0";
        yield 'not a loaded class' => [$unloaded, $unloaded];
    }

    public function testAFailedRequestLogsTheExceptionLocationButNotItsMessage(): void
    {
        $this->set('path_cactilog', $this->root . '/log/kernel.log');
        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            $container = $kernel->getContainer()->get('test.service_container');
            $container->set('doctrine.dbal.local_connection', $this->db);
            $line = __LINE__ + 2;
            $container->get('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): never {
                throw new \RuntimeException('Cannot reach https://collector.example/api?token=t-request-secret', 0, new \RuntimeException('password p-request-secret rejected'));
            }, 4096);
            try {
                $kernel->handle(Request::create('/about'));
            } catch (\RuntimeException) {
                // The test environment's error controller rethrows; the record is written first.
            }

            $written = (string) file_get_contents($this->root . '/log/kernel.log');
            self::assertStringNotContainsString('request-secret', $written);
            self::assertStringContainsString(' - SYMFONY ERROR: Uncaught PHP Exception RuntimeException: "[exception message withheld]" at OperatorLoggerTest.php line ' . $line, $written);
            self::assertStringContainsString('"exception":"RuntimeException at OperatorLoggerTest.php:' . $line . '"', $written);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testAFailedCommandLogsItsNameButNotItsArgumentsOrMessage(): void
    {
        $this->set('path_cactilog', $this->root . '/log/kernel.log');
        $this->set('log_verbosity', '5');
        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            $kernel->getContainer()->get('test.service_container')->set('doctrine.dbal.local_connection', $this->db);
            $application = new Application($kernel);
            $application->setAutoExit(false);
            $command = new class ('kadupul:test-failing-login') extends Command {
                public int $line = 0;

                protected function configure(): void
                {
                    $this->addOption('password', null, InputOption::VALUE_REQUIRED);
                }

                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    $this->line = __LINE__ + 1;
                    throw new \RuntimeException('Login refused for password ' . (string) $input->getOption('password'));
                }
            };
            $application->addCommand($command);
            $exit = $application->run(new ArrayInput(['command' => 'kadupul:test-failing-login', '--password' => 'p-console-secret']), new BufferedOutput());

            self::assertSame(1, $exit);
            $written = (string) file_get_contents($this->root . '/log/kernel.log');
            self::assertStringNotContainsString('p-console-secret', $written);
            self::assertStringContainsString(' - SYMFONY ERROR: Error thrown while running command "kadupul:test-failing-login". {"exception":"RuntimeException at OperatorLoggerTest.php:' . $command->line . '"', $written);
            self::assertStringContainsString(' - SYMFONY DEBUG: Command "kadupul:test-failing-login" exited with code 1.', $written);
            // It replaces Symfony's listener, at the same late priority.
            self::assertSame([ConsoleEvents::ERROR => ['onConsoleError', -128], ConsoleEvents::TERMINATE => ['onConsoleTerminate', -128]], ConsoleErrorLog::getSubscribedEvents());
            $dispatcher = $kernel->getContainer()->get('event_dispatcher');
            foreach ([ConsoleEvents::ERROR, ConsoleEvents::TERMINATE] as $event) {
                $classes = array_map(
                    static fn(mixed $listener): string => \is_array($listener) && \is_object($listener[0]) ? $listener[0]::class : get_debug_type($listener),
                    $dispatcher->getListeners($event),
                );
                self::assertNotContains(\Symfony\Component\Console\EventListener\ErrorListener::class, $classes, $event);
                self::assertSame([ConsoleErrorLog::class], array_values(array_filter($classes, static fn(string $class): bool => $class === ConsoleErrorLog::class)), $event);
            }
        } finally {
            $kernel->shutdown();
        }
    }

    public function testASuccessfulCommandLogsNoExitLine(): void
    {
        $this->set('path_cactilog', $this->root . '/log/kernel.log');
        $this->set('log_verbosity', '5');
        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            $kernel->getContainer()->get('test.service_container')->set('doctrine.dbal.local_connection', $this->db);
            $application = new Application($kernel);
            $application->setAutoExit(false);
            $application->addCommand(new class ('kadupul:test-succeeding') extends Command {
                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    return Command::SUCCESS;
                }
            });
            self::assertSame(0, $application->run(new ArrayInput(['command' => 'kadupul:test-succeeding']), new BufferedOutput()));
            $file = $this->root . '/log/kernel.log';
            self::assertStringNotContainsString('kadupul:test-succeeding', is_file($file) ? (string) file_get_contents($file) : '');
        } finally {
            $kernel->shutdown();
        }
    }

    public function testControlCharactersInContextCannotForgeALine(): void
    {
        $this->logger()->error('{value}', ['value' => "x\n03/04/2026 05:06:07 - SYSTEM forged"]);

        self::assertSame([self::DATE . ' - SYMFONY ERROR: x 03/04/2026 05:06:07 - SYSTEM forged ' . self::pid()], $this->lines());
    }

    public function testAnUnwritableLogFileSendsWarningsAndErrorsToTheErrorLog(): void
    {
        $this->set('log_verbosity', '5');
        $this->set('path_cactilog', $this->root . '/missing/cacti.log');
        $logger = $this->logger();
        $logger->error('Report request failed.');
        $logger->warning('Second {line}', ['line' => "with\nnewline"]);
        $logger->debug('Not kept');

        self::assertSame([], $this->lines());
        $kept = $this->errorLog();
        self::assertStringContainsString('SYMFONY ERROR: Report request failed. ' . self::pid() . PHP_EOL, $kept);
        self::assertStringContainsString('SYMFONY WARNING: Second with newline ' . self::pid() . PHP_EOL, $kept);
        self::assertStringNotContainsString('Not kept', $kept);
    }

    public function testAnUnreadableSettingsDatabaseNeverFailsTheCaller(): void
    {
        $logger = $this->logger(static fn(): Connection => throw new \RuntimeException('connection refused'));
        $logger->critical('Uncaught PHP Exception');
        $logger->info('Matched route');

        self::assertSame([], $this->lines());
        self::assertStringContainsString('SYMFONY ERROR: Uncaught PHP Exception ' . self::pid(), $this->errorLog());
        self::assertStringNotContainsString('Matched route', $this->errorLog());
    }

    public function testAMissingSettingsTableIsAFailedWrite(): void
    {
        $this->db->executeStatement('DROP TABLE settings');
        $this->logger()->error('Installer step failed.');

        self::assertSame([], $this->lines());
        self::assertStringContainsString('SYMFONY ERROR: Installer step failed.', $this->errorLog());
    }

    public function testARecordRaisedWhileWritingDoesNotRecurse(): void
    {
        $logger = null;
        $calls = 0;
        $settings = function () use (&$logger, &$calls): Connection {
            $calls++;
            $logger->warning('Nested warning');
            $logger->debug('Nested query');

            return $this->db;
        };
        $logger = $this->logger($settings);
        $logger->error('Outer');

        self::assertSame(1, $calls, 'the nested records did not reach the settings database');
        self::assertSame([self::DATE . ' - SYMFONY ERROR: Outer ' . self::pid()], $this->lines());
        self::assertStringContainsString('SYMFONY WARNING: Nested warning', $this->errorLog());
        self::assertStringNotContainsString('Nested query', $this->errorLog());
    }

    public function testVerbosityIsReadOnceUntilReset(): void
    {
        $logger = $this->logger();
        $logger->info('first');
        $this->set('log_verbosity', '4');
        $logger->info('second');
        self::assertSame([], $this->lines(), 'the setting is read once per request');

        $logger->reset();
        $logger->info('third');
        self::assertSame([self::DATE . ' - SYMFONY INFO: third ' . self::pid()], $this->lines());
    }

    public function testAnUnknownLevelIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->logger()->log('verbose', 'x');
    }

    public function testTheContainerGivesEveryServiceTheOperatorLogger(): void
    {
        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            $container = $kernel->getContainer()->get('test.service_container');
            $logger = $container->get(LoggerInterface::class);
            self::assertInstanceOf(OperatorLogger::class, $logger);
            self::assertSame($logger, $container->get('logger'));
            $consumer = new \ReflectionProperty(ReportUnavailable::class, 'logger');
            self::assertSame($logger, $consumer->getValue($container->get(ReportUnavailable::class)));

            // The logger reads its settings from the local connection, the one cacti_log() reads.
            $this->set('path_cactilog', $this->root . '/log/kernel.log');
            $container->set('doctrine.dbal.local_connection', $this->db);
            $logger->error('Wired {via}', ['via' => 'container']);
            $written = (string) file_get_contents($this->root . '/log/kernel.log');
            self::assertMatchesRegularExpression('/^\S+ \S+ - SYMFONY ERROR: Wired container \{"pid":\d+\}\n$/', $written);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testAMissingRouteIsLoggedAsANoticeNotAnError(): void
    {
        $this->set('path_cactilog', $this->root . '/log/kernel.log');
        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            $kernel->getContainer()->get('test.service_container')->set('doctrine.dbal.local_connection', $this->db);
            $kernel->handle(Request::create('/kadupul-no-such-route-' . bin2hex(random_bytes(4))));
            self::assertFileDoesNotExist($this->root . '/log/kernel.log', 'a client error stays out of cacti.log at Low');

            $this->set('log_verbosity', '3');
            $kernel->getContainer()->get('test.service_container')->get('logger')->reset();
            $kernel->handle(Request::create('/kadupul-no-such-route'));
            $written = (string) file_get_contents($this->root . '/log/kernel.log');
            self::assertStringContainsString(' - SYMFONY NOTICE: Uncaught PHP Exception Symfony\Component\HttpKernel\Exception\NotFoundHttpException: "[exception message withheld]" at RouterListener.php line ', $written);
            self::assertStringNotContainsString('kadupul-no-such-route', $written);
            self::assertStringNotContainsString('ERROR', $written);
        } finally {
            $kernel->shutdown();
        }
    }
}
