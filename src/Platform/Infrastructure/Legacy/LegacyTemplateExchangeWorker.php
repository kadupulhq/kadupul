<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Application\Port\TemplateExchangeDenied;
use Kadupul\Platform\Application\Port\TemplateExchangeWorker;
use Kadupul\Platform\Application\ReadModel\ExportedTemplate;
use Kadupul\Platform\Application\ReadModel\ImportOutcome;
use Kadupul\Platform\Application\ReadModel\ImportPreview;
use Kadupul\Platform\Application\ReadModel\PackageFileDiff;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Kadupul\Platform\Domain\TemplateExchange\ImportKind;
use Kadupul\Platform\Domain\TemplateExchange\ImportOptions;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Starts bin/legacy-template-exchange.php, which runs lib/export.php and
 * lib/import.php, and checks the shape of everything it reports.
 */
#[AsAlias(TemplateExchangeWorker::class)]
final readonly class LegacyTemplateExchangeWorker implements TemplateExchangeWorker
{
    public const string SCRIPT = 'legacy-template-exchange.php';
    public const string MARKER = 'KADUPUL_TEMPLATE_EXCHANGE_RESULT';
    /** Large packages take a while; legacy gave the import 50 seconds of PHP time plus its parsing. */
    private const float TIMEOUT = 300.0;

    public function __construct(
        #[Autowire(service: 'kadupul.web_legacy_worker')]
        private LegacyWorkerRunner $worker,
    ) {}

    #[\Override]
    public function export(int $actorId, ExportType $type, int $id, bool $dependencies): ExportedTemplate
    {
        $result = $this->run(['operation' => 'export', 'actor' => $actorId, 'type' => $type->value, 'id' => $id, 'dependencies' => $dependencies]);
        if (!is_string($result['xml'] ?? null) || !is_int($result['errors'] ?? null) || $result['errors'] < 0) {
            throw new \RuntimeException('The template export reported an invalid result.');
        }

        return new ExportedTemplate($result['xml'], $result['errors']);
    }

    #[\Override]
    public function preview(int $actorId, ImportKind $kind, string $path, ImportOptions $options): ImportPreview
    {
        $result = $this->run(['operation' => 'preview', 'actor' => $actorId, 'kind' => $kind->value, 'path' => $path, 'options' => self::options($options)]);
        $templates = $result['templates'] ?? null;
        $files = $result['files'] ?? null;
        $messages = $result['messages'] ?? null;
        $package = $result['package'] ?? null;
        if (!is_array($templates) || !array_is_list($templates) || !is_array($files) || !array_is_list($files) || !self::texts($messages)
            || ($kind === ImportKind::Package) !== is_array($package)) {
            throw new \RuntimeException('The import preview reported an invalid result.');
        }
        foreach ($templates as $row) {
            if (!is_array($row) || !is_string($row['hash'] ?? null) || !is_string($row['type'] ?? null) || !is_string($row['name'] ?? null)
                || !in_array($row['status'] ?? null, ImportPreview::STATUSES, true) || !is_int($row['met'] ?? null) || !is_int($row['unmet'] ?? null)
                || !self::texts($row['differences'] ?? null) || !self::texts($row['orphans'] ?? null)) {
                throw new \RuntimeException('The import preview reported an invalid result.');
            }
        }
        foreach ($files as $file) {
            if (!is_array($file) || !is_string($file['name'] ?? null) || !self::texts($file['statuses'] ?? null)) {
                throw new \RuntimeException('The import preview reported an invalid result.');
            }
        }
        if (is_array($package)) {
            foreach (['name', 'author', 'homepage', 'email', 'version', 'copyright', 'class'] as $field) {
                if (!is_string($package[$field] ?? null)) {
                    throw new \RuntimeException('The import preview reported an invalid result.');
                }
            }
        }

        /** @var list<array{hash: string, type: string, name: string, status: string, met: int, unmet: int, differences: list<string>, orphans: list<string>}> $templates */
        /** @var list<array{name: string, statuses: list<string>}> $files */
        /** @var array{name: string, author: string, homepage: string, email: string, version: string, copyright: string, class: string}|null $package */
        /** @var list<string> $messages */
        return new ImportPreview($templates, $files, $package, $messages);
    }

    #[\Override]
    public function import(int $actorId, ImportKind $kind, string $path, ImportOptions $options, array $hashes, array $files): ImportOutcome
    {
        $result = $this->run(['operation' => 'import', 'actor' => $actorId, 'kind' => $kind->value, 'path' => $path, 'options' => self::options($options), 'hashes' => $hashes, 'files' => $files]);
        $written = $result['files'] ?? null;
        if (!is_bool($result['succeeded'] ?? null) || !self::texts($result['messages'] ?? null) || !is_array($written)
            || array_filter($written, 'is_string') !== $written) {
            throw new \RuntimeException('The import reported an invalid result.');
        }
        /** @var list<string> $messages */
        $messages = $result['messages'];
        $status = [];
        foreach ($written as $name => $state) {
            $status[(string) $name] = $state;
        }

        return new ImportOutcome($result['succeeded'], $messages, $status);
    }

    #[\Override]
    public function packageFileDiff(int $actorId, string $path, string $file): PackageFileDiff
    {
        $result = $this->run(['operation' => 'diff', 'actor' => $actorId, 'path' => $path, 'file' => $file]);
        $groups = $result['groups'] ?? null;
        if (!is_bool($result['installed'] ?? null) || !is_bool($result['packaged'] ?? null) || !is_array($groups) || !array_is_list($groups)) {
            throw new \RuntimeException('The file comparison reported an invalid result.');
        }
        foreach ($groups as $group) {
            if (!is_array($group) || !array_is_list($group)) {
                throw new \RuntimeException('The file comparison reported an invalid result.');
            }
            foreach ($group as $block) {
                if (!is_array($block) || !in_array($block['tag'] ?? null, ['equal', 'replace', 'delete', 'insert'], true)
                    || !self::texts($block['old'] ?? null, true) || !self::texts($block['new'] ?? null, true)) {
                    throw new \RuntimeException('The file comparison reported an invalid result.');
                }
            }
        }

        /** @var list<list<array{tag: string, old: list<string>, new: list<string>}>> $groups */
        return new PackageFileDiff($file, $result['installed'], $result['packaged'], $groups);
    }

    /**
     * @param array<string, mixed> $command
     * @return array<mixed>
     */
    private function run(array $command): array
    {
        $run = $this->worker->run(self::SCRIPT, self::MARKER, $command, self::TIMEOUT);
        $status = $run['result']['status'] ?? null;
        if ($status === 'denied') {
            throw new TemplateExchangeDenied('Access denied.');
        }
        if ($status === 'invalid') {
            throw new \InvalidArgumentException('The worker refused the request.');
        }
        if (!$run['ok']) {
            throw new \RuntimeException('The template worker failed.');
        }

        return $run['result'];
    }

    /** @return array{profile: int, remove_orphans: bool, replace_svalues: bool, image_format: int, graph_width: int, graph_height: int} */
    private static function options(ImportOptions $options): array
    {
        return [
            'profile' => $options->profileId ?? 0,
            'remove_orphans' => $options->removeOrphans,
            'replace_svalues' => $options->replaceSuggestedValues,
            'image_format' => $options->imageFormat,
            'graph_width' => $options->graphWidth,
            'graph_height' => $options->graphHeight,
        ];
    }

    private static function texts(mixed $values, bool $allowEmpty = true): bool
    {
        return is_array($values) && array_is_list($values) && array_filter($values, 'is_string') === $values && ($allowEmpty || $values !== []);
    }
}
