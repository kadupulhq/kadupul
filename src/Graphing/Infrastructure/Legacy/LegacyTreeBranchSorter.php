<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Port\TreeBranchSorter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Process\Process;

/** Runs api_tree_sort_recursive() in the tree save worker, where automation's branch sorting also runs. */
#[AsAlias(TreeBranchSorter::class)]
final readonly class LegacyTreeBranchSorter implements TreeBranchSorter
{
    public function __construct(private Connection $database, private string $projectDir) {}

    #[\Override]
    public function resort(int $treeId): void
    {
        // No timeout: stopping branch sorting half way would leave the positions inconsistent.
        $process = new Process([$this->binary(), $this->projectDir . '/bin/legacy-tree-save.php'], $this->projectDir, null, null, null);
        $process->setInput(json_encode(['database' => 'local', 'kind' => 'resort', 'tree_id' => $treeId], JSON_THROW_ON_ERROR));
        $process->run();
        if (preg_match_all('/^' . LegacyTreeWriter::MARKER . '=(\{[^\r\n]+\})$/m', $process->getOutput(), $matches) !== 1) {
            throw new \RuntimeException('The tree branches could not be sorted.');
        }
        $result = json_decode($matches[1][0], true, 4);
        if (!$process->isSuccessful() || !is_array($result) || ($result['status'] ?? null) !== 'ok' || ($result['id'] ?? null) !== $treeId) {
            throw new \RuntimeException('The tree branches could not be sorted.');
        }
    }

    private function binary(): string
    {
        // A web SAPI's PHP_BINARY names the server, so use the configured CLI
        // interpreter as the other web-started legacy workers do.
        $configured = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'path_php_binary'");
        return is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
    }
}
