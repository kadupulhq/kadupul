<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyTemplateExchangeWorker;

use Kadupul\Platform\Application\Port\TemplateExchangeDenied;
use Kadupul\Platform\Application\ReadModel\ImportPreview;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Kadupul\Platform\Domain\TemplateExchange\ImportOptions;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyTemplateExchangeWorker;
use Kadupul\Platform\Infrastructure\Package\PackageRejected;

use function Kadupul\Tests\isolated;

// The worker reports message codes and hash type keys; the adapter turns the
// codes into the shipped gettext msgids and refuses any result it does not
// recognise.

test('every message code names its global arrays text', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/include/global_arrays.php');
    foreach (LegacyTemplateExchangeWorker::MESSAGES as $code => $text) {
        expect($source)->toMatch('/^\s*' . $code . "\s*=> array\(\n\s*'message' => __\('" . preg_quote($text, '/') . "'\),$/m", (string) $code);
    }
});

test('every type key names its hash type text', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/include/global_arrays.php');
    expect(preg_match('/\$hash_type_names = array\((.*?)\);/s', $source, $block))->toBe(1)
        ->and(preg_match_all("/'([a-z_]+)'\s*=> __\('([^']+)'\)/", $block[1], $pairs, PREG_SET_ORDER))->toBeGreaterThan(0)
        ->and(ImportPreview::TYPES)->toBe(array_column($pairs, 2, 1));
});

// include/config.php's define() is process-wide, so this runs alone.
test('the verifier uses the installations expanded size limit', function (): void {
    isolated(function (): void {
        $root = sys_get_temp_dir() . '/kadupul-expanded-limit-' . bin2hex(random_bytes(6));
        mkdir($root . '/include', 0700, true);
        file_put_contents($root . '/include/config.php', "<?php\n\$database_type = 'mysql';\ndefine('IMPORT_PACKAGE_MAX_EXPANDED_BYTES', 64);\n");
        $package = $root . '/large.xml.gz';
        file_put_contents($package, (string) gzencode(str_repeat('x', 65)));
        try {
            (new InstallationConfiguration($root))->packageVerifier()->verify($package);
            $this->fail('The configured limit was not applied.');
        } catch (PackageRejected $rejected) {
            expect($rejected->getMessage())->toContain('expands beyond 64 bytes');
        } finally {
            unlink($package);
            unlink($root . '/include/config.php');
            rmdir($root . '/include');
            rmdir($root);
        }
    });
});

test('message codes become msgids once each', function (): void {
    $worker = worker(['status' => 'ok', 'succeeded' => false, 'messages' => [16, 7, 16, 999], 'files' => []]);
    $outcome = $worker->import(42, ImportKind::Template, '/x', options(), [], []);

    expect($outcome->succeeded)->toBeFalse()
        ->and($outcome->messages)->toBe(['XML: Hash version does not exist.', 'XML parse error.', 'Message Not Found.']);

    $exported = worker(['status' => 'ok', 'xml' => '<cacti/>', 'errors' => 1, 'messages' => [28]])->export(43, ExportType::DeviceTemplate, 9, false);
    expect($exported->messages)->toBe(['Device Template not found during Export.  Please run database repair script to identify.']);
});

test('a preview keeps type keys and template file statuses', function (): void {
    $preview = worker(['status' => 'ok', 'templates' => [row('host_template'), row('thold_template')], 'files' => [['name' => '/base/scripts/a.php', 'statuses' => ['found']]], 'messages' => []])
        ->preview(42, ImportKind::Template, '/x', options());

    expect(array_column($preview->templates, 'type'))->toBe(['host_template', 'thold_template'])
        ->and($preview->files)->toBe([['name' => '/base/scripts/a.php', 'statuses' => ['found']]]);
});

dataset('invalid previews', function (): iterable {
    $ok = ['status' => 'ok', 'templates' => [], 'files' => [], 'messages' => []];
    yield 'message text instead of a code' => [['messages' => ['XML parse error.']] + $ok, ImportKind::Template];
    yield 'type that is display text' => [['templates' => [row('Device Template')]] + $ok, ImportKind::Template];
    yield 'package status on a template file' => [['files' => [['name' => 'a', 'statuses' => ['writable']]]] + $ok, ImportKind::Template];
    yield 'template status on a package file' => [['files' => [['name' => 'a', 'statuses' => ['found']]], 'package' => package()] + $ok, ImportKind::Package];
    yield 'package detail that is not text' => [['package' => ['version' => 2] + package()] + $ok, ImportKind::Package];
    yield 'package without its details' => [$ok, ImportKind::Package];
    yield 'package details on a template' => [['package' => package()] + $ok, ImportKind::Template];
});

test('an unrecognised preview is refused', function (array $result, ImportKind $kind): void {
    $this->expectExceptionObject(new \RuntimeException('The import preview reported an invalid result.'));
    worker($result)->preview(42, $kind, '/x', options());
})->with('invalid previews');

test('a package preview keeps its details and write statuses', function (): void {
    $package = ['name' => 'SNMP UPS', 'version' => '1.0'] + package();
    $files = [['name' => 'scripts/a.php', 'statuses' => ['writable', 'differences']], ['name' => 'resource/b.xml', 'statuses' => ['not writable', 'new']]];
    $preview = worker(['status' => 'ok', 'templates' => [row('host_template')], 'files' => $files, 'messages' => [], 'package' => $package])
        ->preview(42, ImportKind::Package, '/x', options());

    expect($preview->package)->toBe($package)
        ->and($preview->files)->toBe($files)
        ->and($preview->messages)->toBe([]);
});

test('an import reports each package file it wrote', function (): void {
    $outcome = worker(['status' => 'ok', 'succeeded' => true, 'messages' => [], 'files' => ['scripts/a.php' => 'written', 'resource/b.xml' => 'not written']])
        ->import(42, ImportKind::Package, '/x', options(), [], ['scripts/a.php', 'resource/b.xml']);

    expect($outcome->succeeded)->toBeTrue()
        ->and($outcome->files)->toBe(['scripts/a.php' => 'written', 'resource/b.xml' => 'not written']);
});

dataset('invalid imports', function (): iterable {
    $ok = ['status' => 'ok', 'succeeded' => true, 'messages' => [], 'files' => []];
    yield 'outcome that is not a boolean' => [['succeeded' => 'yes'] + $ok];
    yield 'message text instead of a code' => [['messages' => ['XML parse error.']] + $ok];
    yield 'file list that is not a map' => [['files' => 'scripts/a.php'] + $ok];
    yield 'file status that is not text' => [['files' => ['scripts/a.php' => true]] + $ok];
});

test('an unrecognised import result is refused', function (array $result): void {
    $this->expectExceptionObject(new \RuntimeException('The import reported an invalid result.'));
    worker($result)->import(42, ImportKind::Package, '/x', options(), [], []);
})->with('invalid imports');

dataset('invalid exports', function (): iterable {
    $ok = ['status' => 'ok', 'xml' => '<cacti/>', 'errors' => 0, 'messages' => []];
    yield 'XML that is not text' => [['xml' => null] + $ok];
    yield 'error count that is not a number' => [['errors' => '0'] + $ok];
    yield 'negative error count' => [['errors' => -1] + $ok];
    yield 'message text instead of a code' => [['messages' => ['XML parse error.']] + $ok];
});

test('an unrecognised export result is refused', function (array $result): void {
    $this->expectExceptionObject(new \RuntimeException('The template export reported an invalid result.'));
    worker($result)->export(42, ExportType::DeviceTemplate, 9, true);
})->with('invalid exports');

test('a file comparison keeps its opcode groups', function (): void {
    $groups = [[
        ['tag' => 'equal', 'old' => ['<?php'], 'new' => ['<?php']],
        ['tag' => 'replace', 'old' => ['echo 1;'], 'new' => ['echo 2;']],
        ['tag' => 'delete', 'old' => ['// old'], 'new' => []],
        ['tag' => 'insert', 'old' => [], 'new' => ['// new']],
    ]];
    /** @var \ArrayObject<int, array{string, string, array<string, mixed>}> $calls */
    $calls = new \ArrayObject();
    $diff = worker(['status' => 'ok', 'installed' => true, 'packaged' => true, 'groups' => $groups], true, $calls)->packageFileDiff(42, '/staging/package', 'scripts/a.php');

    expect([$diff->file, $diff->installed, $diff->packaged, $diff->groups])->toBe(['scripts/a.php', true, true, $groups])
        ->and($calls->getArrayCopy())->toBe([[LegacyTemplateExchangeWorker::SCRIPT, LegacyTemplateExchangeWorker::MARKER, ['operation' => 'diff', 'actor' => 42, 'path' => '/staging/package', 'file' => 'scripts/a.php']]]);
});

dataset('invalid comparisons', function (): iterable {
    $ok = ['status' => 'ok', 'installed' => true, 'packaged' => true, 'groups' => []];
    $block = ['tag' => 'equal', 'old' => ['a'], 'new' => ['a']];
    yield 'installed that is not a boolean' => [['installed' => 1] + $ok];
    yield 'packaged that is not a boolean' => [['packaged' => null] + $ok];
    yield 'groups that are not a list' => [['groups' => ['first' => [$block]]] + $ok];
    yield 'group that is not a list' => [['groups' => [['first' => $block]]] + $ok];
    yield 'block that is not an array' => [['groups' => [['equal']]] + $ok];
    yield 'unknown opcode' => [['groups' => [[['tag' => 'move'] + $block]]] + $ok];
    yield 'old lines that are not text' => [['groups' => [[['old' => [1]] + $block]]] + $ok];
    yield 'new lines that are not a list' => [['groups' => [[['new' => 'a'] + $block]]] + $ok];
});

test('an unrecognised file comparison is refused', function (array $result): void {
    $this->expectExceptionObject(new \RuntimeException('The file comparison reported an invalid result.'));
    worker($result)->packageFileDiff(42, '/staging/package', 'scripts/a.php');
})->with('invalid comparisons');

test('refusals keep their meaning', function (): void {
    expect(fn() => worker(['status' => 'denied'], false)->import(42, ImportKind::Template, '/x', options(), [], []))->toThrow(TemplateExchangeDenied::class, message: 'A denial was not reported.');
    expect(fn() => worker(['status' => 'invalid'], false)->import(42, ImportKind::Template, '/x', options(), [], []))->toThrow(function (\InvalidArgumentException $refused): void {
        expect($refused->getMessage())->toBe('The worker refused the request.');
    }, message: 'A refusal was not reported.');
    // A worker that failed, or ended without a result, is neither: its outcome is unknown.
    foreach ([['status' => 'failed'], []] as $result) {
        expect(fn() => worker($result, false)->import(42, ImportKind::Template, '/x', options(), [], []))->toThrow(function (\RuntimeException $failed): void {
            expect($failed->getMessage())->toBe('The template worker failed.');
        }, message: 'A failed worker was not reported.');
    }
});

/**
 * The adapter over a runner that reports the given result and records what it was asked to run.
 *
 * @param array<string, mixed> $result
 * @param \ArrayObject<int, array{string, string, array<string, mixed>}>|null $calls
 */
function worker(array $result, bool $ok = true, ?\ArrayObject $calls = null): LegacyTemplateExchangeWorker
{
    return new LegacyTemplateExchangeWorker(new class ($result, $ok, $calls ?? new \ArrayObject()) implements LegacyWorkerRunner {
        /**
         * @param array<string, mixed> $result
         * @param \ArrayObject<int, array{string, string, array<string, mixed>}> $calls
         */
        public function __construct(private readonly array $result, private readonly bool $ok, private readonly \ArrayObject $calls) {}

        public function run(string $script, string $marker, array $command, ?float $timeout, ?\Closure $progress = null): array
        {
            $this->calls->append([$script, $marker, $command]);

            return ['output' => '', 'errors' => '', 'ok' => $this->ok, 'result' => $this->result];
        }
    });
}

function options(): ImportOptions
{
    return new ImportOptions(null, false, false, 3, 700, 200);
}

/** @return array<string, mixed> */
function row(string $type): array
{
    return ['hash' => 'hash_0d0000a1b2c3', 'type' => $type, 'name' => 'Name', 'status' => 'new', 'met' => 0, 'unmet' => 0, 'differences' => [], 'orphans' => []];
}

/** @return array<string, string> */
function package(): array
{
    return ['name' => 'P', 'author' => '', 'homepage' => '', 'email' => '', 'version' => '', 'copyright' => '', 'class' => ''];
}
