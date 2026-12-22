<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** What the User and User Group pages share: the request guard and the way they show a reason. */
final class IdentityAdminPagesTest extends TestCase
{
    private const string REVISION = '1111111111111111111111111111111111111111111111111111111111111111';

    private Kernel $kernel;
    /** @var list<string> the gateway writes that a request reached */
    private array $writes = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $container->set(ConsoleAccess::class, new class implements AuthenticatedSession, ConsoleAccess {
            public function consoleActor(): Actor
            {
                return new Actor(1, 'admin');
            }

            public function canManageDevices(Actor $actor): bool
            {
                return true;
            }
        });
        $realms = $this->createStub(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturn(true);
        $container->set(RealmAccessChecker::class, $realms);

        $shared = [
            'enabled' => true, 'graph_settings' => true, 'login_opts' => 1, 'revision' => self::REVISION, 'realm_sections' => [],
            'permission_items' => [['id' => 12, 'name' => 'Core', 'detail' => '', 'associated' => false, 'effective' => 'Restricted', 'reason' => 'Device <img src=x onerror=alert(1)>']],
            'has_next_items' => false, 'policy_column' => '', 'policy_value' => 1, 'setting_sections' => [],
        ];
        $selection = ['id' => 7, 'name' => 'Seven', 'revision' => self::REVISION];
        $user = $this->createStub(UserAdminGateway::class);
        $user->method('find')->willReturnCallback(static fn(int $actor, int $id, string $tab): array => ['id' => $id, 'current_tab' => $tab] + $shared + [
            'username' => 'operator', 'full_name' => '', 'email_address' => '', 'realm' => 0, 'locked' => false, 'has_password' => true, 'must_change_password' => false,
            'password_change' => true, 'show_tree' => true, 'show_list' => true, 'show_preview' => true, 'is_primary_admin' => false, 'is_template_account' => false, 'auth_realms' => [0 => 'Local'],
        ]);
        $user->method('select')->willReturn(['items' => [$selection], 'realms' => [0 => 'Local'], 'template_users' => [4 => 'guest']]);
        $group = $this->createStub(UserGroupGateway::class);
        $group->method('find')->willReturnCallback(static fn(int $actor, int $id, string $tab): array => ['id' => $id, 'current_tab' => $tab] + $shared + [
            'name' => 'Operators', 'description' => '', 'show_tree' => '1', 'show_list' => '1', 'show_preview' => '1',
        ]);
        $group->method('select')->willReturn([$selection]);
        foreach ([$user, $group] as $gateway) {
            $gateway->method('saveGeneral')->willReturnCallback(function (): int {
                $this->writes[] = 'saveGeneral';

                return 7;
            });
            foreach (['saveRealms', 'saveSettings', 'updatePolicy', 'changePermissions', 'apply'] as $write) {
                $gateway->method($write)->willReturnCallback(function () use ($write): ?array {
                    $this->writes[] = $write;

                    return $write === 'apply' ? [] : null;
                });
            }
        }
        $container->set(UserAdminGateway::class, $user);
        $container->set(UserGroupGateway::class, $group);

        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $pdo->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT)');
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $container->set(DatabaseConnection::class, $database);
        $container->set(LocalePreference::class, $this->createStub(LocalePreference::class));
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/']);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, int, string}> page with the form, target, fields, status without a token, write */
    public static function changes(): iterable
    {
        $general = ['revision' => self::REVISION, 'login_opts' => '1', 'show_tree' => '1', 'show_list' => '1', 'show_preview' => '1'];
        $section = ['revision' => self::REVISION, 'tab' => 'permsg'];
        foreach (['users' => ['username' => 'operator', 'realm' => '0'], 'user-groups' => ['name' => 'Operators', 'description' => '']] as $page => $own) {
            $base = '/administration/' . $page;
            yield $page . ' create' => [$base . '/new', $base . '/new', ['revision' => ''] + $own + $general, 422, 'saveGeneral'];
            yield $page . ' save' => [$base . '/7/edit', $base . '/7/edit', $own + $general, 422, 'saveGeneral'];
            yield $page . ' realms' => [$base . '/7/edit?tab=realms', $base . '/7/permissions', ['section' => 'realms', 'realms' => ['8']] + $section, 403, 'saveRealms'];
            yield $page . ' settings' => [$base . '/7/edit?tab=realms', $base . '/7/permissions', ['section' => 'settings', 'settings' => ['a' => 'b']] + $section, 403, 'saveSettings'];
            yield $page . ' policy' => [$base . '/7/edit?tab=realms', $base . '/7/permissions', ['section' => 'policy', 'policy_column' => 'policy_graphs', 'policy_value' => '2'] + $section, 403, 'updatePolicy'];
            foreach (['add', 'remove'] as $operation) {
                yield $page . ' ' . $operation => [$base . '/7/edit?tab=realms', $base . '/7/permissions', ['section' => 'items', 'perm_kind' => 'graphs', 'operation' => $operation, 'item_ids' => ['12']] + $section, 403, 'changePermissions'];
            }
            foreach (['delete', 'copy', 'enable', 'disable', ...($page === 'users' ? ['batch-copy'] : [])] as $operation) {
                yield $page . ' ' . $operation . ' selection' => [$base . '/actions/' . $operation . '?ids[]=7', $base . '/actions/' . $operation,
                    ['ids' => ['7'], 'revisions' => ['7' => self::REVISION], 'group_prefix' => 'Copied', 'new_username' => 'copied', 'new_realm' => '0'], 422, 'apply'];
            }
        }
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('changes')]
    public function testAChangeNeedsAPostWithTheTokenOfItsForm(string $form, string $target, array $fields, int $refused, string $write): void
    {
        $token = $this->token($form, $target);
        foreach (['missing' => [], 'array' => ['_token' => ['bad']], 'forged' => ['_token' => 'forged-token'], 'legacy field' => ['__csrf_magic' => $token]] as $case => $submitted) {
            self::assertSame($refused, $this->request('POST', $target, $submitted + $fields)->getStatusCode(), $case);
        }
        self::assertSame($refused, $this->request('POST', $target . '?_token=' . rawurlencode($token), $fields)->getStatusCode(), 'query string');
        foreach (['GET', 'HEAD', 'PUT', 'DELETE'] as $method) {
            // A form page still answers a read; nothing else is accepted.
            $status = $this->request($method, $target, ['_token' => $token] + $fields)->getStatusCode();
            $readable = in_array($method, ['GET', 'HEAD'], true) && !str_ends_with($target, '/permissions');
            $readable ? self::assertContains($status, [200, 400], $method) : self::assertSame(405, $status, $method);
        }
        self::assertSame([], $this->writes);

        self::assertSame(303, $this->request('POST', $target, ['_token' => $token] + $fields)->getStatusCode());
        self::assertSame([$write], $this->writes);
    }

    /** Device, template and group names reach the page inside the reason. */
    public function testTheReasonOfAPermissionIsShownAsText(): void
    {
        foreach (['users', 'user-groups'] as $page) {
            $html = (string) $this->request('GET', '/administration/' . $page . '/7/edit?tab=permsg')->getContent();
            self::assertStringContainsString('Device &lt;img src=x onerror=alert(1)&gt;', $html);
            self::assertStringNotContainsString('<img src=x', $html);
        }
    }

    /** @param array<string, mixed> $parameters */
    private function request(string $method, string $uri, array $parameters = []): Response
    {
        $server = ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test', 'HTTP_ORIGIN' => 'https://example.test', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];

        return $this->kernel->handle(Request::create('https://example.test' . $uri, $method, $parameters, [], [], $server));
    }

    private function token(string $page, string $action): string
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML((string) $this->request('GET', $page)->getContent(), LIBXML_NOERROR | LIBXML_NONET));
        $input = new \DOMXPath($document)->query('//form[@action="' . $action . '"]//input[@name="_token"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $input, $page);

        return $input->getAttribute('value');
    }

    public function testTheListsSortOnlyByAColumnTheyShow(): void
    {
        foreach ([ListScreen::Users, ListScreen::UserGroups] as $screen) {
            self::assertSame('name', ListFilters::fromQuery($screen, ['sort_column' => 'name'])->sortColumn);
            foreach (['password', 'name DESC', 'name, id', ''] as $column) {
                try {
                    ListFilters::fromQuery($screen, ['sort_column' => $column]);
                    self::fail('The list accepted the sort column: ' . $column);
                } catch (\InvalidArgumentException $exception) {
                    self::assertSame('Invalid list filters.', $exception->getMessage());
                }
            }
        }
    }
}
