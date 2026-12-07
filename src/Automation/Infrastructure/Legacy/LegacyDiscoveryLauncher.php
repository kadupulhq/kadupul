<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Legacy;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\DiscoveryLauncher;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Process\Process;

/**
 * exec_background() and call_remote_data_collector() need the legacy
 * bootstrap, so bin/legacy-network-discover.php starts the discoveries and
 * reports one outcome per network.
 */
#[AsAlias(DiscoveryLauncher::class)]
final readonly class LegacyDiscoveryLauncher implements DiscoveryLauncher
{
    public const string MARKER = 'KADUPUL_NETWORK_DISCOVER_RESULT';
    private const array OUTCOMES = [self::STARTED, self::RUNNING, self::DISABLED, self::MISSING, self::UNREACHABLE];

    // Local work and the two-second wait, then one remote request per network at the
    // longest Remote Agent Timeout (20 s) with time for name resolution.
    private const int BASE_SECONDS = 60;
    private const int REMOTE_SECONDS = 30;

    public function __construct(
        private DatabaseConnection $database,
        private AuditTrail $audit,
        private AutomationTemplateAccess $access,
        private string $projectDir,
    ) {}

    public function discover(int $actorId, array $ids, bool $debug): array
    {
        // Recorded as denied until the recheck passes, as the audited writes do.
        $decision = $outcome = AuditEvent::DENIED;
        try {
            // The realm may have been withdrawn since the request began; this is the last check before anything starts.
            // assertCurrent() needs the caller's write transaction, and nothing here writes, so the account is read afresh.
            if ($this->access->authorize()->id !== $actorId) {
                throw new AutomationTemplateAccessDenied(false);
            }
            $decision = AuditEvent::ALLOWED;
            $outcome = AuditEvent::FAILED;
            $process = new Process([$this->binary(), $this->projectDir . '/bin/legacy-network-discover.php'], $this->projectDir);
            $process->setTimeout(self::BASE_SECONDS + self::REMOTE_SECONDS * count($ids));
            $process->setInput(json_encode(['actor' => $actorId, 'networks' => $ids, 'debug' => $debug], JSON_THROW_ON_ERROR));
            $process->run();
            $outcomes = self::outcomes($process->getOutput(), $ids);
            if (!$process->isSuccessful()) {
                throw new \RuntimeException('Discovery start was not confirmed.');
            }
            $outcome = AuditEvent::SUCCEEDED;
            return $outcomes;
        } finally {
            // As the audited bulk writes do, the target is the type: a list of IDs is not a valid audit target.
            try {
                $this->audit->record(new AuditEvent(bin2hex(random_bytes(16)), $actorId, 'automation.discovery_network.discover', 'automation_network', 'automation_network', $decision, $outcome));
            } catch (\Throwable) {
                // Audit failure does not change the worker's confirmed outcome.
            }
        }
    }

    /**
     * The worker's marker line must name exactly the requested networks.
     *
     * @param non-empty-list<int> $ids
     * @return array<int, self::STARTED|self::RUNNING|self::DISABLED|self::MISSING|self::UNREACHABLE>
     */
    public static function outcomes(string $output, array $ids): array
    {
        if (preg_match_all('/^' . self::MARKER . '=(\{[^\r\n]+\})$/m', $output, $matches) !== 1) {
            throw new \RuntimeException('Discovery start outcome is unknown.');
        }
        $result = json_decode($matches[1][0], true, 4);
        $reported = is_array($result) && ($result['status'] ?? null) === 'ok' && is_array($result['networks'] ?? null) ? $result['networks'] : null;
        $outcomes = [];
        foreach ($ids as $id) {
            $value = $reported[(string) $id] ?? $reported[$id] ?? null;
            if (!in_array($value, self::OUTCOMES, true)) {
                throw new \RuntimeException('Discovery start was not confirmed.');
            }
            $outcomes[$id] = $value;
        }
        if ($reported === null || count($reported) !== count($ids)) {
            throw new \RuntimeException('Discovery start was not confirmed.');
        }
        return $outcomes;
    }

    private function binary(): string
    {
        // A web SAPI's PHP_BINARY names the server, so use the configured CLI
        // interpreter as the other legacy workers do.
        $statement = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $statement === false ? false : $statement->fetchColumn();
        return is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
    }
}
