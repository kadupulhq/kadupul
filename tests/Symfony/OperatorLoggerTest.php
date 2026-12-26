<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\OperatorLogger;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Kernel;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Platform\Infrastructure\Logging\ConsoleErrorLog;
use Kadupul\Platform\Infrastructure\Logging\OperatorLogger;
use Kadupul\Reporting\Infrastructure\Symfony\ReportUnavailable;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Process\Process;

const DATE = '03/04/2026 05:06:07';

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/kadupul-logger-' . bin2hex(random_bytes(8));
    mkdir($this->root . '/log', 0700, true);
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->db->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
    $this->errorLog = $this->root . '/php-error.log';
    $this->previousErrorLog = ini_set('error_log', $this->errorLog);
});

afterEach(function (): void {
    ini_set('error_log', (string) $this->previousErrorLog);
    (new Filesystem())->remove($this->root);
});

function logger(?\Closure $settings = null): OperatorLogger
{
    return new OperatorLogger($settings ?? fn(): Connection => test()->db, operatorLog(...));
}

function operatorLog(): LegacyOperatorLog
{
    return new LegacyOperatorLog(test()->root, new Filesystem(), new MockClock('2026-03-04 05:06:07'), 'Linux', static function (): void {});
}

function set(string $name, string $value): void
{
    test()->db->executeStatement('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
}

/** @return list<string> */
function lines(): array
{
    $file = test()->root . '/log/cacti.log';

    return is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
}

function errorLog(): string
{
    return is_file(test()->errorLog) ? (string) file_get_contents(test()->errorLog) : '';
}

function pid(): string
{
    return '{"pid":' . getmypid() . '}';
}

test('levels map to markers and the verbosity setting', function (?string $verbosity, array $expected): void {
    if ($verbosity !== null) {
        set('log_verbosity', $verbosity);
    }
    $logger = logger();
    foreach ([LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR, LogLevel::WARNING, LogLevel::NOTICE, LogLevel::INFO, LogLevel::DEBUG] as $level) {
        $logger->log($level, $level);
    }

    expect(lines())->toBe(array_map(
        static fn(string $line): string => DATE . ' - SYMFONY ' . $line . ' ' . pid(),
        $expected,
    ))
        ->and(errorLog())->toBe('');
})->with('verbosity');

dataset('verbosity', function (): iterable {
    $always = ['ERROR: emergency', 'ERROR: alert', 'ERROR: critical', 'ERROR: error', 'WARNING: warning'];
    yield 'unset reads as Low' => [null, $always];
    yield 'None writes no file' => ['1', []];
    yield 'Low' => ['2', $always];
    yield 'Medium adds notices' => ['3', [...$always, 'NOTICE: notice']];
    yield 'High adds info' => ['4', [...$always, 'NOTICE: notice', 'INFO: info']];
    yield 'Debug adds debug' => ['5', [...$always, 'NOTICE: notice', 'INFO: info', 'DEBUG: debug']];
    // cacti_log()'s developer debug passes only Low and below and its own level.
    yield 'Developer debug' => ['6', $always];
});

test('the log viewer classifies each level', function (): void {
    set('log_verbosity', '5');
    $logger = logger();
    $logger->critical('Uncaught PHP Exception {class}', ['class' => 'RuntimeException']);
    $logger->warning('Directory authentication transport failure.', ['exception' => 'LdapException']);
    $logger->notice('Client error');
    $logger->info('Matched route');
    $logger->debug('Checking support');
    $lines = lines();
    expect($lines)->toHaveCount(5);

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

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(json_decode($process->getOutput(), true))->toBe([
            'stats' => [],
            'warnings' => [1],
            'errors' => [0],
            'debug' => [4],
            'non-stats' => [0, 1, 2, 3, 4],
            'all' => [0, 1, 2, 3, 4],
        ]);
});

test('context fills placeholders and the rest follows as json', function (): void {
    $file = fopen('php://memory', 'r');
    $error = new \RuntimeException('contains a password=hunter2');
    logger()->error('Report {id} failed for {user}: {flag} {none} {ratio} {list}', [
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
    expect(lines())->toBe([
        DATE . ' - SYMFONY ERROR: Report 7 failed for admin: false null 0.5 [1,"two"] '
        . '{"exception":"RuntimeException at OperatorLoggerTest.php:' . $error->getLine() . '",'
        . '"when":"2026-01-02T03:04:05+00:00","operation":"' . $operation . '","label":"shown",'
        . '"object":"[object stdClass]","stream":"[resource (stream)]","infinite":"INF",'
        . '"nested":{"a":{"b":{"c":"[array(1)]"}}},"3":"numeric key","pid":"caller pid"}',
    ])
        ->and(lines()[0])->not->toContain('hunter2');
});

test('secrets are redacted from placeholders and context', function (): void {
    logger()->warning('Login for {user} with {password}', [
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

    $line = lines()[0];
    foreach (['hunter2', 'k-1', 't-1', 's-1', 's-2', 's-3', 'c-1', 'abc', 'cs-1', 'p-1', 'p-2', 'p-3', 'p-4', 'p-5', 'c-2', '123456', 'pk-1', 'sp-1'] as $secret) {
        expect($line)->not->toContain($secret);
    }
    expect($line)->toBe(DATE . ' - SYMFONY WARNING: Login for admin with [redacted] {"api_key":"[redacted]","X-Auth-Token":"[redacted]",'
        . '"sessionId":"[redacted]","PHPSESSID":"[redacted]","Cookie":"[redacted]","authorization":"[redacted]",'
        . '"client_secret":"[redacted]","credentials":"[redacted]",'
        . '"request":{"headers":{"private-key":"[redacted]","host":"example.test"},"pwd":"[redacted]","sid":"[redacted]"},'
        . '"parameter":"[redacted]","pw":"[redacted]","params":"[redacted]","_csrf_token":"[redacted]","dsn":"[redacted]","otp":"[redacted]","assessment":"kept","pid":' . getmypid() . '}');
});

test('a throwing stringable never fails the caller', function (): void {
    $broken = new class implements \Stringable {
        public function __toString(): string
        {
            throw new \RuntimeException('cannot render');
        }
    };
    logger()->error($broken, ['value' => $broken]);

    expect(lines())->toBe([DATE . ' - SYMFONY ERROR: [unprintable Stringable@anonymous] {"value":"[unprintable Stringable@anonymous]","pid":' . getmypid() . '}']);
});

test('exception messages are withheld from the message and every string value', function (): void {
    $inner = new \RuntimeException('SQLSTATE: Access denied for user k@db using password p-inner');
    $error = new \LogicException('connect mysql://u:p-outer@db failed', 0, $inner);
    $short = new \RuntimeException('x');
    $label = new class implements \Stringable {
        public function __toString(): string
        {
            return 'wrapped: connect mysql://u:p-outer@db failed';
        }
    };
    logger()->error('Uncaught PHP Exception LogicException: x "connect mysql://u:p-outer@db failed" ({reason})', [
        'exception' => $error,
        'short' => $short,
        'reason' => 'SQLSTATE: Access denied for user k@db using password p-inner',
        'nested' => ['detail' => ['text' => 'connect mysql://u:p-outer@db failed']],
        'label' => $label,
    ]);

    $line = lines()[0];
    expect($line)->not->toContain('p-outer')
        ->not->toContain('p-inner')
        ->toBe(DATE . ' - SYMFONY ERROR: Uncaught PHP Exception LogicException: x "[exception message withheld]" ([exception message withheld]) '
        . '{"exception":"LogicException at OperatorLoggerTest.php:' . $error->getLine() . '",'
        . '"short":"RuntimeException at OperatorLoggerTest.php:' . $short->getLine() . '",'
        . '"nested":{"detail":{"text":"[exception message withheld]"}},"label":"wrapped: [exception message withheld]","pid":' . getmypid() . '}');
});

// Symfony's own FlattenException spelling is the oracle, so a change in either is caught.
test('anonymous class names in a message cannot defeat withholding', function (string $name, string $shortened): void {
    $error = new class ('Cannot autowire ' . $name . ' with password=p-anonymous') extends \RuntimeException {};
    $flattened = \Symfony\Component\ErrorHandler\Exception\FlattenException::createFromThrowable($error)->getMessage();
    expect($flattened)->toBe('Cannot autowire ' . $shortened . ' with password=p-anonymous');
    logger()->critical('Uncaught PHP Exception: "' . $flattened . '"', ['exception' => $error]);

    $line = lines()[0];
    expect($line)->not->toContain('p-anonymous')
        ->toBe(DATE . ' - SYMFONY ERROR: Uncaught PHP Exception: "[exception message withheld]" '
        . '{"exception":"RuntimeException@anonymous at OperatorLoggerTest.php:' . $error->getLine() . '","pid":' . getmypid() . '}');
})->with('anonymous names');

dataset('anonymous names', function (): iterable {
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
});

test('a failed request logs the exception location but not its message', function (): void {
    set('path_cactilog', $this->root . '/log/kernel.log');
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
        expect($written)->not->toContain('request-secret')
            ->toContain(' - SYMFONY ERROR: Uncaught PHP Exception RuntimeException: "[exception message withheld]" at OperatorLoggerTest.php line ' . $line)
            ->toContain('"exception":"RuntimeException at OperatorLoggerTest.php:' . $line . '"');
    } finally {
        $kernel->shutdown();
    }
});

test('a failed command logs its name but not its arguments or message', function (): void {
    set('path_cactilog', $this->root . '/log/kernel.log');
    set('log_verbosity', '5');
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

        expect($exit)->toBe(1);
        $written = (string) file_get_contents($this->root . '/log/kernel.log');
        expect($written)->not->toContain('p-console-secret')
            ->toContain(' - SYMFONY ERROR: Error thrown while running command "kadupul:test-failing-login". {"exception":"RuntimeException at OperatorLoggerTest.php:' . $command->line . '"')
            ->toContain(' - SYMFONY DEBUG: Command "kadupul:test-failing-login" exited with code 1.');
        // It replaces Symfony's listener, at the same late priority.
        expect(ConsoleErrorLog::getSubscribedEvents())->toBe([ConsoleEvents::ERROR => ['onConsoleError', -128], ConsoleEvents::TERMINATE => ['onConsoleTerminate', -128]]);
        $dispatcher = $kernel->getContainer()->get('event_dispatcher');
        foreach ([ConsoleEvents::ERROR, ConsoleEvents::TERMINATE] as $event) {
            $classes = array_map(
                static fn(mixed $listener): string => \is_array($listener) && \is_object($listener[0]) ? $listener[0]::class : get_debug_type($listener),
                $dispatcher->getListeners($event),
            );
            expect($classes)->not->toInclude(\Symfony\Component\Console\EventListener\ErrorListener::class, $event)
                ->and(array_values(array_filter($classes, static fn(string $class): bool => $class === ConsoleErrorLog::class)))->toBe([ConsoleErrorLog::class], $event);
        }
    } finally {
        $kernel->shutdown();
    }
});

test('a successful command logs no exit line', function (): void {
    set('path_cactilog', $this->root . '/log/kernel.log');
    set('log_verbosity', '5');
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
        expect($application->run(new ArrayInput(['command' => 'kadupul:test-succeeding']), new BufferedOutput()))->toBe(0);
        $file = $this->root . '/log/kernel.log';
        expect(is_file($file) ? (string) file_get_contents($file) : '')->not->toContain('kadupul:test-succeeding');
    } finally {
        $kernel->shutdown();
    }
});

test('control characters in context cannot forge a line', function (): void {
    logger()->error('{value}', ['value' => "x\n03/04/2026 05:06:07 - SYSTEM forged"]);

    expect(lines())->toBe([DATE . ' - SYMFONY ERROR: x 03/04/2026 05:06:07 - SYSTEM forged ' . pid()]);
});

test('an unwritable log file sends warnings and errors to the error log', function (): void {
    set('log_verbosity', '5');
    set('path_cactilog', $this->root . '/missing/cacti.log');
    $logger = logger();
    $logger->error('Report request failed.');
    $logger->warning('Second {line}', ['line' => "with\nnewline"]);
    $logger->debug('Not kept');

    expect(lines())->toBe([]);
    $kept = errorLog();
    expect($kept)->toContain('SYMFONY ERROR: Report request failed. ' . pid() . PHP_EOL)
        ->toContain('SYMFONY WARNING: Second with newline ' . pid() . PHP_EOL)
        ->not->toContain('Not kept');
});

test('an unreadable settings database never fails the caller', function (): void {
    $logger = logger(static fn(): Connection => throw new \RuntimeException('connection refused'));
    $logger->critical('Uncaught PHP Exception');
    $logger->info('Matched route');

    expect(lines())->toBe([])
        ->and(errorLog())->toContain('SYMFONY ERROR: Uncaught PHP Exception ' . pid())
        ->and(errorLog())->not->toContain('Matched route');
});

test('a missing settings table is a failed write', function (): void {
    $this->db->executeStatement('DROP TABLE settings');
    logger()->error('Installer step failed.');

    expect(lines())->toBe([])
        ->and(errorLog())->toContain('SYMFONY ERROR: Installer step failed.');
});

test('a record raised while writing does not recurse', function (): void {
    $logger = null;
    $calls = 0;
    $settings = function () use (&$logger, &$calls): Connection {
        $calls++;
        $logger->warning('Nested warning');
        $logger->debug('Nested query');

        return $this->db;
    };
    $logger = logger($settings);
    $logger->error('Outer');

    expect($calls)->toBe(1, 'the nested records did not reach the settings database')
        ->and(lines())->toBe([DATE . ' - SYMFONY ERROR: Outer ' . pid()])
        ->and(errorLog())->toContain('SYMFONY WARNING: Nested warning')
        ->and(errorLog())->not->toContain('Nested query');
});

test('verbosity is read once until reset', function (): void {
    $logger = logger();
    $logger->info('first');
    set('log_verbosity', '4');
    $logger->info('second');
    expect(lines())->toBe([], 'the setting is read once per request');

    $logger->reset();
    $logger->info('third');
    expect(lines())->toBe([DATE . ' - SYMFONY INFO: third ' . pid()]);
});

test('an unknown level is rejected', function (): void {
    $this->expectException(InvalidArgumentException::class);
    logger()->log('verbose', 'x');
});

test('the container gives every service the operator logger', function (): void {
    $kernel = new Kernel('test', true);
    $kernel->boot();
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $logger = $container->get(LoggerInterface::class);
        expect($logger)->toBeInstanceOf(OperatorLogger::class)
            ->and($container->get('logger'))->toBe($logger);
        $consumer = new \ReflectionProperty(ReportUnavailable::class, 'logger');
        expect($consumer->getValue($container->get(ReportUnavailable::class)))->toBe($logger);

        // The logger reads its settings from the local connection, the one cacti_log() reads.
        set('path_cactilog', $this->root . '/log/kernel.log');
        $container->set('doctrine.dbal.local_connection', $this->db);
        $logger->error('Wired {via}', ['via' => 'container']);
        $written = (string) file_get_contents($this->root . '/log/kernel.log');
        expect($written)->toMatch('/^\S+ \S+ - SYMFONY ERROR: Wired container \{"pid":\d+\}\n$/');
    } finally {
        $kernel->shutdown();
    }
});

test('a missing route is logged as a notice not an error', function (): void {
    set('path_cactilog', $this->root . '/log/kernel.log');
    $kernel = new Kernel('test', true);
    $kernel->boot();
    try {
        $kernel->getContainer()->get('test.service_container')->set('doctrine.dbal.local_connection', $this->db);
        $kernel->handle(Request::create('/kadupul-no-such-route-' . bin2hex(random_bytes(4))));
        expect($this->root . '/log/kernel.log')->not->toBeFile('a client error stays out of cacti.log at Low');

        set('log_verbosity', '3');
        $kernel->getContainer()->get('test.service_container')->get('logger')->reset();
        $kernel->handle(Request::create('/kadupul-no-such-route'));
        $written = (string) file_get_contents($this->root . '/log/kernel.log');
        expect($written)->toContain(' - SYMFONY NOTICE: Uncaught PHP Exception Symfony\Component\HttpKernel\Exception\NotFoundHttpException: "[exception message withheld]" at RouterListener.php line ')
            ->not->toContain('kadupul-no-such-route')
            ->not->toContain('ERROR');
    } finally {
        $kernel->shutdown();
    }
});
