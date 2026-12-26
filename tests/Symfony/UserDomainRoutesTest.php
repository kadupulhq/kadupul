<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Application\Port\UserDomainStore;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Domain\UserDomainRejected;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalUserDomainStore;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Tests\Fixtures\UserDomainRecords;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

abstract class UserDomainRoutesFixture extends TestCase
{
    use UserDomainRecords;

    protected Kernel $kernel;

    protected Connection $db;

    protected ?Actor $actor;

    protected bool $directRealm1 = true;

    protected bool $groupOnlyRealm1 = false;

    protected ?string $preferredLocale = null;

    /** How often the session still names the administrator; one read admits the request, the next is the page's own. */
    protected int $actorReads = PHP_INT_MAX;

    /** @var (\Closure(string): void)|null what happens just before the store reads ("find", "select") or writes ("save", "apply") */
    protected ?\Closure $interference = null;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'admin');

        $this->db = $this->userDomainDatabase();

        $console = new class (fn(): ?Actor => $this->actorReads-- > 0 ? $this->actor : null) implements AuthenticatedSession, ConsoleAccess {
            /** @param \Closure(): ?Actor $actor */
            public function __construct(private readonly \Closure $actor) {}

            public function consoleActor(): ?Actor
            {
                return ($this->actor)();
            }

            public function canManageDevices(Actor $actor): bool
            {
                return true;
            }
        };
        $container->set(ConsoleAccess::class, $console);

        $realms = $this->createMock(RealmAccessChecker::class);
        $realms->method('hasRealm')->willReturnCallback(function (int $actorId, int $realm, bool $includeGroups = true): bool {
            if ($actorId !== 42) {
                return false;
            }
            if ($realm === 8) {
                return true;
            }
            if ($realm === 1) {
                return $this->directRealm1 || ($includeGroups && $this->groupOnlyRealm1);
            }

            return false;
        });
        $container->set(RealmAccessChecker::class, $realms);

        $audit = $this->createStub(AuditTrail::class);
        $store = new DbalUserDomainStore($this->db, $audit);
        $interrupted = $this->createStub(UserDomainStore::class);
        foreach (['find', 'select', 'save', 'apply'] as $method) {
            $interrupted->method($method)->willReturnCallback(function (mixed ...$arguments) use ($store, $method): mixed {
                if ($this->interference !== null) {
                    ($this->interference)($method);
                }

                return $store->{$method}(...$arguments);
            });
        }
        $container->set(UserDomainStore::class, $interrupted);

        $localePdo = new \PDO('sqlite::memory:');
        $localePdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $localePdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $localePdo->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT)');
        $localePdo->exec("INSERT INTO settings VALUES ('i18n_language_support', '1'), ('i18n_default_language', 'en-US')");
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($localePdo);
        $container->set(DatabaseConnection::class, $database);

        $localePref = $this->createStub(LocalePreference::class);
        $localePref->method('preferredLocale')->willReturnCallback(fn(): ?string => $this->preferredLocale);
        $container->set(LocalePreference::class, $localePref);

        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/']);
        $container->set(LegacyConfiguration::class, $configuration);
    }

    protected function tearDown(): void
    {
        $this->db->close();
        $this->kernel->shutdown();
    }

    /** @return iterable<string, array{int, string, bool, string}> domain (0 for a new one), typed password, clear, stored password */
    public static function searchPasswords(): iterable
    {
        yield 'a blank password keeps the stored one' => [3, '', false, 'stored-bind-example'];
        yield 'a typed password replaces the stored one' => [3, 'replacement', false, 'replacement'];
        yield 'clearing removes the stored one' => [3, '', true, ''];
        yield 'clearing wins over a typed password' => [3, 'typed', true, ''];
        yield 'a new domain without a password stores an empty one' => [0, '', false, ''];
    }

    /** @return iterable<string, array{string, string}> page with the form, its form name */
    public static function changes(): iterable
    {
        yield 'create' => ['/administration/domains/new', 'user_domain_edit'];
        yield 'save' => ['/administration/domains/3/edit', 'user_domain_edit'];
        foreach (['delete', 'disable', 'enable', 'make-default', 'duplicate'] as $operation) {
            yield $operation => ['/administration/domains/actions/' . $operation . '?ids[]=3', 'user_domain_action'];
        }
    }

    /** @return iterable<string, array{string, string, string, int, string}> page with the form, its form name, change made meanwhile, status, message */
    public static function overtakenChanges(): iterable
    {
        foreach (self::changes() as $change => [$page, $form]) {
            [$selected, $missing, $save] = $form === 'user_domain_action'
                ? ['One or more selected User Domains', 'One or more selected User Domains no longer exist.', 'Action']
                : ['The User Domain', 'User Domain not found.', 'Save'];
            if ($change !== 'create') {
                yield $change . ' of a changed domain' => [$page, $form, "UPDATE user_domains_ldap SET server = 'other.example.test' WHERE domain_id = 3", 409, $selected . ' changed since you opened this page. Reload before retrying.'];
                yield $change . ' of a deleted domain' => [$page, $form, 'DELETE FROM user_domains WHERE domain_id = 3', 404, $missing];
            }
            yield $change . ' after a revocation' => [$page, $form, 'DELETE FROM user_auth_realm WHERE realm_id = 1', 403, 'Access denied.'];
            yield $change . ' in a database that fails' => [$page, $form, 'DROP TABLE user_auth_realm', 502, $save . ' outcome is uncertain. Reload before retrying.'];
        }
    }

    /** @return iterable<string, array{string, int, string}> address, status, message */
    public static function malformedLinks(): iterable
    {
        yield 'id out of range' => ['/administration/domains/2147483648/edit', 404, 'User Domain not found.'];
        yield 'saved' => ['/administration/domains/new?saved[]=1', 400, 'Invalid User Domain request.'];
        $actions = '/administration/domains/actions/delete';
        yield 'no selection' => [$actions, 400, 'Select at least one User Domain.'];
        foreach (['ids[]=3 OR 1', 'ids[]=0', 'ids[]=2147483648', 'ids[a]=3', 'ids[][]=3', 'ids=3,x'] as $selection) {
            yield $selection => [$actions . '?' . $selection, 400, 'Invalid User Domain selection.'];
        }
        yield 'large selection' => [$actions . '?ids=' . implode(',', range(1, 101)), 400, 'Select up to 100 rows at a time.'];
        yield 'deleted domain' => [$actions . '?ids=3,99', 404, 'One or more selected User Domains no longer exist.'];
        yield 'old action type' => ['/administration/domains/legacy?action[]=edit', 400, 'Invalid User Domain link.'];
        yield 'old action by link' => ['/administration/domains/legacy?action=delete', 405, 'Open User Domains and use their current forms.'];
    }

    /** @return array<string, array<string, mixed>> the form of a page with a change to submit */
    protected function filledForm(string $page, string $form): array
    {
        $fields = $this->extractFormFields((string) $this->request('GET', $page)->getContent());
        self::assertIsArray($fields[$form]);
        if ($form === 'user_domain_edit') {
            $fields[$form]['domain_name'] = 'Changed';
            $fields[$form]['server'] = 'ldap.changed.test';
        } elseif (str_contains($page, 'duplicate')) {
            $fields[$form]['title_format'] = 'Copy';
        }

        return [$form => $fields[$form]];
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, string> $cookies
     * @param array<string, string> $server
     */
    protected function request(string $method, string $uri, array $parameters = [], array $cookies = [], array $server = []): Response
    {
        $server += ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test'];
        if ($method === 'POST') {
            $server += ['HTTP_ORIGIN' => 'https://example.test', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        }
        $request = Request::create('https://example.test' . $uri, $method, $parameters, $cookies, [], $server);

        return $this->kernel->handle($request);
    }

    /** @return array<string, mixed> */
    protected function extractFormFields(string $html): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        $nested = [];
        foreach ($xpath->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $form) as $control) {
            if (!$control instanceof \DOMElement || $control->hasAttribute('disabled')) {
                continue;
            }
            $name = $control->getAttribute('name');
            $tag = strtolower($control->tagName);
            if ($tag === 'input') {
                $type = strtolower($control->getAttribute('type'));
                if (in_array($type, ['submit', 'button', 'reset'], true)) {
                    continue;
                }
                if (($type === 'checkbox' || $type === 'radio') && !$control->hasAttribute('checked')) {
                    continue;
                }
                $val = $control->getAttribute('value');
            } elseif ($tag === 'select') {
                $selected = $xpath->query('.//option[@selected]', $control)->item(0) ?? $xpath->query('.//option', $control)->item(0);
                $val = $selected instanceof \DOMElement ? $selected->getAttribute('value') : '';
            } else {
                $val = $control->textContent;
            }
            $nested[] = rawurlencode($name) . '=' . rawurlencode($val);
        }
        parse_str(implode('&', $nested), $parsed);

        /** @var array<string, mixed> $parsed */
        return $parsed;
    }
}

pest()->extend(UserDomainRoutesFixture::class);

dataset('search passwords', UserDomainRoutesFixture::searchPasswords(...));

dataset('changes', UserDomainRoutesFixture::changes(...));

dataset('overtaken changes', UserDomainRoutesFixture::overtakenChanges(...));

dataset('malformed links', UserDomainRoutesFixture::malformedLinks(...));

test('authentication and direct only realm one are enforced', function (): void {
    $this->actor = null;
    expect($this->request('GET', '/administration/domains/new')->getStatusCode())->toBe(401);

    $this->actor = new Actor(42, 'admin');
    $this->directRealm1 = false;
    $this->groupOnlyRealm1 = true;
    expect($this->request('GET', '/administration/domains/new')->getStatusCode())->toBe(403);
    expect($this->request('GET', '/administration/domains/3/edit')->getStatusCode())->toBe(403);
    expect($this->request('GET', '/administration/domains/actions/delete?ids[]=3')->getStatusCode())->toBe(403);
});

test('create and edit preserve stored search password until explicitly cleared', function (): void {
    // Existing domain 3 never leaks its stored specific_password in HTML.
    $editPage = $this->request('GET', '/administration/domains/3/edit');
    expect($editPage->getStatusCode())->toBe(200);
    $html = (string) $editPage->getContent();
    self::assertStringNotContainsString(self::STORED_VALUE, $html);
    expect($html)->toContain('Corp &lt;LDAP&gt;');
    expect($html)->toContain('A search password is stored.');

    $fields = $this->extractFormFields($html);
    // Leave specific_password blank and specific_password_clear unchecked: stored secret is preserved.
    $fields['user_domain_edit']['domain_name'] = 'Corp Directory';
    $fields['user_domain_edit']['user_id'] = '7';
    $fields['user_domain_edit']['specific_password'] = '';
    unset($fields['user_domain_edit']['specific_password_clear']);

    $save = $this->request('POST', '/administration/domains/3/edit', $fields);
    expect($save->getStatusCode())->toBe(303);
    expect($save->headers->get('Location'))->toBe('/administration/domains/3/edit?saved=1');
    expect($this->db->fetchOne('SELECT specific_password FROM user_domains_ldap WHERE domain_id = 3'))->toBe(self::STORED_VALUE);
    // Selecting a template user disables that template account for direct sign-in.
    expect($this->db->fetchOne('SELECT enabled FROM user_auth WHERE id = 7'))->toBe('');

    // Stale revision is rejected with 409 Conflict.
    $conflict = $this->request('POST', '/administration/domains/3/edit', $fields);
    expect($conflict->getStatusCode())->toBe(409);

    // Reload and explicitly clear the stored search password.
    $reloaded = $this->request('GET', '/administration/domains/3/edit?saved=1');
    expect($reloaded->getStatusCode())->toBe(200);
    expect((string) $reloaded->getContent())->toContain('<div class="messageBox"><output>User Domain saved.</output></div>');
    $clearFields = $this->extractFormFields((string) $reloaded->getContent());
    $clearFields['user_domain_edit']['specific_password'] = '';
    $clearFields['user_domain_edit']['specific_password_clear'] = '1';

    $cleared = $this->request('POST', '/administration/domains/3/edit', $clearFields);
    expect($cleared->getStatusCode())->toBe(303);
    expect($this->db->fetchOne('SELECT specific_password FROM user_domains_ldap WHERE domain_id = 3'))->toBe('');

    // Create a brand new domain.
    $createPage = $this->request('GET', '/administration/domains/new');
    expect($createPage->getStatusCode())->toBe(200);
    $newFields = $this->extractFormFields((string) $createPage->getContent());
    $newFields['user_domain_edit']['domain_name'] = 'Branch AD';
    $newFields['user_domain_edit']['type'] = '2';
    $newFields['user_domain_edit']['server'] = 'ad.branch.example.test';
    $newFields['user_domain_edit']['specific_password'] = 'branch-bind-secret';

    $created = $this->request('POST', '/administration/domains/new', $newFields);
    expect($created->getStatusCode())->toBe(303);
    $newId = (int) $this->db->fetchOne("SELECT domain_id FROM user_domains WHERE domain_name = 'Branch AD'");
    expect($newId)->toBeGreaterThan(3);
    expect($this->db->fetchOne('SELECT specific_password FROM user_domains_ldap WHERE domain_id = ?', [$newId]))->toBe('branch-bind-secret');
});

test('the stored search password follows the form', function (int $domain, string $typed, bool $clear, string $stored): void {
    $path = $domain === 0 ? '/administration/domains/new' : "/administration/domains/$domain/edit";
    $fields = $this->extractFormFields((string) $this->request('GET', $path)->getContent());
    $fields['user_domain_edit']['domain_name'] = 'Directory';
    $fields['user_domain_edit']['server'] = 'ldap.example.test';
    $fields['user_domain_edit']['specific_password'] = $typed;
    if ($clear) {
        $fields['user_domain_edit']['specific_password_clear'] = '1';
    }

    expect($this->request('POST', $path, $fields)->getStatusCode())->toBe(303);
    expect($this->db->fetchOne("SELECT specific_password FROM user_domains_ldap INNER JOIN user_domains USING (domain_id) WHERE domain_name = 'Directory'"))->toBe($stored);
})->with('search passwords');

test('validation and missing domain errors', function (): void {
    expect($this->request('GET', '/administration/domains/999/edit')->getStatusCode())->toBe(404);

    $createPage = $this->request('GET', '/administration/domains/new');
    $fields = $this->extractFormFields((string) $createPage->getContent());
    // Domain name > 20 chars violates user_domains.domain_name varchar(20).
    $fields['user_domain_edit']['domain_name'] = 'TwentyOneCharsDomain!';
    $fields['user_domain_edit']['server'] = 'ldap.example.test';
    $invalid = $this->request('POST', '/administration/domains/new', $fields);
    expect($invalid->getStatusCode())->toBe(422);

    // TLS encryption with protocol version 2 is rejected.
    $fields['user_domain_edit']['domain_name'] = 'ValidName';
    $fields['user_domain_edit']['proto_version'] = '2';
    $fields['user_domain_edit']['encryption'] = '2';
    $tlsInvalid = $this->request('POST', '/administration/domains/new', $fields);
    expect($tlsInvalid->getStatusCode())->toBe(422);
});

test('bulk actions enable disable make default duplicate and delete', function (): void {
    // Make Default rejects multiple domains.
    expect($this->request('GET', '/administration/domains/actions/make-default?ids[]=3&ids[]=4')->getStatusCode())->toBe(400);

    // Make domain 4 default.
    $defaultConfirm = $this->request('GET', '/administration/domains/actions/make-default?ids[]=4');
    expect($defaultConfirm->getStatusCode())->toBe(200);
    $defaultFields = $this->extractFormFields((string) $defaultConfirm->getContent());
    $defaultPost = $this->request('POST', '/administration/domains/actions/make-default', $defaultFields);
    expect($defaultPost->getStatusCode())->toBe(303);
    expect((int) $this->db->fetchOne('SELECT defdomain FROM user_domains WHERE domain_id = 3'))->toBe(0);
    expect((int) $this->db->fetchOne('SELECT defdomain FROM user_domains WHERE domain_id = 4'))->toBe(1);

    // Disable domain 3, then re-enable it.
    $disableConfirm = $this->request('GET', '/administration/domains/actions/disable?ids[]=3');
    expect($disableConfirm->getStatusCode())->toBe(200);
    expect($this->request('POST', '/administration/domains/actions/disable', $this->extractFormFields((string) $disableConfirm->getContent()))->getStatusCode())->toBe(303);
    expect($this->db->fetchOne('SELECT enabled FROM user_domains WHERE domain_id = 3'))->toBe('');

    $enableConfirm = $this->request('GET', '/administration/domains/actions/enable?ids[]=3');
    expect($enableConfirm->getStatusCode())->toBe(200);
    expect($this->request('POST', '/administration/domains/actions/enable', $this->extractFormFields((string) $enableConfirm->getContent()))->getStatusCode())->toBe(303);
    expect($this->db->fetchOne('SELECT enabled FROM user_domains WHERE domain_id = 3'))->toBe('on');

    // Duplicate domain 4 with short title format <= 20 chars.
    $dupConfirm = $this->request('GET', '/administration/domains/actions/duplicate?ids[]=4');
    expect($dupConfirm->getStatusCode())->toBe(200);
    $dupFields = $this->extractFormFields((string) $dupConfirm->getContent());
    $dupFields['user_domain_action']['title_format'] = '<domain_title> Copy';
    expect($this->request('POST', '/administration/domains/actions/duplicate', $dupFields)->getStatusCode())->toBe(303);
    $copyId = (int) $this->db->fetchOne("SELECT domain_id FROM user_domains WHERE domain_name = 'Lab Copy'");
    expect($copyId)->toBeGreaterThan(4);

    // Delete the duplicated domain.
    $delConfirm = $this->request('GET', '/administration/domains/actions/delete?ids[]=' . $copyId);
    expect($delConfirm->getStatusCode())->toBe(200);
    expect($this->request('POST', '/administration/domains/actions/delete', $this->extractFormFields((string) $delConfirm->getContent()))->getStatusCode())->toBe(303);
    expect($this->db->fetchOne('SELECT domain_id FROM user_domains WHERE domain_id = ?', [$copyId]))->toBeFalse();
    expect($this->db->fetchOne('SELECT domain_id FROM user_domains_ldap WHERE domain_id = ?', [$copyId]))->toBeFalse();
});

test('a change needs an administrator and the token of its form', function (string $page, string $form): void {
    if (preg_match('~/(enable|make-default)\?~', $page) === 1) {
        $this->db->executeStatement("UPDATE user_domains SET enabled = '', defdomain = 0 WHERE domain_id = 3");
    }
    $fields = $this->filledForm($page, $form);
    $before = $this->userDomainRecords($this->db);
    foreach (['missing' => null, 'array' => [$fields[$form]['_token']], 'forged' => 'forged-token'] as $case => $token) {
        $answer = $this->request('POST', $page, [$form => array_replace($fields[$form], ['_token' => $token])]);
        expect($answer->getStatusCode())->toBe(422, $case);
    }
    $foreign = $this->request('POST', $page, $fields, [], ['HTTP_ORIGIN' => 'https://other.example.test', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);
    expect($foreign->getStatusCode())->toBe(422, 'form of another site');
    $extra = $this->request('POST', $page, [$form => $fields[$form] + ['defdomain' => '1']]);
    expect($extra->getStatusCode())->toBe(422, 'unexpected field');
    expect((string) $extra->getContent())->toContain('Unexpected fields were submitted.');

    $this->directRealm1 = false;
    expect($this->request('POST', $page, $fields)->getStatusCode())->toBe(403, 'realm revoked');
    $this->directRealm1 = true;
    // The session ends before the request, or after it was admitted.
    foreach ([0 => 'Authentication required.', 1 => 'Access denied.'] as $this->actorReads => $message) {
        $answer = $this->request('POST', $page, $fields);
        expect([$answer->getStatusCode(), $answer->getContent()])->toBe([401, $message]);
    }
    expect($this->userDomainRecords($this->db))->toBe($before);

    $this->actorReads = PHP_INT_MAX;
    expect($this->request('POST', $page, $fields)->getStatusCode())->toBe(303);
    self::assertNotSame($before, $this->userDomainRecords($this->db));
})->with('changes');

/** What another administrator did between the reading of the page and the write decides the answer. */
test('a write that no longer applies is refused', function (string $page, string $form, string $statement, int $status, string $message): void {
    $fields = $this->filledForm($page, $form);
    $meanwhile = [];
    $this->interference = function (string $method) use ($statement, &$meanwhile): void {
        if (in_array($method, ['save', 'apply'], true)) {
            $this->db->executeStatement($statement);
            $meanwhile = $this->userDomainRecords($this->db);
        }
    };
    $answer = $this->request('POST', $page, $fields);
    expect($answer->getStatusCode())->toBe($status);
    expect((string) $answer->getContent())->toContain($message);
    self::assertStringNotContainsString('user_auth_realm', (string) $answer->getContent());
    self::assertNotSame([], $meanwhile, 'the request reached the write');
    expect($this->userDomainRecords($this->db))->toBe($meanwhile);
})->with('overtaken changes');

test('records that cannot be read are neither shown nor changed', function (): void {
    $fields = [];
    foreach (self::changes() as [$page, $form]) {
        $fields[$page] = $this->filledForm($page, $form);
    }
    $before = $this->userDomainRecords($this->db);
    $this->interference = static fn(string $method) => throw new \RuntimeException('private detail');
    foreach ($fields as $page => $submitted) {
        foreach (['GET', 'POST'] as $method) {
            $answer = $this->request($method, $page, $method === 'POST' ? $submitted : []);
            expect([$answer->getStatusCode(), $answer->headers->get('Retry-After')])->toBe([503, '30']);
            expect($answer->getContent())->toBe(str_contains($page, 'actions') ? 'Unable to load User Domains. Reload before retrying.' : 'Unable to load the User Domain. Reload before retrying.');
        }
    }
    $this->interference = static fn(string $method) => throw new UserDomainRejected('Select up to %count% rows at a time.', null, ['%count%' => 9]);
    $answer = $this->request('GET', '/administration/domains/actions/delete?ids[]=3');
    expect([$answer->getStatusCode(), $answer->getContent()])->toBe([400, 'Select up to 9 rows at a time.']);
    expect($this->userDomainRecords($this->db))->toBe($before);
});

test('a malformed link is refused', function (string $uri, int $status, string $message): void {
    $answer = $this->request('GET', $uri);
    expect([$answer->getStatusCode(), $answer->getContent()])->toBe([$status, $message]);
    expect($answer->headers->get('Allow'))->toBe($status === 405 ? 'GET, HEAD' : null);
})->with('malformed links');

/** A form without a usable revision cannot show which record it was opened for. */
test('a form without its revision changes nothing', function (): void {
    $before = $this->userDomainRecords($this->db);
    $edit = '/administration/domains/3/edit';
    $delete = '/administration/domains/actions/delete?ids[]=3';
    foreach ([null, '', 'x', ['x']] as $revision) {
        $fields = $this->filledForm($edit, 'user_domain_edit');
        $fields['user_domain_edit']['revision'] = $revision;
        expect($this->request('POST', $edit, $fields)->getStatusCode())->toBe(422);
    }
    foreach ([null, '', 'x', '[]', '{"3":"x"}', '{"4":"' . str_repeat('a', 64) . '"}', ['3' => str_repeat('a', 64)]] as $revisions) {
        $fields = $this->filledForm($delete, 'user_domain_action');
        $fields['user_domain_action']['revisions'] = $revisions;
        $answer = $this->request('POST', $delete, $fields);
        expect($answer->getStatusCode())->toBe(422);
        expect((string) $answer->getContent())->toContain('Invalid User Domain selection.');
    }
    expect($this->userDomainRecords($this->db))->toBe($before);

    // The session may also end while an old link is followed.
    $this->actorReads = 1;
    expect($this->request('GET', '/administration/domains/legacy?action=edit&domain_id=3')->getStatusCode())->toBe(401);
});

test('legacy redirects expired posts and french locale', function (): void {
    $listRedirect = $this->request('GET', '/administration/domains/legacy');
    expect($listRedirect->getStatusCode())->toBe(302);
    expect($listRedirect->headers->get('Location'))->toBe('/administration/domains');

    $createRedirect = $this->request('GET', '/administration/domains/legacy?action=edit');
    expect($createRedirect->getStatusCode())->toBe(302);
    expect($createRedirect->headers->get('Location'))->toBe('/administration/domains/new');

    $editRedirect = $this->request('GET', '/administration/domains/legacy?action=edit&domain_id=3');
    expect($editRedirect->getStatusCode())->toBe(302);
    expect($editRedirect->headers->get('Location'))->toBe('/administration/domains/3/edit');

    expect($this->request('GET', '/administration/domains/legacy?action=edit&domain_id=abc')->getStatusCode())->toBe(400);
    expect($this->request('GET', '/administration/domains/3/edit?saved[]=1')->getStatusCode())->toBe(400);
    expect($this->request('POST', '/administration/domains/legacy', ['action' => 'save'])->getStatusCode())->toBe(409);

    // Revoking direct Realm 1 on main_connection mid-flight must be caught inside DbalUserDomainStore's transaction.
    $editPage = $this->request('GET', '/administration/domains/3/edit');
    expect($editPage->getStatusCode())->toBe(200);
    $payload = $this->extractFormFields((string) $editPage->getContent());
    $this->db->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 1');
    expect($this->request('POST', '/administration/domains/3/edit', $payload)->getStatusCode())->toBe(403);
    $this->db->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 1]);

    $this->preferredLocale = 'fr-FR';
    $frResponse = $this->request('GET', '/administration/domains/new', [], ['Cacti' => 'test-session-cookie-value-123456']);
    expect($frResponse->getStatusCode())->toBe(200);
    expect((string) $frResponse->getContent())->toContain('Domaine utilisateur [nouveau]');
});
