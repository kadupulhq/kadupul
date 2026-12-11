<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorAccess;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorGateway;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceTemplateConflict;
use Kadupul\Inventory\Domain\DeviceTemplateNotFound;
use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSelection;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Delete, Duplicate and Sync Devices on the device template list: one confirmation, one worker read and one worker write per selection. */
final class DeviceTemplateActionRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private int $reads = 0;
    private ?\Throwable $readFailure = null;
    private ?\Throwable $failure = null;
    private ?\Throwable $accessFailure = null;
    private int $warnings = 0;
    /** @var list<array<mixed>> */
    private array $writes = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(ConsoleAccess::class, $console);
        $access = $this->createMock(DeviceTemplateEditorAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->accessFailure !== null ? throw $this->accessFailure : ($this->denied ? throw new InventoryAccessDenied(false) : $this->actor));
        $container->set(DeviceTemplateEditorAccess::class, $access);

        $gateway = $this->createMock(DeviceTemplateEditorGateway::class);
        $gateway->method('select')->willReturnCallback(function (int $actor, array $ids): array {
            $this->reads++;
            if ($this->readFailure !== null) {
                throw $this->readFailure;
            }
            if (in_array(404, $ids, true)) {
                throw new DeviceTemplateNotFound('One or more selected device templates no longer exist.');
            }

            return array_map(static fn(int $id): array => ['id' => $id, 'name' => 'Edge <' . $id . '>', 'class' => 'router', 'devices' => $id % 3, 'revision' => hash('sha256', (string) $id)], $ids);
        });
        $gateway->method('delete')->willReturnCallback(function (int $actor, DeviceTemplateSelection $selection): void {
            $this->change(['delete', $actor, $selection->revisions]);
        });
        $gateway->method('duplicate')->willReturnCallback(function (int $actor, DeviceTemplateSelection $selection, string $format): array {
            $this->change(['duplicate', $actor, $selection->revisions, $format]);

            return array_map(static fn(int $id): int => $id + 1000, $selection->ids());
        });
        $gateway->method('synchronize')->willReturnCallback(function (int $actor, DeviceTemplateSelection $selection): int {
            $this->change(['sync', $actor, $selection->revisions]);

            return $this->warnings;
        });
        $container->set(DeviceTemplateEditorGateway::class, $gateway);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    /** @param array<mixed> $write */
    private function change(array $write): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->writes[] = $write;
    }

    #[DataProvider('operations')]
    public function testAnonymousAndUnauthorizedRequestsStopBeforeAnyWorker(string $operation): void
    {
        foreach ([[null, false, 401], [new Actor(42, 'operator'), true, 403]] as [$actor, $denied, $status]) {
            $this->actor = $actor;
            $this->denied = $denied;
            self::assertSame($status, $this->get($operation, [1, 2])->getStatusCode());
            self::assertSame($status, $this->post($operation, [1, 2], ['selection' => '[1,2]', 'revisions' => '{}'])->getStatusCode());
        }
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    /** @return iterable<string, array{string}> */
    public static function operations(): iterable
    {
        yield 'delete' => ['delete'];
        yield 'duplicate' => ['duplicate'];
        yield 'sync' => ['sync'];
    }

    public function testASelectionOutsideTheContractIsRefusedBeforeAnyRead(): void
    {
        $cases = [
            'none' => [null, 400, 'Select at least one Device Template.'],
            'empty list' => [[], 400, 'Select at least one Device Template.'],
            'over the limit' => [array_map('strval', range(1, 101)), 400, 'Select at most 100 Device Templates at a time.'],
            'not a list' => [['a' => '1'], 400, 'Invalid Device Template selection.'],
            'scalar' => ['1', 400, 'Invalid Device Template selection.'],
            'nested' => [[['1']], 400, 'Invalid Device Template selection.'],
            'zero' => [['0'], 400, 'Invalid Device Template selection.'],
            'leading zero' => [['01'], 400, 'Invalid Device Template selection.'],
            'not a number' => [['x'], 400, 'Invalid Device Template selection.'],
            'beyond the column' => [['16777216'], 400, 'Invalid Device Template selection.'],
            'too many digits' => [['123456789'], 400, 'Invalid Device Template selection.'],
        ];
        foreach (['delete', 'duplicate', 'sync'] as $operation) {
            foreach ($cases as $name => [$ids, $status, $message]) {
                $query = $ids === null ? '' : '?' . http_build_query(['ids' => $ids]);
                $response = $this->kernel->handle(Request::create('/templates/devices/actions/' . $operation . $query));
                self::assertSame($status, $response->getStatusCode(), $operation . ' ' . $name);
                self::assertSame($message, $response->getContent(), $operation . ' ' . $name);
            }
        }
        self::assertSame([0, []], [$this->reads, $this->writes]);
    }

    public function testARepeatedCheckboxIsOneTemplateAndTheMaximumSelectionIsOneRead(): void
    {
        $ids = array_map('strval', range(1, 100));
        $response = $this->kernel->handle(Request::create('/templates/devices/actions/delete?' . http_build_query(['ids' => [...array_slice($ids, 0, 99), '5']])));
        self::assertSame(200, $response->getStatusCode());
        $page = (string) $response->getContent();
        self::assertSame(99, substr_count($page, 'Edge &lt;'));
        // The query budget of the page: one worker read for the whole selection, however many rows.
        self::assertSame(1, $this->reads);
        self::assertSame([], $this->writes);
        self::assertSame(100, substr_count((string) $this->kernel->handle(Request::create('/templates/devices/actions/duplicate?' . http_build_query(['ids' => $ids])))->getContent(), 'Edge &lt;'));
        self::assertSame(2, $this->reads);
    }

    public function testTheConfirmationNamesEachTemplateWithTheDevicesItWouldDetach(): void
    {
        $response = $this->get('delete', [3, 4, 5]);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store') && $response->headers->hasCacheControlDirective('private'));
        $page = (string) $response->getContent();
        foreach (['Delete Device Templates', 'Edge &lt;3&gt; (Devices using it: 0)', 'Edge &lt;4&gt; (Devices using it: 1)', 'Edge &lt;5&gt; (Devices using it: 2)',
            'name="device_template_action[selection]"', 'name="device_template_action[revisions]"', 'name="device_template_action[_token]"', '/templates/devices/actions/delete?ids%5B0%5D=3&amp;ids%5B1%5D=4&amp;ids%5B2%5D=5'] as $text) {
            self::assertStringContainsString($text, $page, $text);
        }
        self::assertStringNotContainsString('Edge <3>', $page);
        self::assertStringNotContainsString('title_format', $page);
        // A template that a device references keeps the whole selection: the page says so and offers no Continue.
        self::assertStringContainsString('Device Templates in use cannot be Deleted.  In use is defined as being referenced by a Device.', $page);
        self::assertStringNotContainsString('<button type="submit">Continue</button>', $page);
        $free = (string) $this->get('delete', [3])->getContent();
        self::assertStringContainsString('<button type="submit">Continue</button>', $free);
        self::assertStringNotContainsString('cannot be Deleted', $free);
        self::assertSame('', (string) $this->kernel->handle(Request::create('/templates/devices/actions/delete?ids[]=3', 'HEAD'))->getContent());

        $duplicate = (string) $this->get('duplicate', [3])->getContent();
        self::assertStringContainsString('name="device_template_action[title_format]"', $duplicate);
        self::assertStringContainsString('value="&lt;template_title&gt; (1)"', $duplicate);
        self::assertStringNotContainsString('Devices using it', $duplicate);
        $sync = (string) $this->get('sync', [3])->getContent();
        self::assertStringContainsString('This may take some time', $sync);
        self::assertStringNotContainsString('title_format', $sync);
    }

    public function testEachOperationRunsOnceForTheWholeSelectionAndReturnsToTheList(): void
    {
        $revisions = [3 => hash('sha256', '3'), 5 => hash('sha256', '5')];
        $fields = ['selection' => '[3,5]', 'revisions' => json_encode($revisions, JSON_FORCE_OBJECT)];
        $delete = $this->post('delete', [5, 3], $fields);
        self::assertSame([303, '/templates/devices'], [$delete->getStatusCode(), $delete->headers->get('Location')]);
        $duplicate = $this->post('duplicate', [3, 5], $fields + ['title_format' => '<template_title> (copy)']);
        self::assertSame([303, '/templates/devices'], [$duplicate->getStatusCode(), $duplicate->headers->get('Location')]);
        $sync = $this->post('sync', [3, 5], $fields);
        self::assertSame([303, '/templates/devices'], [$sync->getStatusCode(), $sync->headers->get('Location')]);
        self::assertSame([['delete', 42, $revisions], ['duplicate', 42, $revisions, '<template_title> (copy)'], ['sync', 42, $revisions]], $this->writes);
        // One read for each confirmation shown before its write: the budget is two worker calls per action.
        self::assertSame(3, $this->reads);
    }

    public function testASyncThatCouldNotReachACollectorSaysSo(): void
    {
        $this->warnings = 2;
        $revisions = [3 => hash('sha256', '3')];
        $response = $this->post('sync', [3], ['selection' => '[3]', 'revisions' => json_encode($revisions, JSON_FORCE_OBJECT)]);
        self::assertSame(200, $response->getStatusCode());
        $page = (string) $response->getContent();
        self::assertStringContainsString('The devices were synchronized.', $page);
        self::assertStringContainsString('collectors that could not be reached (2). Run a full sync', $page);
        self::assertStringContainsString('href="/templates/devices"', $page);
        self::assertCount(1, $this->writes);
    }

    public function testAMalformedOrForeignSubmissionWritesNothing(): void
    {
        $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
        $cases = [
            'selection of another list' => ['selection' => '[3,4]', 'revisions' => $revisions],
            'selection not JSON' => ['selection' => 'x', 'revisions' => $revisions],
            'revisions for other ids' => ['selection' => '[3]', 'revisions' => json_encode([4 => hash('sha256', '4')], JSON_FORCE_OBJECT)],
            'revisions not JSON' => ['selection' => '[3]', 'revisions' => 'x'],
            'revisions not hashes' => ['selection' => '[3]', 'revisions' => json_encode([3 => 'stale'], JSON_FORCE_OBJECT)],
            'nested revisions' => ['selection' => '[3]', 'revisions' => json_encode([3 => [1]], JSON_FORCE_OBJECT)],
            'revision not text' => ['selection' => '[3]', 'revisions' => '{"3":7}'],
            'extra field' => ['selection' => '[3]', 'revisions' => $revisions, 'extra' => '1'],
            'no token' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => null],
            'wrong token' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => 'forged'],
        ];
        foreach (['delete', 'duplicate', 'sync'] as $operation) {
            foreach ($cases as $name => $fields) {
                $response = $this->post($operation, [3], $fields + ($operation === 'duplicate' ? ['title_format' => 'x'] : []));
                self::assertSame(422, $response->getStatusCode(), $operation . ' ' . $name);
            }
        }
        self::assertSame([], $this->writes);
    }

    public function testRefusalsAreMappedToTheirStatus(): void
    {
        $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
        $fields = ['selection' => '[3]', 'revisions' => $revisions];
        $cases = [
            'stale' => [new DeviceTemplateConflict(), 409, 'The selected Device Templates changed since you opened this page. Reload before retrying.'],
            'gone' => [new DeviceTemplateNotFound('x'), 404, 'One or more selected Device Templates no longer exist.'],
            'denied at write time' => [new InventoryAccessDenied(false), 403, 'Access denied.'],
            'unauthenticated at write time' => [new InventoryAccessDenied(true), 401, 'Access denied.'],
            'unknown selection' => [new \InvalidArgumentException('x'), 422, 'Invalid Device Template selection.'],
        ];
        foreach (['delete', 'duplicate', 'sync'] as $operation) {
            foreach ($cases as $name => [$failure, $status, $message]) {
                $this->failure = $failure;
                $response = $this->post($operation, [3], $fields + ($operation === 'duplicate' ? ['title_format' => 'x'] : []));
                self::assertSame($status, $response->getStatusCode(), $operation . ' ' . $name);
                self::assertStringContainsString($message, (string) $response->getContent(), $operation . ' ' . $name);
            }
            $this->failure = new \RuntimeException('SQLSTATE[HY000] secret host');
            $uncertain = $this->post($operation, [3], $fields + ($operation === 'duplicate' ? ['title_format' => 'x'] : []));
            self::assertSame(502, $uncertain->getStatusCode(), $operation);
            self::assertStringContainsString('outcome is uncertain', (string) $uncertain->getContent());
            self::assertStringNotContainsString('secret', (string) $uncertain->getContent());
        }
        // A refused title format is shown against its field and the form stays open.
        $this->failure = new DeviceTemplateRejected('Each new name may have at most %count% characters.', ['%count%' => '100'], 'title_format');
        $rejected = $this->post('duplicate', [3], $fields + ['title_format' => str_repeat('x', 200)]);
        self::assertSame(422, $rejected->getStatusCode());
        self::assertStringContainsString('Each new name may have at most 100 characters.', (string) $rejected->getContent());
        // A refusal that names no field of this form is shown on the form.
        $this->failure = new DeviceTemplateRejected('Device Templates in use cannot be Deleted.  In use is defined as being referenced by a Device.');
        $inUse = $this->post('delete', [3], $fields);
        self::assertSame(422, $inUse->getStatusCode());
        self::assertStringContainsString('cannot be Deleted', (string) $inUse->getContent());
        $this->failure = new DeviceTemplateRejected('Enter a value.', [], 'name');
        self::assertStringContainsString('Enter a value.', (string) $this->post('delete', [3], $fields)->getContent());
        self::assertSame([], $this->writes);
    }

    public function testAnUnreachableMainDatabaseIsAControlledServiceUnavailable(): void
    {
        $this->readFailure = new \RuntimeException('SQLSTATE[HY000] [2002] secret host');
        foreach (['delete', 'duplicate', 'sync'] as $operation) {
            $response = $this->get($operation, [3]);
            self::assertSame(503, $response->getStatusCode(), $operation);
            self::assertSame('30', $response->headers->get('Retry-After'), $operation);
            self::assertStringNotContainsString('secret', (string) $response->getContent(), $operation);
            self::assertSame(503, $this->post($operation, [3], ['selection' => '[3]', 'revisions' => '{}'])->getStatusCode(), $operation);
        }
        $this->readFailure = new InventoryAccessDenied(false);
        self::assertSame(403, $this->get('delete', [3])->getStatusCode());
        $this->readFailure = null;
        self::assertSame(404, $this->get('delete', [404])->getStatusCode());
        $this->accessFailure = new \RuntimeException('database down');
        self::assertSame(503, $this->get('delete', [3])->getStatusCode());
        $this->accessFailure = null;
        self::assertSame([], $this->writes);
    }

    public function testRedirectsStayBelowTheInstallationDirectory(): void
    {
        $revisions = json_encode([3 => hash('sha256', '3')], JSON_FORCE_OBJECT);
        $request = Request::create(
            '/cacti/app.php/templates/devices/actions/delete?ids[]=3',
            'POST',
            ['device_template_action' => ['selection' => '[3]', 'revisions' => $revisions, '_token' => 'csrf-token']],
            server: ['HTTP_ORIGIN' => 'http://localhost', 'SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php']
        );
        $response = $this->kernel->handle($request);

        self::assertSame([303, '/cacti/app.php/templates/devices'], [$response->getStatusCode(), $response->headers->get('Location')]);
        $page = (string) $this->kernel->handle(Request::create('/cacti/app.php/templates/devices/actions/delete?ids[]=3', server: ['SCRIPT_NAME' => '/cacti/app.php', 'SCRIPT_FILENAME' => '/var/www/cacti/app.php', 'PHP_SELF' => '/cacti/app.php']))->getContent();
        self::assertStringContainsString('action="/cacti/app.php/templates/devices/actions/delete?ids%5B0%5D=3"', $page);
        self::assertStringContainsString('href="/cacti/app.php/templates/devices"', $page);
    }

    public function testFrenchIsSelectedFromTheUserPreference(): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $preference = $this->createStub(LocalePreference::class);
        $preference->method('preferredLocale')->willReturn('fr-FR');
        $container->set(LocalePreference::class, $preference);
        foreach (['delete' => ['Supprimer des modèles d’équipement', 'Équipements qui l’utilisent : 2', 'Les modèles d’équipement utilisés ne peuvent pas être supprimés.', 'Annuler'], 'duplicate' => ['Dupliquer des modèles d’équipement', 'Format du titre'], 'sync' => ['Synchroniser les équipements']] as $operation => $texts) {
            $request = Request::create('/templates/devices/actions/' . $operation . '?ids[]=5', cookies: ['Cacti' => 'fixture']);
            $page = (string) $this->kernel->handle($request)->getContent();
            self::assertSame('fr', $request->getLocale(), $operation);
            self::assertStringContainsString('<html lang="fr">', $page, $operation);
            foreach ($texts as $text) {
                self::assertStringContainsString($text, $page, $operation . ' ' . $text);
            }
        }
        $denied = $this->kernel->handle(Request::create('/templates/devices/actions/delete', cookies: ['Cacti' => 'fixture']));
        self::assertSame('Sélectionnez au moins un modèle d’équipement.', $denied->getContent());
    }

    /** @param list<int> $ids */
    private function get(string $operation, array $ids): Response
    {
        return $this->kernel->handle(Request::create('/templates/devices/actions/' . $operation . '?' . http_build_query(['ids' => array_map('strval', $ids)])));
    }

    /**
     * @param list<int> $ids
     * @param array<string, mixed> $fields
     */
    private function post(string $operation, array $ids, array $fields): Response
    {
        $fields += ['_token' => 'csrf-token'];

        return $this->kernel->handle(Request::create('/templates/devices/actions/' . $operation . '?' . http_build_query(['ids' => array_map('strval', $ids)]), 'POST', ['device_template_action' => array_filter($fields, static fn($value): bool => $value !== null)], server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
