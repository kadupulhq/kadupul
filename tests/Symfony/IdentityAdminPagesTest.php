<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\PageTokenVerifier;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Domain\SelectionPartlyChanged;
use Kadupul\IdentityAccess\Domain\UserAdminRejected;
use Kadupul\IdentityAccess\Domain\UserGroupRejected;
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
    private ?\Throwable $refusal = null;
    /** @var array<string, bool> what the page of an account finds instead of an ordinary one */
    private array $account = [];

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
        $selection = static fn(array $ids): array => array_map(static fn(int $id): array => ['id' => $id, 'name' => 'Name <' . $id . '>', 'revision' => self::REVISION], $ids);
        $user = $this->createStub(UserAdminGateway::class);
        $user->method('find')->willReturnCallback(fn(int $actor, int $id, string $tab): array => ['id' => $id, 'current_tab' => $tab] + $this->account + $shared + [
            'username' => 'operator', 'full_name' => '', 'email_address' => '', 'realm' => 0, 'locked' => false, 'has_password' => true, 'must_change_password' => false,
            'password_change' => true, 'show_tree' => true, 'show_list' => true, 'show_preview' => true, 'is_primary_admin' => false, 'is_template_account' => false, 'auth_realms' => [0 => 'Local'],
        ]);
        $user->method('select')->willReturnCallback(static fn(int $actor, string $operation, array $ids): array => ['items' => $selection($ids), 'realms' => [0 => 'Local'], 'template_users' => [4 => 'guest']]);
        $group = $this->createStub(UserGroupGateway::class);
        $group->method('find')->willReturnCallback(static fn(int $actor, int $id, string $tab): array => ['id' => $id, 'current_tab' => $tab] + $shared + [
            'name' => 'Operators', 'description' => '', 'show_tree' => '1', 'show_list' => '1', 'show_preview' => '1',
        ]);
        $group->method('select')->willReturnCallback(static fn(int $actor, string $operation, array $ids): array => $selection($ids));
        foreach ([$user, $group] as $gateway) {
            $gateway->method('saveGeneral')->willReturnCallback(function (): int {
                $this->writes[] = 'saveGeneral';

                return 7;
            });
            $gateway->method('submitPluginForm')->willReturnCallback(function (int $actor, int $id, array $query, array $post): void {
                $this->writes[] = [$actor, $id, $query, $post];
                if ($this->refusal !== null) {
                    throw $this->refusal;
                }
            });
            foreach (['saveRealms', 'saveSettings', 'updatePolicy', 'changePermissions', 'apply'] as $write) {
                $gateway->method($write)->willReturnCallback(function () use ($write): ?array {
                    $this->writes[] = $write;
                    if ($this->refusal !== null) {
                        throw $this->refusal;
                    }

                    return $write === 'apply' ? [] : null;
                });
            }
        }
        $container->set(UserAdminGateway::class, $user);
        $container->set(UserGroupGateway::class, $group);
        $tokens = $this->createStub(PageTokenVerifier::class);
        $tokens->method('isValid')->willReturnCallback(static fn(string $token, bool $https): bool => $https && $token === 'page-token');
        $container->set(PageTokenVerifier::class, $tokens);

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

    /** The operator learns which records a stopped action had changed, and cannot send the old selection again. */
    public function testAStoppedBulkActionNamesWhatItDid(): void
    {
        foreach (['/administration/users' => new UserAdminRejected('Invalid User selection.'), '/administration/user-groups' => new UserGroupRejected('Invalid User Group selection.')] as $base => $rejection) {
            $target = $base . '/actions/disable';
            $post = ['_token' => $this->token($target . '?ids[]=7&ids[]=8&ids[]=9', $target), 'ids' => ['7', '8', '9'], 'revisions' => array_fill_keys([7, 8, 9], self::REVISION)];
            $skipped = [['id' => 7, 'name' => 'Name <7>', 'message' => 'Kept <b>.']];
            foreach ([[new \RuntimeException('private detail'), 502, 'The action stopped before it was complete.'], [$rejection, 422, $rejection->getMessage()]] as [$reason, $status, $message]) {
                $this->refusal = new SelectionPartlyChanged([8], $skipped, $reason);
                $answer = $this->request('POST', $target, $post);
                $html = (string) $answer->getContent();
                self::assertSame($status, $answer->getStatusCode());
                self::assertStringContainsString($message, $html);
                self::assertStringNotContainsString('private detail', $html);
                self::assertStringNotContainsString('name="revisions[', $html);
                $text = trim((string) preg_replace('/\s+/', ' ', strip_tags(substr($html, (int) strpos($html, '<p>Done:')))));
                self::assertStringStartsWith('Done: Name &lt;8&gt; (#8) Not done: Name &lt;7&gt; (#7): Kept &lt;b&gt;. Name &lt;9&gt; (#9) Back to', $text);
            }

            // Without a report of what it did, the outcome stays open and the page as it was.
            $this->refusal = new \RuntimeException('private detail');
            $answer = $this->request('POST', $target, $post);
            self::assertSame(502, $answer->getStatusCode());
            self::assertStringContainsString('Action outcome is uncertain.', (string) $answer->getContent());
            self::assertStringNotContainsString('Done:', (string) $answer->getContent());
        }
    }

    /** @return iterable<string, array{string, string}> page, one of its built-in forms */
    public static function legacyPages(): iterable
    {
        yield 'users' => ['/administration/users', 'save_component_user'];
        yield 'user groups' => ['/administration/user-groups', 'save_component_group'];
    }

    /** Only a plugin's own form goes on to the save hook, with the page token of the session. */
    #[DataProvider('legacyPages')]
    public function testAPluginsOwnFormIsForwardedWithThePageToken(string $page, string $builtIn): void
    {
        $target = $page . '/legacy?tab=probe';
        $form = ['action' => 'save', 'id' => '7', 'probe' => ['a' => 'on']];
        $token = ['__csrf_magic' => 'page-token'];
        foreach ([$builtIn, 'save_component_realm_perms', 'save_component_graph_settings', 'update_policy'] as $own) {
            self::assertSame(409, $this->request('POST', $target, [$own => '1'] + $form + $token)->getStatusCode(), $own);
        }
        self::assertSame(409, $this->request('POST', $target, ['action' => 'actions'] + $form + $token)->getStatusCode());
        foreach (['missing' => [], 'array' => ['__csrf_magic' => ['page-token']], 'forged' => ['__csrf_magic' => 'forged'], 'other field' => ['_token' => 'page-token']] as $case => $submitted) {
            self::assertSame(403, $this->request('POST', $target, $submitted + $form)->getStatusCode(), $case);
        }
        self::assertSame(403, $this->request('POST', $target . '&__csrf_magic=page-token', $form)->getStatusCode(), 'query string');
        foreach (['id' => '7 OR 1', 'probe' => "\xff", 'action' => 'save', 'large' => str_repeat('a', 100_000)] as $field => $value) {
            self::assertSame($field === 'action' ? 303 : 400, $this->request('POST', $target, [$field => $value] + $form + $token)->getStatusCode(), $field);
        }
        self::assertSame([[1, 7, ['tab' => 'probe'], $form]], $this->writes);

        self::assertSame($page . '/7/edit', $this->request('POST', $target, $form + ['_csrf_token' => 'page-token'])->headers->get('Location'));
        self::assertSame($page . '/new', $this->request('POST', $target, ['id' => ''] + $form + $token)->headers->get('Location'));
        self::assertSame($form, $this->writes[1][3]);
        foreach ([422 => new UserAdminRejected('Invalid User submission.'), 502 => new \RuntimeException('failed')] as $status => $this->refusal) {
            self::assertSame($status, $this->request('POST', $target, $form + $token)->getStatusCode());
        }
    }

    /** A browser does not submit a disabled box, so the page would clear a lock of the primary administrator that it shows in one. */
    public function testTheLockOfThePrimaryAdministratorCanBeClearedButNotSet(): void
    {
        foreach ([[false, false], [false, true], [true, true], [true, false]] as [$primary, $locked]) {
            $this->account = ['is_primary_admin' => $primary, 'locked' => $locked];
            $document = new \DOMDocument();
            self::assertTrue($document->loadHTML((string) $this->request('GET', '/administration/users/7/edit')->getContent(), LIBXML_NOERROR | LIBXML_NONET));
            $box = new \DOMXPath($document)->query('//input[@name="locked"]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $box);
            self::assertSame([$locked, $primary && !$locked], [$box->hasAttribute('checked'), $box->hasAttribute('disabled')]);
        }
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

    /** The search of a permission grid comes back as it was typed, for the record and tab it belongs to. */
    public function testTheSearchOfAPermissionGridIsShownAsText(): void
    {
        $search = "\"'><img src=x onerror=alert(1)> A &amp; B `";
        foreach (['users', 'user-groups'] as $page) {
            $document = new \DOMDocument();
            self::assertTrue($document->loadHTML((string) $this->request('GET', '/administration/' . $page . '/7/edit?tab=permsg&filter=' . rawurlencode($search))->getContent(), LIBXML_NOERROR | LIBXML_NONET));
            $xpath = new \DOMXPath($document);
            self::assertSame(0, $xpath->query('//img[@onerror]')->length);
            $input = $xpath->query('//form[@method="get"]//input[@name="filter"]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $input);
            self::assertSame($search, $input->getAttribute('value'));
            self::assertSame('permsg', $xpath->query('//form[@method="get"]//input[@name="tab"]')->item(0)?->getAttribute('value'));
            self::assertSame(1, $xpath->query('//label[@for="' . $input->getAttribute('id') . '"]')->length);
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
