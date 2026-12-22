<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Application\Port\DataTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataTemplateConflict;
use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateNotFound;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class DataTemplateRoutesTest extends TestCase
{
    private const string REVISION = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    private Kernel $kernel;
    private ?Actor $actor;
    private bool $denied = false;
    private bool $inUse = false;
    private bool $conflict = false;
    private int $usageCount = 0;
    /** Thrown by the editor's own permission check, after the route's realm check has passed. */
    private ?\Throwable $accessFailure = null;
    /** Thrown by the next gateway write. */
    private ?\Throwable $failure = null;
    /** @var array<int|string, string> */
    private array $profiles = ['1' => '5 Minute Collection', '2' => '1 Minute Collection'];
    /** @var array<int|string, string> */
    private array $inputs = ['2' => 'Get SNMP Data'];
    private bool $templateRemoved = false;
    private bool $secretField = true;
    /** @var list<mixed> the last argument of a bulk write */
    private array $written = [];
    /** @var list<array{int, DataTemplateEdit, ?string}> */
    private array $saves = [];
    /** @var list<string> */
    private array $operations = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');

        $console = new class (fn(): ?Actor => $this->actor) implements AuthenticatedSession, ConsoleAccess {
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
        $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => !$this->denied && $actor === 42 && in_array($realm, [8, 11], true));
        $container->set(RealmAccessChecker::class, $realms);

        $access = $this->createMock(DataTemplateAccess::class);
        $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
            $this->accessFailure !== null => throw $this->accessFailure,
            $this->actor === null => throw new DataTemplateAccessDenied(true),
            $this->denied => throw new DataTemplateAccessDenied(false),
            default => $this->actor,
        });
        $container->set(DataTemplateAccess::class, $access);

        $gateway = $this->createMock(DataTemplateEditorGateway::class);
        $gateway->method('find')->willReturnCallback(function (int $actorId, int $id, int $viewRrd): array {
            if ($id === 999) {
                throw new DataTemplateNotFound('Data Template not found.');
            }
            if ($viewRrd === 999) {
                throw new DataTemplateNotFound('Data Template item not found.');
            }

            return [
                'template' => $id === 0 || $this->templateRemoved ? null : ['id' => $id, 'name' => 'Interface - Traffic <in>'],
                'data_template_data_id' => $id === 0 ? 0 : 30,
                'data_template_rrd_id' => $id === 0 ? 0 : ($viewRrd > 0 ? $viewRrd : 70),
                'view_rrd' => $id === 0 ? 0 : ($viewRrd > 0 ? $viewRrd : 70),
                'in_use' => $this->inUse,
                'data_sources' => $this->inUse ? 3 : 0,
                'is_snmp_get' => false,
                'nonsystem_data_input_id' => 2,
                'data_input_name' => 'Get SNMP Data <script>',
                'has_output_field_selector' => true,
                'revision' => $id === 0 ? '' : self::REVISION,
                'rrd_tabs' => $id === 0 ? [] : [
                    ['id' => 70, 'name' => 'traffic_in'],
                    ['id' => 71, 'name' => 'traffic_out'],
                ],
                'values' => [
                    'data_input_id' => 2,
                    't_name' => false,
                    'name' => '|host_description| - Traffic',
                    't_active' => false,
                    'active' => true,
                    't_data_source_profile_id' => false,
                    'data_source_profile_id' => 1,
                    't_rrd_maximum' => false,
                    'rrd_maximum' => '|query_ifSpeed|',
                    't_rrd_minimum' => false,
                    'rrd_minimum' => '0',
                    't_data_source_type_id' => false,
                    'data_source_type_id' => 2,
                    't_data_source_name' => false,
                    'data_source_name' => 'traffic_in',
                    't_data_input_field_id' => false,
                    'data_input_field_id' => 5,
                ],
                'custom_fields' => $id === 0 ? [] : [
                    [
                        'id' => 101,
                        'data_name' => 'snmp_password',
                        'name' => 'SNMP Password',
                        'help' => 'SNMP v3 password',
                        'secret' => $this->secretField,
                        'has_stored_secret' => true,
                        'disabled' => false,
                        'override' => true,
                        'value' => 'TOP_SECRET_MUST_NEVER_RENDER',
                        'derived_hint' => false,
                    ],
                ],
                'choices' => [
                    'data_inputs' => $this->inputs,
                    'profiles' => ['1' => '5 Minute Collection'],
                    'source_types' => ['1' => 'GAUGE', '2' => 'COUNTER'],
                    'output_fields' => ['5' => 'octets - Octets'],
                ],
                'missing_output_warnings' => [],
            ];
        });
        $gateway->method('save')->willReturnCallback(function (int $actorId, int $id, DataTemplateEdit $edit, ?string $revision): array {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            if ($this->conflict) {
                throw new DataTemplateConflict();
            }
            $this->saves[] = [$id, $edit, $revision];

            return ['id' => $id > 0 ? $id : 12, 'rrd_id' => $id > 0 ? $edit->dataTemplateRrdId : 88];
        });
        $gateway->method('addRrdItem')->willReturnCallback(function (): int {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->operations[] = 'rrd_add';

            return 72;
        });
        $gateway->method('removeRrdItem')->willReturnCallback(function (): void {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->operations[] = 'rrd_remove';
        });
        $gateway->method('select')->willReturnCallback(fn(int $actorId, array $ids): array => in_array(999, $ids, true) ? throw new DataTemplateNotFound('gone') : [
            'templates' => array_map(fn(int $tid): array => [
                'id' => $tid,
                'name' => "Template $tid <tag>",
                'usage' => $this->usageCount,
                'revision' => self::REVISION,
            ], $ids),
            'profiles' => $this->profiles,
        ]);
        $gateway->method('delete')->willReturnCallback(function (): void {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->operations[] = 'delete';
        });
        $gateway->method('duplicate')->willReturnCallback(function (int $actorId, DataTemplateSelection $selection, string $titleFormat): array {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->operations[] = 'duplicate';
            $this->written[] = $titleFormat;

            return [101];
        });
        $gateway->method('changeProfile')->willReturnCallback(function (int $actorId, DataTemplateSelection $selection, int $profile): void {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->operations[] = 'change_profile';
            $this->written[] = $profile;
        });
        $container->set(DataTemplateEditorGateway::class, $gateway);
    }

    public function testLimitAndNameValidationRules(): void
    {
        $valid = DataTemplateEdit::fromArray([
            'template_name' => 'Traffic',
            'name' => '|host_description|',
            'data_source_profile_id' => 1,
            'rrd_minimum' => '-2.5',
            'rrd_maximum' => '|query_ifSpeed|',
            'data_source_type_id' => 1,
            'data_source_name' => 'traffic_in',
        ]);
        self::assertSame(['-2.5', '|query_ifSpeed|'], [$valid->rrdMinimum, $valid->rrdMaximum]);

        foreach ([
            ['rrd_minimum' => '5 x', 'rrd_maximum' => 'U'],
            ['rrd_minimum' => '0;x', 'rrd_maximum' => 'U'],
            ['rrd_minimum' => '|query_ifSpeed|', 'rrd_maximum' => 'U'],
            ['rrd_minimum' => '0', 'rrd_maximum' => '|query_ifHighSpeed|'],
            ['rrd_minimum' => '100', 'rrd_maximum' => '50'],
            ['rrd_minimum' => '0', 'rrd_maximum' => 'U', 'data_source_name' => 'bad name!'],
        ] as $invalid) {
            try {
                DataTemplateEdit::fromArray($invalid + [
                    'template_name' => 'Traffic',
                    'name' => 'Traffic',
                    'data_source_profile_id' => 1,
                    'data_source_type_id' => 1,
                    'data_source_name' => 'ds',
                ]);
                self::fail('Expected DataTemplateRejected for ' . json_encode($invalid));
            } catch (DataTemplateRejected) {
            }
        }
    }

    public function testEditorNeverEchoesSecretsAndEnforcesCsrfAndItemOperations(): void
    {
        $this->actor = null;
        self::assertSame(401, $this->get('/templates/data-sources/new')->getStatusCode());
        $this->actor = new Actor(42, 'operator');
        $this->denied = true;
        self::assertSame(403, $this->get('/templates/data-sources/new')->getStatusCode());
        $this->denied = false;

        $editPage = $this->get('/templates/data-sources/4/edit');
        self::assertSame(200, $editPage->getStatusCode());
        $html = (string) $editPage->getContent();
        self::assertStringContainsString('Interface - Traffic &lt;in&gt;', $html);
        self::assertStringNotContainsString('Interface - Traffic <in>', $html);
        self::assertStringNotContainsString('TOP_SECRET_MUST_NEVER_RENDER', $html);
        self::assertStringContainsString('A value is currently stored. Leave blank to keep it.', $html);

        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML($html));
        $xpath = new \DOMXPath($dom);
        self::assertSame(0, $xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length);
        $token = (string) $xpath->query('//input[@name="data_template_edit[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        $addToken = (string) $xpath->query('//input[@name="data_template_rrd_action[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        self::assertNotSame('', $token);
        self::assertNotSame('', $addToken);
        // The name of a removal link is its visible text followed by the item's.
        foreach (['70' => '1: traffic_in', '71' => '2: traffic_out'] as $item => $name) {
            $labels = explode(' ', $xpath->evaluate('string(//a[@href="/templates/data-sources/4/items/' . $item . '/remove"]/@aria-labelledby)'));
            self::assertSame(['Remove', $name], array_map(static fn(string $id): string => trim((string) $dom->getElementById($id)?->textContent), $labels));
        }

        $saveResponse = $this->post('/templates/data-sources/4/edit', [
            'data_template_edit' => [
                'template_name' => 'Updated Template',
                'name' => '|host_description| - Traffic',
                'data_input_id' => '2',
                'data_source_profile_id' => '1',
                'active' => '1',
                'data_source_name' => 'traffic_in',
                'rrd_minimum' => '0',
                'rrd_maximum' => '|query_ifSpeed|',
                'data_source_type_id' => '2',
                'data_input_field_id' => '5',
                't_custom_snmp_password' => '1',
                'custom_snmp_password' => '',
                'data_template_data_id' => '30',
                'data_template_rrd_id' => '70',
                'revision' => self::REVISION,
                '_token' => $token,
            ],
        ]);
        self::assertSame(303, $saveResponse->getStatusCode());
        self::assertSame('/templates/data-sources/4/edit?view_rrd=70&saved=1', $saveResponse->headers->get('Location'));
        self::assertCount(1, $this->saves);

        $addResponse = $this->post('/templates/data-sources/4/items/new', [
            'data_template_rrd_action' => [
                'revision' => self::REVISION,
                '_token' => $addToken,
            ],
        ]);
        self::assertSame(303, $addResponse->getStatusCode());
        self::assertSame('/templates/data-sources/4/edit?view_rrd=72&item=added', $addResponse->headers->get('Location'));

        $removeConfirm = $this->get('/templates/data-sources/4/items/71/remove');
        self::assertSame(200, $removeConfirm->getStatusCode());
        $removeDom = new \DOMDocument();
        self::assertTrue(@$removeDom->loadHTML((string) $removeConfirm->getContent()));
        $removeToken = (string) (new \DOMXPath($removeDom))->query('//input[@name="data_template_rrd_action[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        $removed = $this->post('/templates/data-sources/4/items/71/remove', [
            'data_template_rrd_action' => [
                'revision' => self::REVISION,
                '_token' => $removeToken,
            ],
        ]);
        self::assertSame(303, $removed->getStatusCode());
        self::assertSame('/templates/data-sources/4/edit?item=removed', $removed->headers->get('Location'));
        self::assertSame(['rrd_add', 'rrd_remove'], $this->operations);
    }

    public function testBulkActionsAndLegacyShimCompatibility(): void
    {
        $confirm = $this->get('/templates/data-sources/actions/delete?ids[]=4');
        self::assertSame(200, $confirm->getStatusCode());
        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $confirm->getContent()));
        $xpath = new \DOMXPath($dom);
        self::assertSame('Template 4 <tag> (References: 0)', $xpath->evaluate('string(//main//ul/li)'));
        self::assertStringContainsString('<li>Template 4 &lt;tag&gt;</li>', (string) $this->get('/templates/data-sources/actions/duplicate?ids[]=4')->getContent());
        $token = (string) $xpath->query('//input[@name="data_template_action[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        $selection = (string) $xpath->query('//input[@name="data_template_action[selection]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
        $revisions = (string) $xpath->query('//input[@name="data_template_action[revisions]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;

        $this->usageCount = 2;
        $blockedDelete = $this->post('/templates/data-sources/actions/delete?ids[]=4', [
            'data_template_action' => [
                'selection' => $selection,
                'revisions' => $revisions,
                '_token' => $token,
            ],
        ]);
        self::assertSame(422, $blockedDelete->getStatusCode());
        self::assertSame([], $this->operations);

        $this->usageCount = 0;
        $deleted = $this->post('/templates/data-sources/actions/delete?ids[]=4', [
            'data_template_action' => [
                'selection' => $selection,
                'revisions' => $revisions,
                '_token' => $token,
            ],
        ]);
        self::assertSame(303, $deleted->getStatusCode());
        self::assertSame('/templates/data-sources', $deleted->headers->get('Location'));
        self::assertSame(['delete'], $this->operations);

        // Legacy forwarding endpoint checks.
        self::assertSame(409, $this->post('/templates/data-sources/legacy', ['action' => 'actions'])->getStatusCode());
        self::assertSame(405, $this->get('/templates/data-sources/legacy?action=rrd_remove&id=71&data_template_id=4')->getStatusCode());
        self::assertSame('/templates/data-sources', $this->get('/templates/data-sources/legacy')->headers->get('Location'));
        self::assertSame('/templates/data-sources/new', $this->get('/templates/data-sources/legacy?action=template_edit')->headers->get('Location'));
        self::assertSame('/templates/data-sources/4/edit?view_rrd=71', $this->get('/templates/data-sources/legacy?action=template_edit&id=4&view_rrd=71')->headers->get('Location'));
    }

    /** @return iterable<string, array{string, string, array<string, string>}> the path, the form's name and the fields without the token */
    public static function changes(): iterable
    {
        $revision = ['revision' => self::REVISION];
        $template = [
            'template_name' => 'Updated Template',
            'name' => '|host_description| - Traffic',
            'data_input_id' => '2',
            'data_source_profile_id' => '1',
            'active' => '1',
            'data_source_name' => 'traffic_in',
            'rrd_minimum' => '0',
            'rrd_maximum' => '|query_ifSpeed|',
            'data_source_type_id' => '2',
            'data_input_field_id' => '5',
        ];
        yield 'create' => ['/templates/data-sources/new', 'data_template_edit', $template + ['data_template_data_id' => '0', 'data_template_rrd_id' => '0', 'revision' => '']];
        yield 'edit' => ['/templates/data-sources/4/edit', 'data_template_edit', $template + ['t_custom_snmp_password' => '1', 'custom_snmp_password' => '', 'data_template_data_id' => '30', 'data_template_rrd_id' => '70'] + $revision];
        yield 'item add' => ['/templates/data-sources/4/items/new', 'data_template_rrd_action', $revision];
        yield 'item remove' => ['/templates/data-sources/4/items/71/remove', 'data_template_rrd_action', $revision];
        yield 'bulk action' => ['/templates/data-sources/actions/delete?ids[]=4', 'data_template_action', [
            'selection' => '[4]',
            'revisions' => '{"4":"' . self::REVISION . '"}',
        ]];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('changes')]
    public function testAChangeWithAMissingOrWrongTokenIsRefused(string $path, string $form, array $fields): void
    {
        foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
            self::assertSame(422, $this->post($path, [$form => $fields + $token])->getStatusCode(), $case);
            self::assertSame(0, count($this->saves) + count($this->operations), $case);
        }
        // With its token the same request is a change, so the token alone was refused above.
        self::assertSame(303, $this->post($path, [$form => $fields + ['_token' => 'csrf-token']])->getStatusCode());
        self::assertSame(1, count($this->saves) + count($this->operations));
    }

    /** @return iterable<string, array{\Throwable, int}> */
    public static function editorRefusals(): iterable
    {
        yield 'session ended' => [new DataTemplateAccessDenied(true), 401];
        yield 'not permitted' => [new DataTemplateAccessDenied(false), 403];
        yield 'permission check unavailable' => [new \RuntimeException('private database detail'), 503];
    }

    #[DataProvider('editorRefusals')]
    public function testTheEditorsOwnPermissionCheckStopsEveryPage(\Throwable $refusal, int $status): void
    {
        $this->accessFailure = $refusal;

        foreach (self::changes() as $case => [$path, $form, $fields]) {
            $response = $this->post($path, [$form => $fields + ['_token' => 'csrf-token']]);
            self::assertSame($status, $response->getStatusCode(), $case);
            self::assertStringNotContainsString('private database detail', (string) $response->getContent(), $case);
        }
        self::assertSame(0, count($this->saves) + count($this->operations));
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function refusedRequests(): iterable
    {
        yield 'edit: unknown template' => ['/templates/data-sources/999/edit', 404, 'Data Template not found.'];
        yield 'edit: unknown item' => ['/templates/data-sources/4/edit?view_rrd=999', 404, 'Data Template item not found.'];
        yield 'edit: id beyond the column' => ['/templates/data-sources/16777216/edit', 404, 'Data Template not found.'];
        yield 'edit: item id not a number' => ['/templates/data-sources/4/edit?view_rrd=abc', 400, 'Invalid Data Template request.'];
        yield 'edit: item id beyond the column' => ['/templates/data-sources/4/edit?view_rrd=4294967296', 400, 'Invalid Data Template request.'];
        yield 'remove: id beyond the column' => ['/templates/data-sources/16777216/items/71/remove', 404, 'Data Template item not found.'];
        yield 'remove: item beyond the column' => ['/templates/data-sources/4/items/4294967296/remove', 404, 'Data Template item not found.'];
        yield 'remove: unknown item' => ['/templates/data-sources/4/items/999/remove', 404, 'Data Template item not found.'];
        yield 'bulk: malformed selection' => ['/templates/data-sources/actions/delete?ids[]=abc', 400, 'Invalid Data Template selection.'];
        yield 'bulk: unknown template' => ['/templates/data-sources/actions/delete?ids[]=999', 404, 'One or more selected Data Templates no longer exist.'];
    }

    #[DataProvider('refusedRequests')]
    public function testARequestForSomethingThePageDoesNotOfferIsRefused(string $path, int $status, string $message): void
    {
        $response = $this->get($path);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($message, $response->getContent());
    }

    public function testAnItemOfATemplateThatNoLongerExistsCannotBeAddedOrRemoved(): void
    {
        $this->templateRemoved = true;
        self::assertSame(404, $this->get('/templates/data-sources/4/items/71/remove')->getStatusCode());

        $added = $this->post('/templates/data-sources/16777216/items/new', ['data_template_rrd_action' => ['revision' => self::REVISION, '_token' => 'csrf-token']]);
        self::assertSame(404, $added->getStatusCode());
        self::assertSame('Data Template not found.', $added->getContent());
        self::assertSame([], $this->operations);
    }

    /** @return iterable<string, array{string, int, bool}> the change, the status and whether the message is drawn on the page */
    public static function unrevisedChanges(): iterable
    {
        yield 'edit' => ['edit', 422, true];
        yield 'item add' => ['item add', 400, false];
        yield 'item remove' => ['item remove', 422, true];
    }

    #[DataProvider('unrevisedChanges')]
    public function testAChangeWithoutTheRevisionItWasDrawnFromIsNotMade(string $change, int $status, bool $onPage): void
    {
        [$path, $form, $fields] = iterator_to_array(self::changes())[$change];

        $response = $this->post($path, [$form => ['revision' => 'old', '_token' => 'csrf-token'] + $fields]);

        self::assertSame($status, $response->getStatusCode());
        self::assertStringContainsString('Invalid Data Template request.', (string) $response->getContent());
        self::assertSame($onPage, str_contains((string) $response->getContent(), '<form'));
        self::assertSame(0, count($this->saves) + count($this->operations));
    }

    /** @return iterable<string, array{string, \Throwable, int, string}> */
    public static function failedChanges(): iterable
    {
        $broken = new \RuntimeException('private database detail');
        yield 'item remove: stale' => ['item remove', new DataTemplateConflict(), 409, 'The Data Template changed since you opened this page. Reload before retrying.'];
        yield 'item remove: unknown outcome' => ['item remove', $broken, 502, 'Remove outcome is uncertain. Reload before retrying.'];
        yield 'item add: unknown outcome' => ['item add', $broken, 502, 'Item creation outcome is uncertain. Reload before retrying.'];
        yield 'item add: refused' => ['item add', new DataTemplateRejected('Invalid Data Template request.'), 409, 'Invalid Data Template request.'];
        yield 'delete: unknown outcome' => ['bulk action', $broken, 502, 'Delete outcome is uncertain. Check the Data Template list before retrying.'];
    }

    #[DataProvider('failedChanges')]
    public function testAFailedChangeSaysWhetherItMayHaveHappened(string $change, \Throwable $failure, int $status, string $message): void
    {
        [$path, $form, $fields] = iterator_to_array(self::changes())[$change];
        $this->failure = $failure;

        $response = $this->post($path, [$form => $fields + ['_token' => 'csrf-token']]);

        self::assertSame($status, $response->getStatusCode());
        self::assertStringContainsString($message, (string) $response->getContent());
        self::assertStringNotContainsString('private database detail', (string) $response->getContent());
        self::assertNull($response->headers->get('Location'));
    }

    /** @return iterable<string, array{string, array<string, string>, string|int}> */
    public static function confirmedSelections(): iterable
    {
        yield 'duplicate' => ['duplicate', ['title_format' => '<template_title> (copy)'], '<template_title> (copy)'];
        yield 'change profile' => ['change-profile', ['data_source_profile_id' => '2'], 2];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('confirmedSelections')]
    public function testAConfirmedSelectionSendsTheChosenValue(string $operation, array $fields, string|int $written): void
    {
        $response = $this->confirm($operation, $fields);

        self::assertSame(303, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/templates/data-sources', $response->headers->get('Location'));
        self::assertSame([$written], $this->written);
    }

    /** @return iterable<string, array{string, array<string, string>, array<string, mixed>, string}> */
    public static function refusedSelections(): iterable
    {
        yield 'another selection was posted' => ['duplicate', ['title_format' => 'x', 'selection' => '[5]'], [], 'Invalid Data Template selection.'];
        yield 'no profile to choose' => ['change-profile', [], [], 'Choose one of the offered values.'];
        yield 'duplicate outcome unknown' => ['duplicate', ['title_format' => 'x'], ['failure' => true], 'Duplicate outcome is uncertain.'];
        yield 'profile outcome unknown' => ['change-profile', ['data_source_profile_id' => '2'], ['failure' => true], 'Change Profile outcome is uncertain.'];
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, mixed> $case
     */
    #[DataProvider('refusedSelections')]
    public function testARefusedSelectionChangesNothingAndSaysWhy(string $operation, array $fields, array $case, string $message): void
    {
        if ($message === 'Choose one of the offered values.') {
            $this->profiles = [];
        }
        $this->failure = isset($case['failure']) ? new \RuntimeException('private database detail') : null;

        $response = $this->confirm($operation, $fields);

        self::assertSame(isset($case['failure']) ? 502 : 422, $response->getStatusCode());
        self::assertStringContainsString($message, (string) $response->getContent());
        self::assertSame([], $this->written);
    }

    public function testChoicesWithTheSameNameAreToldApartByTheirId(): void
    {
        $this->profiles = ['1' => 'Collection', '2' => 'Collection'];
        $this->inputs = ['2' => 'Get SNMP Data', '3' => 'Get SNMP Data'];

        foreach ([
            '/templates/data-sources/actions/change-profile?ids[]=4' => ['data_template_action[data_source_profile_id]', ['1' => 'Collection (#1)', '2' => 'Collection (#2)']],
            '/templates/data-sources/4/edit' => ['data_template_edit[data_input_id]', ['2' => 'Get SNMP Data (#2)', '3' => 'Get SNMP Data (#3)']],
        ] as $path => [$select, $expected]) {
            $dom = new \DOMDocument();
            self::assertTrue(@$dom->loadHTML((string) $this->get($path)->getContent()));
            $labels = [];
            foreach ((new \DOMXPath($dom))->query('//select[@name="' . $select . '"]/option[@value!=""]') as $option) {
                self::assertInstanceOf(\DOMElement::class, $option);
                $labels[$option->getAttribute('value')] = trim($option->textContent);
            }
            self::assertSame($expected, $labels, $path);
        }
    }

    public function testACustomFieldThatIsNotSecretShowsItsValue(): void
    {
        $this->secretField = false;

        $dom = new \DOMDocument();
        self::assertTrue(@$dom->loadHTML((string) $this->get('/templates/data-sources/4/edit')->getContent()));
        $xpath = new \DOMXPath($dom);

        $input = '//input[@name="data_template_edit[custom_snmp_password]"]';
        self::assertSame('text', $xpath->evaluate('string(' . $input . '/@type)'));
        self::assertSame('TOP_SECRET_MUST_NEVER_RENDER', $xpath->evaluate('string(' . $input . '/@value)'));
        self::assertSame(0, $xpath->query('//input[@name="data_template_edit[clear_custom_snmp_password]"]')->length);
    }

    /** @param array<string, string> $fields */
    private function confirm(string $operation, array $fields): Response
    {
        return $this->post('/templates/data-sources/actions/' . $operation . '?ids[]=4', ['data_template_action' => $fields + [
            'selection' => '[4]',
            'revisions' => '{"4":"' . self::REVISION . '"}',
            '_token' => 'csrf-token',
        ]]);
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $fields */
    private function post(string $uri, array $fields): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => 'http://localhost']));
    }
}
