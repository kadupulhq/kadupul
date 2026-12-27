<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use SebastianBergmann\Environment\Runtime;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/NativeCoverageComposition.php';

trait NativeCoverageCompositionFixture
{
    /** @var array<string,array<string,mixed>> */
    private static array $parts = [];

    /** @var array<string,string> */
    private static array $originalClovers = [];

    /** @return array<string,array<string,mixed>> */
    private static function parts(): array
    {
        if (self::$parts !== []) return self::$parts;
        $root = dirname(__DIR__, 2);
        foreach (['legacy' => 'tests', 'application' => 'application'] as $part => $stack) {
            $output = tempnam(sys_get_temp_dir(), 'native-composition-fixture-');
            self::assertIsString($output);
            try {
                $process = new Process([PHP_BINARY, '-d', 'pcov.directory=' . $root . '/tests/Fixtures', '-d', 'pcov.exclude=~/(include/vendor|tests/vendor)/~',
                    $root . '/tests/Fixtures/native-coverage-composition-producer.php', $stack, $part, $output]);
                $process->mustRun();
                $raw = file_get_contents($output);
                self::assertIsString($raw);
                self::$parts[$part] = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                $clover = file_get_contents($output . '.xml');
                self::assertIsString($clover);
                self::$originalClovers[$part] = $clover;
            } finally {
                unlink($output);
                if (is_file($output . '.xml')) unlink($output . '.xml');
            }
        }
        return self::$parts;
    }

    /** @param array<string,array<string,mixed>> $parts @return array<string,mixed> */
    private static function composeInTestsStack(array $parts, bool $success = true): array
    {
        $root = dirname(__DIR__, 2);
        $input = tempnam(sys_get_temp_dir(), 'native-composition-input-');
        self::assertIsString($input);
        try {
            self::assertNotFalse(file_put_contents($input, json_encode($parts, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));
            $script = 'require $argv[1]."/tests/vendor/autoload.php"; require $argv[1]."/tests/Symfony/NativeCoverageComposition.php"; '
                . '$c=\\Kadupul\\Tests\\NativeCoverageComposition::compose($argv[1],json_decode(file_get_contents($argv[2]),true,512,JSON_THROW_ON_ERROR)); '
                . '$d=$c->getData(true); $n=$d->testIds(); $l=array_map(static fn($f)=>array_map(static fn($h)=>$h===null?null:array_map(static fn($i)=>$n[$i],array_keys($h)),$f),$d->lineCoverage()); '
                . 'echo json_encode(["tests"=>$c->getTests(),"filter"=>$c->filter()->files(),"lines"=>$l],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);';
            $process = new Process([PHP_BINARY, '-r', $script, $root, $input]);
            $process->run();
            if (!$success) return ['exit' => $process->getExitCode(), 'error' => $process->getErrorOutput() . $process->getOutput()];
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());
            return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            unlink($input);
        }
    }
}

pest()->use(NativeCoverageCompositionFixture::class);

test('repeated pids keep every actual collector invocation distinct', function (): void {
    $root = dirname(__DIR__, 2);
    $directory = (string) realpath(sys_get_temp_dir()) . '/native-composition-pid-' . bin2hex(random_bytes(8));
    expect(mkdir($directory, 0700))->toBeTrue();
    $parts = [];
    try {
        foreach (['legacy' => 'tests', 'application' => 'application'] as $part => $stack) {
            $output = $directory . '/' . $part . '.native.json';
            $process = new Process([PHP_BINARY, '-d', 'pcov.directory=' . $root . '/tests/Fixtures', '-d', 'pcov.exclude=~/(include/vendor|tests/vendor)/~',
                $root . '/tests/Fixtures/native-coverage-composition-producer.php', $stack, $part, $output, 'reused-pid']);
            $process->mustRun();
            $source = file_get_contents($output);
            expect($source)->toBeString();
            $parts[$part] = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
            expect($parts[$part]['tests'])->toHaveCount(2, 'Separate invocations with the same PID must survive the native library merge.');
            foreach (array_keys($parts[$part]['tests']) as $id) {
                expect(preg_match('/\Anative RRD child 42-[a-f0-9]{32}\z/D', $id))->toBe(1);
            }
            $receipts = json_decode(file_get_contents($output . '.invocations.json'), true, 512, JSON_THROW_ON_ERROR);
            expect($receipts)->toHaveCount(2);
            self::assertNotSame($receipts[0]['report'], $receipts[1]['report']);
            foreach ($receipts as $receipt) {
                expect(preg_match('~\A' . preg_quote($directory, '~') . '/child-42-[a-f0-9]{32}\.coverage\z~D', $receipt['report']))->toBe(1);
                expect(hash_file('sha256', $receipt['report']))->toBe($receipt['sha256'], 'A later invocation must preserve the earlier serialized report.');
                expect(hash_file('sha256', $receipt['report'] . '.json'))->toBe($receipt['sidecar_sha256'], 'A later invocation must preserve the earlier evidence sidecar.');
            }
        }
        expect(glob($directory . '/child-*.coverage'))->toHaveCount(4);
        expect(glob($directory . '/child-*.coverage.json'))->toHaveCount(4);
        $expected = $parts['legacy']['tests'] + $parts['application']['tests'];
        expect($expected)->toHaveCount(4, 'Independent producer bundles must not share an invocation identity.');
        $composed = self::composeInTestsStack($parts);
        expect($composed['tests'])->toBe($expected);
        $shared = false;
        foreach ($composed['lines'][$root . '/tests/Fixtures/native-coverage-composition-target.php'] as $hits) {
            if (is_array($hits) && count($hits) === 4 && array_diff(array_keys($expected), $hits) === []) $shared = true;
        }
        expect($shared)->toBeTrue('Composition must retain all four actual invocations on their shared measured statements.');
    } finally {
        foreach (glob($directory . '/*') as $file) unlink($file);
        rmdir($directory);
    }
});

test('overlapping native merges retain every test identity as a list', function (): void {
    $root = dirname(__DIR__, 2);
    $parts = [];
    foreach (['legacy' => 'tests', 'application' => 'application'] as $part => $stack) {
        $output = tempnam(sys_get_temp_dir(), 'native-composition-overlap-');
        expect($output)->toBeString();
        try {
            $process = new Process([PHP_BINARY, '-d', 'pcov.directory=' . $root . '/tests/Fixtures', '-d', 'pcov.exclude=~/(include/vendor|tests/vendor)/~',
                $root . '/tests/Fixtures/native-coverage-composition-producer.php', $stack, $part, $output, 'overlap']);
            $process->mustRun();
            $source = file_get_contents($output);
            expect($source)->toBeString();
            $raw = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
            $ids = ['native composition ' . $stack, 'native overlap B ' . $stack, 'native overlap C ' . $stack];
            expect(array_keys($raw['tests']))->toBe($ids);
            $shared = false;
            foreach ($raw['lines'] as $measured) {
                foreach ($measured as $hits) {
                    if ($hits === null) continue;
                    expect($hits)->toBeArray();
                    expect(array_is_list($hits))->toBeTrue('Merged native hit indexes must serialize as a JSON list.');
                    if ($hits === $ids) $shared = true;
                }
            }
            expect($shared)->toBeTrue('All three actually executed native tests must retain their shared statements.');
            $parts[$part] = $raw;
        } finally {
            unlink($output);
            if (is_file($output . '.xml')) unlink($output . '.xml');
        }
    }
    $composed = self::composeInTestsStack($parts);
    expect($composed['tests'])->toBe($parts['legacy']['tests'] + $parts['application']['tests']);
});

test('real locked libraries export and compose their original test identities', function (): void {
    $parts = self::parts();
    $root = dirname(__DIR__, 2);
    // The producers use separate installed trees, whichever versions those lock.
    foreach (['legacy' => ['tests', 'tests/composer.lock'], 'application' => ['application', 'composer.lock']] as $part => [$stack, $lock]) {
        expect($parts[$part]['stack']['stack'])->toBe($stack);
        $packages = json_decode((string) file_get_contents($root . '/' . $lock), true, 512, JSON_THROW_ON_ERROR);
        $locked = array_column([...$packages['packages'], ...$packages['packages-dev']], 'version', 'name')['phpunit/php-code-coverage'];
        self::assertStringStartsWith('14.', $locked);
        expect($parts[$part]['stack']['version'])->toBe($locked . '.0');
    }
    $coverage = self::composeInTestsStack($parts);
    expect(array_keys($coverage['tests']))->toBe(['native composition tests', 'native composition application']);
    expect($coverage['tests'])->toBe($parts['legacy']['tests'] + $parts['application']['tests']);
    expect($coverage['filter'])->toHaveCount(3);
    $lines = $coverage['lines'][$root . '/tests/Fixtures/native-coverage-composition-target.php'];
    self::assertContains(['native composition tests'], $lines);
    self::assertContains(['native composition application'], $lines);
    self::assertContains(['native composition tests', 'native composition application'], $lines);
    expect($parts['legacy']['functions'])->toBe([]);
    expect($parts['application']['functions'])->toBe([]);
});

test('missing stale conflicting and unsupported evidence is refused', function (): void {
    $parts = self::parts();
    $cases = ['missing producer' => array_intersect_key($parts, ['legacy' => true])];
    foreach ([['source', ['stale', 'stale']], ['part', 'foreign'], ['version', true], ['locks', []], ['tools', []], ['stack', []],
        ['functions', ['unsupported branch data']], ['filter', []], ['lines', []], ['tests', []], ['sources', []]] as [$field, $value]) {
        $bad = $parts;
        $bad['application'][$field] = $value;
        $cases[$field] = $bad;
    }
    $file = 'tests/Fixtures/native-coverage-composition-target.php';
    $bad = $parts;
    $bad['application']['sources'][$file] = str_repeat('0', 64);
    $cases['stale source bytes'] = $bad;
    $bad = $parts;
    $bad['application']['tests']['native composition tests'] = ['size' => 'unknown', 'status' => 'conflict', 'time' => 0];
    $cases['conflicting original test identity'] = $bad;
    foreach (['tests/Fixtures/rrd-process-coverage.php', 'tests/Fixtures/worker-io-coverage.php', 'tests/Symfony/WorkerIoCoverage.php'] as $tool) {
        foreach (['missing', 'stale'] as $mutation) {
            $bad = $parts;
            if ($mutation === 'missing') unset($bad['application']['tools'][$tool]);
            else $bad['application']['tools'][$tool] = str_repeat('0', 64);
            $cases[$mutation . ' collector source ' . $tool] = $bad;
        }
    }
    foreach (['missing', 'negative', 'text'] as $mutation) {
        $bad = $parts;
        if ($mutation === 'missing') unset($bad['application']['tests']['native composition application']['time']);
        else $bad['application']['tests']['native composition application']['time'] = $mutation === 'text' ? '0.1' : -1.0;
        $cases[$mutation . ' test duration'] = $bad;
    }
    $bad = $parts;
    $bad['application']['lines'][$file][1] = ['unrecorded test'];
    $cases['unbound hit'] = $bad;
    foreach (['tests/Fixtures/functions-inventory-coverage.php', 'tests/Symfony/FunctionsInventoryCoverage.php'] as $tool) {
        foreach (['missing', 'stale'] as $mutation) {
            $bad = $parts;
            if ($mutation === 'missing') unset($bad['application']['tools'][$tool]);
            else $bad['application']['tools'][$tool] = str_repeat('0', 64);
            $cases[$mutation . ' tool identity source ' . $tool] = $bad;
        }
    }
    $bad = $parts;
    $bad['application']['lines'][$file][0] = [];
    $cases['invalid line'] = $bad;
    $bad = $parts;
    $bad['application']['lines'][$file][1] = [2 => 'native composition application'];
    $cases['non-list hit map'] = $bad;
    $bad = $parts;
    foreach ($bad['application']['lines'] as &$measured) {
        foreach ($measured as &$hits) $hits = [];
        unset($hits);
    }
    unset($measured);
    $cases['no executed application tests'] = $bad;
    foreach ($cases as $name => $bad) {
        $result = self::composeInTestsStack($bad, false);
        self::assertNotSame(0, $result['exit'], $name);
        self::assertStringContainsString('RuntimeException', $result['error'], $name);
    }
});

test('the actual command publishes clover and refuses missing or stale sidecars before replacement', function (): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/native-composition-command-' . bin2hex(random_bytes(8));
    expect(mkdir($directory, 0700))->toBeTrue();
    try {
        $parts = self::parts();
        foreach ($parts as $part => $raw) self::assertNotFalse(file_put_contents($directory . '/' . $part . '.json', json_encode($raw, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));
        $command = [PHP_BINARY, $root . '/tests/Symfony/compose_native_coverage.php', $directory . '/legacy.json', $directory . '/application.json', $directory . '/coverage.xml'];
        $process = new Process($command);
        $process->mustRun();
        expect($process->getOutput())->toContain('before uncovered-file expansion');
        $xml = simplexml_load_file($directory . '/coverage.xml');
        self::assertNotFalse($xml);
        expect((int) $xml->project->metrics['coveredstatements'])->toBeGreaterThan(0);
        $files = $xml->xpath('//file');
        expect($files)->toBeArray();
        expect($files)->toHaveCount(3);
        $retained = $xml->xpath('//file[@name="' . $root . '/tests/Fixtures/native-coverage-stack-target.php"]/metrics');
        expect($retained)->toBeArray();
        expect($retained)->toHaveCount(1);
        expect((int) $retained[0]['coveredstatements'])->toBe(0);
        expect((int) $retained[0]['statements'])->toBeGreaterThan(0);
        $applicationFile = $root . '/tests/Fixtures/native-coverage-composition-application.php';
        $originalUnion = [];
        foreach (self::$originalClovers as $clover) {
            $originalXml = simplexml_load_string($clover);
            self::assertNotFalse($originalXml);
            foreach ($originalXml->xpath('//file[@name="' . $applicationFile . '"]/line[@type="stmt"]') as $line) {
                $number = (int) $line['num'];
                $originalUnion[$number] = max($originalUnion[$number] ?? 0, (int) $line['count']);
            }
        }
        $composedLines = [];
        foreach ($xml->xpath('//file[@name="' . $applicationFile . '"]/line[@type="stmt"]') as $line) $composedLines[(int) $line['num']] = (int) $line['count'];
        self::assertNotEmpty($composedLines);
        self::assertNotContains(0, $composedLines, 'All physical application-only statements were executed.');
        // PCOV omits the fixture's global declaration. Xdebug counts it as executed.
        self::assertSame(array_filter($originalUnion), $composedLines, 'Composition must preserve every executed line and hit count.');
        if ((new Runtime())->hasPCOV()) {
            $structuralMisses = array_diff_key($originalUnion, $composedLines);
            self::assertNotEmpty($structuralMisses, 'Static expansion must include the declaration PCOV omitted.');
        } else {
            self::assertSame($originalUnion, $composedLines, 'Xdebug must cover every statement from static expansion.');
        }
        self::assertArrayNotHasKey('tests/Fixtures/native-coverage-composition-application.php', $parts['legacy']['lines'], 'The legacy producer must not invent execution of this file.');
        $original = file_get_contents($directory . '/coverage.xml');
        expect($original)->toBeString();
        $parts['application']['source'] = ['stale', 'stale'];
        self::assertNotFalse(file_put_contents($directory . '/application.json', json_encode($parts['application'], JSON_THROW_ON_ERROR)));
        $process->run();
        expect($process->isSuccessful())->toBeFalse();
        expect($process->getOutput() . $process->getErrorOutput())->toContain('missing or stale');
        expect(file_get_contents($directory . '/coverage.xml'))->toBe($original);
        expect(unlink($directory . '/application.json'))->toBeTrue();
        $process->run();
        expect($process->isSuccessful())->toBeFalse();
        expect($process->getOutput() . $process->getErrorOutput())->toContain('sidecar is missing');
        expect(file_get_contents($directory . '/coverage.xml'))->toBe($original);
        self::assertNotFalse(file_put_contents($directory . '/application.json', json_encode(self::parts()['application'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));
        foreach (['missing', 'not-directory'] as $destination) {
            if ($destination === 'not-directory') expect(file_put_contents($directory . '/' . $destination, 'owned'))->toBe(5);
            $command[4] = $directory . '/' . $destination . '/coverage.xml';
            $refused = new Process($command);
            $refused->run();
            expect($refused->isSuccessful())->toBeFalse();
            expect($refused->getOutput() . $refused->getErrorOutput())->toContain('destination directory is unavailable');
            expect(file_get_contents($directory . '/coverage.xml'))->toBe($original);
            expect(glob($directory . '/native-composed-*'))->toBe([]);
        }
        self::assertDirectoryDoesNotExist($directory . '/missing');
        expect(file_get_contents($directory . '/not-directory'))->toBe('owned');
        expect(chmod($directory, 0500))->toBeTrue();
        try {
            // Root may retain write permission despite mode0500. Assert
            // denial only when the real filesystem reports it unwritable.
            clearstatcache(true, $directory);
            if (!is_writable($directory)) {
                $command[4] = $directory . '/coverage.xml';
                $refused = new Process($command);
                $refused->run();
                expect($refused->isSuccessful())->toBeFalse();
                expect($refused->getOutput() . $refused->getErrorOutput())->toContain('destination directory is unavailable');
                expect(file_get_contents($directory . '/coverage.xml'))->toBe($original);
                expect(glob($directory . '/native-composed-*'))->toBe([]);
            }
        } finally {
            expect(chmod($directory, 0700))->toBeTrue();
        }
    } finally {
        foreach (glob($directory . '/*') ?: [] as $owned) unlink($owned);
        rmdir($directory);
    }
});
