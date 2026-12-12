<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Renders the receiver Logs tab through the real kernel, route and Twig
// template. Only admission and the stored log row are supplied here; the row
// carries markup in the notification name and the MIB description.

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\Port\NotificationReceiverAccess;
use Kadupul\Platform\Application\Port\NotificationReceiverActivity;
use Kadupul\Platform\Application\Port\NotificationReceiverStore;
use Kadupul\Platform\Domain\NotificationReceiver;
use Kadupul\Platform\Domain\NotificationReceiverChange;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require $root . '/include/vendor/autoload.php';
$notification = $argv[1] ?? '';
$description = $argv[2] ?? '';
$kernel = new Kadupul\Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$container->set(Kadupul\IdentityAccess\Contract\ConsoleAccess::class, new class implements Kadupul\IdentityAccess\Contract\ConsoleAccess {
    public function consoleActor(): ?Actor { return new Actor(42, 'fixture'); }
    public function canManageDevices(Actor $actor): bool { return false; }
});
$container->set(Kadupul\IdentityAccess\Contract\AuthenticatedAccess::class, new class implements Kadupul\IdentityAccess\Contract\AuthenticatedAccess {
    public function authenticatedActor(): ?Actor { return new Actor(42, 'fixture'); }
});
$container->set(NotificationReceiverAccess::class, new class implements NotificationReceiverAccess {
    public function authorize(): Actor { return new Actor(42, 'fixture'); }
    public function assertCurrent(int $actorId): void {}
});
$container->set(NotificationReceiverStore::class, new class implements NotificationReceiverStore {
    public function defaults(): array { throw new LogicException('Not read by the Logs tab.'); }
    public function find(int $id): ?NotificationReceiver
    {
        return $id === 7 ? new NotificationReceiver(7, 'Core', 'trap.example.net', false, 31, 2, '[None]', '[None]', '', 162, 1, '', str_repeat('a', 64)) : null;
    }
    public function save(int $actorId, ?int $id, NotificationReceiverChange $change, ?string $revision): int { throw new LogicException('The Logs tab never saves.'); }
    public function findSelection(array $ids): array { throw new LogicException('Not read by the Logs tab.'); }
    public function apply(int $actorId, string $operation, array $ids, array $revisions): void { throw new LogicException('The Logs tab never applies.'); }
});
$container->set(NotificationReceiverActivity::class, new class ($notification, $description) implements NotificationReceiverActivity {
    public function __construct(private string $notification, private string $description) {}
    public function mibs(): array { return []; }
    public function notifications(int $receiverId, array $filters): array { throw new LogicException('Not read by the Logs tab.'); }
    public function findNotifications(array $oids): array { throw new LogicException('Not read by the Logs tab.'); }
    public function setForwarding(int $actorId, int $receiverId, array $oids, bool $forward): void { throw new LogicException('The Logs tab never forwards.'); }
    public function log(int $receiverId, array $filters): array
    {
        return ['records' => [['id' => 1, 'time' => 1700000000, 'severity' => 4, 'notification' => $this->notification, 'description' => $this->description, 'varbinds' => '']], 'total' => 1];
    }
    public function purgeLog(int $actorId, int $receiverId): void { throw new LogicException('Rendering never purges.'); }
    public function defaultRows(): int { return 30; }
});
$container->set(Kadupul\Platform\Contract\LegacyConfiguration::class, new class implements Kadupul\Platform\Contract\LegacyConfiguration {
    public function values(): array { return ['collector_id' => 1, 'url_path' => '/']; }
});
$container->set(Kadupul\Platform\Contract\DatabaseConnection::class, new class implements Kadupul\Platform\Contract\DatabaseConnection {
    private PDO $database;
    public function __construct()
    {
        $this->database = new PDO('sqlite::memory:');
        $this->database->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
        $this->database->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    }
    public function get(): PDO { return $this->database; }
});
try {
    $request = Symfony\Component\HttpFoundation\Request::create('/utilities/notification-receivers/7/logs');
    $response = $kernel->handle($request);
    if ($response->getStatusCode() !== 200) { throw new RuntimeException('Failed to render the receiver Logs tab: HTTP ' . $response->getStatusCode()); }
    echo $response->getContent();
    $kernel->terminate($request, $response);
} finally { $kernel->shutdown(); }
