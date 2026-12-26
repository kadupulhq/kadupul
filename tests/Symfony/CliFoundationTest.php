<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CliFoundation;

use Kadupul\Platform\Application\Command\InstallationAccessDenied;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Infrastructure\Doctrine\MainDatabaseNotConfigured;
use Kadupul\Platform\Infrastructure\Symfony\Console\AnalyzeDatabaseLegacyArguments;
use Kadupul\Platform\Infrastructure\Symfony\Console\AuditDatabaseLegacyArguments;
use Kadupul\Platform\Infrastructure\Symfony\Console\CliPresentation;
use Kadupul\Platform\Infrastructure\Symfony\Console\CommandResult;
use Kadupul\Platform\Infrastructure\Symfony\Console\ConvertTablesLegacyArguments;
use Kadupul\Platform\Infrastructure\Symfony\Console\InvalidLegacyArgument;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyArguments;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyCli;
use Kadupul\Platform\Infrastructure\Symfony\Console\LegacyRequest;
use Kadupul\Platform\Infrastructure\Symfony\Console\OutputMode;
use Kadupul\Platform\Infrastructure\Symfony\Console\ResultRenderer;
use Kadupul\Platform\Infrastructure\Symfony\Console\WidenIdColumnsLegacyArguments;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

function map(): LegacyArguments
{
    return new class extends LegacyArguments {
        protected function flags(): array
        {
            return ['--local' => ['local', false], '-d' => ['debug', false], '--debug' => ['debug', false],
                '--name' => ['name', true], '--size' => ['size', true, '/^\d+$/D'],
                '--version' => [null, false], '-v' => [null, false], '--help' => [null, false]];
        }

        protected function special(string $flag): LegacyRequest
        {
            return str_contains($flag, 'v') ? LegacyRequest::Version : LegacyRequest::Help;
        }

        public function help(): array
        {
            return ['usage: x.php'];
        }

        public function invalid(string $argument): array
        {
            return ['ERROR: Invalid Parameter ' . $argument, ''];
        }
    };
}

test('declared flags translate', function (): void {
    expect(map()->translate(['--local', '-d', '--name=a=b']))->toBe([['--local' => true, '--debug' => true, '--name' => 'a=b'], null]);
});

test('special modes stop translation', function (): void {
    expect(map()->translate(['-v', '--local']))->toBe([[], LegacyRequest::Version]);
});

test('undeclared flag is rejected with its spelling', function (): void {
    expect(fn() => map()->translate(['--local', '--bogus=1']))->toThrow(function (InvalidLegacyArgument $error): void {
        expect($error->argument)->toBe('--bogus=1');
    }, message: 'Expected rejection');
});

test('flag that needs a value rejects a bare flag', function (): void {
    $this->expectException(InvalidLegacyArgument::class);
    map()->translate(['--name']);
});

test('a value pattern rejects a value outside it', function (): void {
    expect(map()->translate(['--size=12']))->toBe([['--size' => '12'], null]);
    expect(fn() => map()->translate(['--size=1e3']))->toThrow(function (InvalidLegacyArgument $error): void {
        expect($error->argument)->toBe('--size=1e3');
    }, message: 'Expected rejection');
});

test('legacy output can end without a newline', function (): void {
    $out = new BufferedOutput();
    expect((new ResultRenderer())->render(new CommandResult([], ['NOTE: x', 'no newline'], 0, false), OutputMode::Legacy, $out))->toBe(0)
        ->and($out->fetch())->toBe("NOTE: x\nno newline");
});

test('legacy request prints the version line and help adds the rest', function (): void {
    $renderer = new ResultRenderer();
    foreach ([[LegacyRequest::Version, "V 1\n"], [LegacyRequest::Help, "V 1\nusage: x.php\n"]] as [$request, $expected]) {
        $out = new BufferedOutput();
        expect($renderer->legacyRequest($request, 'V 1', map(), $out))->toBe(0)
            ->and($out->fetch())->toBe($expected);
    }
});

test('failures name only a missing main database', function (): void {
    $renderer = new ResultRenderer();
    $out = new BufferedOutput();
    $io = new SymfonyStyle(new ArrayInput([]), $out);
    expect($renderer->failed($io, $out, OutputMode::Json, new MainDatabaseNotConfigured(), 'X failed'))->toBe(1)
        ->and(json_decode($out->fetch(), true))->toBe(['status' => 'failed', 'error' => 'Main database is not configured']);
    // The type names the problem, not the text, so a look-alike stays generic.
    expect($renderer->failed($io, $out, OutputMode::Json, new \RuntimeException('Main database is not configured.'), 'X failed'))->toBe(1)
        ->and(json_decode($out->fetch(), true))->toBe(['status' => 'failed', 'error' => 'X failed'])
        ->and($renderer->failed($io, $out, OutputMode::Legacy, new \RuntimeException("SQLSTATE[28000] 'cacti'@'db'"), 'X failed'))->toBe(1)
        ->and($out->fetch())->toBe("ERROR: X failed\n")
        ->and($renderer->emptyOperator($io, $out, OutputMode::Legacy))->toBe(2)
        ->and($out->fetch())->toBe("ERROR: Invalid Parameter --as=\n")
        ->and($renderer->denied($io, $out, OutputMode::Json))->toBe(1)
        ->and(json_decode($out->fetch(), true))->toBe(['status' => 'denied']);
});

test('refused renders a denial as one and hides every other message', function (): void {
    $renderer = new ResultRenderer();
    $out = new BufferedOutput();
    $io = new SymfonyStyle(new ArrayInput([]), $out);
    expect($renderer->refused($io, $out, OutputMode::Legacy, new InstallationAccessDenied(7, DatabaseTarget::Local), 'X failed'))->toBe(1)
        ->and($out->fetch())->toBe("ERROR: Unknown or unauthorized operator\n")
        ->and($renderer->refused($io, $out, OutputMode::Json, new MainDatabaseNotConfigured(), 'X failed'))->toBe(1)
        ->and(json_decode($out->fetch(), true))->toBe(['status' => 'failed', 'error' => 'Main database is not configured'])
        ->and($renderer->refused($io, $out, OutputMode::Legacy, new \RuntimeException("SQLSTATE[28000] 'cacti'@'db'"), 'X failed'))->toBe(1)
        ->and($out->fetch())->toBe("ERROR: X failed\n");
});

test('written puts the shared keys first and fails on any failure', function (): void {
    $renderer = new ResultRenderer();
    $out = new BufferedOutput();
    expect($renderer->written($out, false, true, 0, ['tables' => []]))->toBe(0)
        ->and($out->fetch())->toBe('{"status":"ok","database":"local","dry_run":true,"tables":[]}' . "\n")
        ->and($renderer->written($out, true, false, 2, ['adjusted' => 3, 'tables' => ['a/b']]))->toBe(1)
        ->and($out->fetch())->toBe('{"status":"partial","database":"main","dry_run":false,"adjusted":3,"tables":["a/b"]}' . "\n");
});

test('render modes', function (): void {
    $result = new CommandResult(['status' => 'failed', 'path' => 'a/b'], ['NOTE: x', 'ERROR: <y>'], 1);
    $renderer = new ResultRenderer();
    // Legacy lines are raw: a tag-like fragment must not be read as markup.
    foreach ([[OutputMode::Json, "{\"status\":\"failed\",\"path\":\"a/b\"}\n"], [OutputMode::Legacy, "NOTE: x\nERROR: <y>\n"]] as [$mode, $expected]) {
        $out = new BufferedOutput();
        expect($renderer->render($result, $mode, $out))->toBe(1)
            ->and($out->fetch())->toBe($expected);
    }
});

test('renderer refuses human output', function (): void {
    $this->expectException(\LogicException::class);
    (new ResultRenderer())->render(new CommandResult([], []), OutputMode::Human, new BufferedOutput());
});

test('presentation defaults to human and switches only through for legacy', function (): void {
    $presentation = new CliPresentation();
    expect($presentation->mode)->toBe(OutputMode::Human);
    $presentation->forLegacy(LegacyRequest::Version);
    expect([$presentation->mode, $presentation->legacy])->toBe([OutputMode::Legacy, LegacyRequest::Version]);
});

test('presentation properties cannot be written from outside', function (): void {
    $this->expectException(\Error::class);
    $presentation = new CliPresentation();
    $presentation->mode = OutputMode::Json;
});

test('command run through legacy cli sees the presentation it set', function (): void {
    // Kadupul\Tests\Fixtures\PresentationProbeCommand is registered only under
    // when@test in services.yaml, so the shim's own kernel needs the test
    // environment to find it. This goes through LegacyCli::run() itself, not
    // a copy of its steps, so it fails if run() ever stops sharing its
    // container between the CliPresentation write and the command it runs.
    putenv('KADUPUL_CLI_QUIET_DEPRECATION=1');
    putenv('APP_ENV=test');
    try {
        $map = get_class(map());
        $output = new BufferedOutput();
        $exit = LegacyCli::run('kadupul:test:presentation', $map, ['x.php'], $output);
        expect($exit)->toBe(0)
            ->and($output->fetch())->toContain('Legacy:Run');
    } finally {
        putenv('APP_ENV');
        putenv('KADUPUL_CLI_QUIET_DEPRECATION');
    }
});

test('legacy cli rejects undeclared flag with help and exit one', function (): void {
    putenv('KADUPUL_CLI_QUIET_DEPRECATION=1');
    $map = get_class(map());
    $output = new BufferedOutput();
    $exit = LegacyCli::run('kadupul:none', $map, ['x.php', '--bogus'], $output);
    putenv('KADUPUL_CLI_QUIET_DEPRECATION');
    expect($exit)->toBe(1);
    $text = $output->fetch();
    expect($text)->toContain('ERROR: Invalid Parameter --bogus')
        ->toContain('usage: x.php');
});

test('legacy cli applies the cli check limits before parsing arguments', function (): void {
    \Kadupul\Tests\isolated(function (): void {
        // The rejected flag returns before the kernel boots, so the limits
        // must already be in place by then, as cli_check.php had them.
        $memory = (string) ini_get('memory_limit');
        $time = (string) ini_get('max_execution_time');
        putenv('KADUPUL_CLI_QUIET_DEPRECATION=1');
        try {
            ini_set('memory_limit', '512M');
            ini_set('max_execution_time', '600');
            LegacyCli::run('kadupul:none', get_class(map()), ['x.php', '--bogus'], new BufferedOutput());
            expect(ini_get('memory_limit'))->toBe('-1');
            // cli_check.php only raised a limit below -1 that was also at least
            // 0, which no value is, so an existing time limit is left alone.
            expect(ini_get('max_execution_time'))->toBe('600');
        } finally {
            putenv('KADUPUL_CLI_QUIET_DEPRECATION');
            ini_set('max_execution_time', $time);
            ini_set('memory_limit', $memory);
        }
    });
});

// Every shim's map, with the command it runs.
dataset('shims', function (): iterable {
    yield 'analyze_database.php' => [AnalyzeDatabaseLegacyArguments::class, 'kadupul:database:analyze'];
    // convert_tables.php had its own --force, so only the audit refuses it.
    yield 'audit_database.php' => [AuditDatabaseLegacyArguments::class, 'kadupul:database:audit', ['--force']];
    yield 'convert_tables.php' => [ConvertTablesLegacyArguments::class, 'kadupul:database:convert-tables'];
    yield 'fix_mediumint.php' => [WidenIdColumnsLegacyArguments::class, 'kadupul:database:widen-id-columns'];
});

test('every shim takes the shared flags', function (string $map, string $command, array $consoleOnly = []): void {
    $arguments = new $map();
    foreach (['--version', '-V', '-v'] as $flag) {
        expect($arguments->translate([$flag])[1])->toBe(LegacyRequest::Version, $flag);
    }
    foreach (['--help', '-H', '-h'] as $flag) {
        expect($arguments->translate([$flag])[1])->toBe(LegacyRequest::Help, $flag);
    }
    expect($arguments->translate(['--as=ops']))->toBe([['--as' => 'ops'], null]);
    expect(fn() => $arguments->translate(['--as=']))->toThrow(function (InvalidLegacyArgument $error): void {
        expect($error->argument)->toBe('--as=');
    }, message: 'An empty --as was accepted.');
    // No original script took these; bin/console alone offers them, so the
    // shim refuses them before the kernel boots. The note names the command.
    putenv('KADUPUL_CLI_QUIET_DEPRECATION');
    foreach (['--dry-run', '--json', ...$consoleOnly] as $flag) {
        $output = new BufferedOutput();
        expect(LegacyCli::run($command, $map, ['x.php', $flag], $output))->toBe(1, $flag)
            ->and($output->fetch())->toStartWith('NOTE: x.php is deprecated; use bin/console ' . $command . ".\nERROR: Invalid Parameter " . $flag . "\n");
    }
})->with('shims');

test('usage is the help printed as a failure', function (): void {
    $output = new BufferedOutput();

    $exit = (new ResultRenderer())->legacyRequest(LegacyRequest::Usage, 'Version line', new ConvertTablesLegacyArguments(), $output);

    // audit_database.php with no arguments printed its help and exited 1.
    expect($exit)->toBe(1)
        ->and($output->fetch())->toStartWith("Version line\n\nusage: convert_tables.php");
});

/**
 * A map whose translate() is the unchecked loop, with the given hooks.
 *
 * @param list<string> $skipped
 */
function uncheckedMap(?\Closure $value = null, ?\Closure $stopsAfter = null, array $skipped = []): LegacyArguments
{
    return new class ($value, $stopsAfter, $skipped) extends LegacyArguments {
        /** @param list<string> $skipped */
        public function __construct(private ?\Closure $value, private ?\Closure $stopsAfter, private array $skipped) {}

        protected function flags(): array
        {
            return ['-d' => [null, false], '--debug' => ['debug', false], '--id' => ['id', true], '--name' => ['name', true], ...self::versionAndHelp()];
        }

        public function translate(array $argv): array
        {
            return $this->translateUnchecked($argv, $this->value, $this->stopsAfter, $this->skipped);
        }

        public function help(): array
        {
            return ['usage: x.php'];
        }
    };
}

test('the unchecked loop keeps empty values and splits only after the first character', function (): void {
    $map = uncheckedMap();
    expect($map->translate(['--id', '--name=a=b', '--debug=ignored']))->toBe([['--id' => '', '--name' => 'a=b', '--debug' => true], null])
        ->and($map->translate(['--id=']))->toBe([['--id' => ''], null])
        ->and($map->translate(['--id=1', '-h', '--bogus']))->toBe([[], LegacyRequest::Help])
        ->and($map->translate(['-V']))->toBe([[], LegacyRequest::Version]);
    // strpos() > 0: a leading "=" is part of the flag, so it is unknown.
    expect(fn() => $map->translate(['--id=1', '=2']))->toThrow(function (InvalidLegacyArgument $error): void {
        expect($error->argument)->toBe('=2');
    }, message: 'Expected rejection');
});

test('the unchecked loop skips reads past and stops where the script exited', function (): void {
    $seen = [];
    $map = uncheckedMap(
        static function (string $flag, bool $takesValue, string $value, string $argument) use (&$seen): string|true {
            $seen[] = [$flag, $takesValue, $value, $argument];
            if ($value === 'bad') {
                throw new InvalidLegacyArgument($argument);
            }

            return $takesValue ? strtoupper($value) : true;
        },
        static fn(string $flag, bool $takesValue, string $value): bool => $flag === '--id' && !is_numeric($value),
        ['-d'],
    );
    // -d maps to a special mode but is read past; nothing after the first bad id counts.
    expect($map->translate(['-d', '--name=x', '--id=y', '--bogus', '-h']))->toBe([['--name' => 'X', '--id' => 'Y'], null])
        ->and($seen)->toBe([['--name', true, 'x', '--name=x'], ['--id', true, 'y', '--id=y']]);
    expect(fn() => $map->translate(['--name=bad']))->toThrow(function (InvalidLegacyArgument $error): void {
        expect($error->argument)->toBe('--name=bad');
    }, message: 'Expected rejection');
});

test('an invalid selection goes to stderr only in legacy mode', function (): void {
    $renderer = new ResultRenderer();
    $out = new BufferedOutput();
    $io = new SymfonyStyle(new ArrayInput([]), $out);
    expect($renderer->invalidSelection($io, $out, OutputMode::Legacy, 'Pick a device.'))->toBe(1)
        ->and($out->fetch())->toBe("ERROR: Pick a device.\n")
        ->and($renderer->invalidSelection($io, $out, OutputMode::Json, 'Pick a device.'))->toBe(2)
        ->and(json_decode($out->fetch(), true))->toBe(['status' => 'invalid', 'error' => 'Pick a device.']);
    $console = new class extends BufferedOutput implements ConsoleOutputInterface {
        public BufferedOutput $errors;

        public function __construct()
        {
            parent::__construct();
            $this->errors = new BufferedOutput();
        }

        public function getErrorOutput(): OutputInterface
        {
            return $this->errors;
        }

        public function setErrorOutput(OutputInterface $error): void
        {
            throw new \LogicException('Not used.');
        }

        public function section(): ConsoleSectionOutput
        {
            throw new \LogicException('Not used.');
        }
    };
    expect($renderer->invalidSelection(new SymfonyStyle(new ArrayInput([]), $console), $console, OutputMode::Legacy, 'Pick a device.'))->toBe(1)
        ->and($console->fetch())->toBe('')
        ->and($console->errors->fetch())->toBe("ERROR: Pick a device.\n");
});
