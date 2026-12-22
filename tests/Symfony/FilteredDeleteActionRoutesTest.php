<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\GprintPresetAccess;
use Kadupul\Graphing\Application\Port\GprintPresetStore;
use Kadupul\Graphing\Application\Port\PaletteColorAccess;
use Kadupul\Graphing\Application\Port\PaletteColorStore;
use Kadupul\Graphing\Application\Query\GprintPresetAccessDenied;
use Kadupul\Graphing\Application\Query\PaletteColorAccessDenied;
use Kadupul\Graphing\Domain\GprintPreset;
use Kadupul\Graphing\Domain\PaletteColor;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The GPRINT Preset and Color list's confirm-then-delete pages. */
final class FilteredDeleteActionRoutesTest extends TestCase
{
    private Kernel $kernel;
    private ?Actor $actor;
    /** @var 'none'|'denied'|'unauthenticated'|'fails' */
    private string $authorization = 'none';
    private bool $readFails = false;
    private int $reads = 0;
    /** @var list<array{int, list<int>, array<int|string, mixed>}> */
    private array $deletes = [];
    private ?\Throwable $deleteError = null;
    private ?\Throwable $readError = null;
    private int $authorizations = 0;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->actor = new Actor(42, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $container->set(ConsoleAccess::class, $console);

        $gprint = new GprintPreset(3, 'Bits <b>', 'text', 'hash', 0, 0);
        $used = new GprintPreset(7, 'In use', 'text', 'hash', 2, 0);
        $gprintAccess = $this->createMock(GprintPresetAccess::class);
        $gprintAccess->method('authorize')->willReturnCallback(fn(): Actor => $this->authorize(new GprintPresetAccessDenied(false), new GprintPresetAccessDenied(true)));
        $gprintStore = $this->createMock(GprintPresetStore::class);
        $gprintStore->method('defaultRows')->willReturn(30);
        $gprintStore->method('defaultHasGraphs')->willReturn(false);
        $gprintStore->method('findMany')->willReturnCallback(fn(array $ids): array => $this->read([3 => $gprint, 7 => $used], $ids));
        $gprintStore->method('delete')->willReturnCallback(fn(int $actor, array $ids, array $revisions) => $this->delete($actor, $ids, $revisions));
        $container->set(GprintPresetAccess::class, $gprintAccess);
        $container->set(GprintPresetStore::class, $gprintStore);

        $color = new PaletteColor(3, 'Red <b>', 'ff0000', false);
        $usedColor = new PaletteColor(7, 'In use', '00ff00', false, 1);
        $paletteAccess = $this->createMock(PaletteColorAccess::class);
        $paletteAccess->method('authorize')->willReturnCallback(fn(): Actor => $this->authorize(new PaletteColorAccessDenied(false), new PaletteColorAccessDenied(true)));
        $paletteStore = $this->createMock(PaletteColorStore::class);
        $paletteStore->method('defaultRows')->willReturn(30);
        $paletteStore->method('defaultHasGraphs')->willReturn(false);
        $paletteStore->method('findMany')->willReturnCallback(fn(array $ids): array => $this->read([3 => $color, 7 => $usedColor], $ids));
        $paletteStore->method('delete')->willReturnCallback(fn(int $actor, array $ids, array $revisions = []) => $this->delete($actor, $ids, $revisions));
        $container->set(PaletteColorAccess::class, $paletteAccess);
        $container->set(PaletteColorStore::class, $paletteStore);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    /** @return iterable<string, array{string, string, string, string, string}> path, form name, list path, 404 text, 'in use' text */
    public static function features(): iterable
    {
        yield 'GPRINT presets' => ['/graphing/gprint-presets/actions/delete', 'gprint_preset_delete', '/graphing/gprint-presets', 'One or more selected GPRINT Presets no longer exist.', 'GPRINT Presets in use by a graph or graph template cannot be deleted.'];
        yield 'colors' => ['/graphing/colors/actions/delete', 'palette_color_delete', '/graphing/colors', 'One or more selected Colors no longer exist.', 'Colors in use by a graph or graph template cannot be deleted.'];
    }

    /** @return array<string, list<mixed>> The path and form of each feature. */
    public static function featureForms(): array
    {
        return array_map(static fn(array $case): array => array_slice($case, 0, 2), iterator_to_array(self::features()));
    }

    /** @return array<string, list<mixed>> The path, form and list page of each feature. */
    public static function featureLists(): array
    {
        return array_map(static fn(array $case): array => array_slice($case, 0, 3), iterator_to_array(self::features()));
    }

    #[DataProvider('featureForms')]
    public function testAnonymousAndUnauthorizedRequestsStopBeforeTheStore(string $path, string $form): void
    {
        $this->actor = null;
        self::assertSame(401, $this->get($path . '?ids[]=3')->getStatusCode());
        self::assertSame(401, $this->submit($path . '?ids[]=3', [$form => self::fields([3])])->getStatusCode());
        $this->actor = new Actor(42, 'operator');
        foreach (['denied' => 403, 'unauthenticated' => 401] as $mode => $status) {
            $this->authorization = $mode;
            self::assertSame($status, $this->get($path . '?ids[]=3')->getStatusCode(), $mode);
            self::assertSame($status, $this->submit($path . '?ids[]=3', [$form => self::fields([3])])->getStatusCode(), $mode);
        }
        self::assertSame(0, $this->reads);
        self::assertSame([], $this->deletes);
    }

    #[DataProvider('features')]
    public function testConfirmationListsTheSelectionAndRefusesMalformedOnesBeforeReading(string $path, string $form, string $list, string $missing, string $inUse): void
    {
        $response = $this->get($path . '?ids[]=7&ids[]=3&ids[]=7&rows=10');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $page = (string) $response->getContent();
        self::assertStringContainsString('&lt;b&gt;', $page);
        self::assertStringNotContainsString('<b>', $page);
        self::assertStringContainsString('name="' . $form . '[selection]" value="[3,7]"', $page);
        self::assertStringContainsString($inUse, $page);
        self::assertStringContainsString($path . '?ids%5B0%5D=3&amp;ids%5B1%5D=7', $page);
        self::assertStringContainsString('rows=10', $page);

        $reads = $this->reads;
        foreach (['', 'ids=3', 'ids[]=x', 'ids[]=0', 'ids[]=03', 'ids[]=-1', 'ids[]=3.0', 'ids[]=12345678901', 'ids[][]=3', 'ids[]=3&ids[]=',
            http_build_query(['ids' => array_map('strval', range(1, 101))])] as $query) {
            self::assertSame(400, $this->get($path . '?' . $query)->getStatusCode(), $query);
            self::assertSame(400, $this->submit($path . '?' . $query, [$form => self::fields([3])])->getStatusCode(), $query);
        }
        self::assertSame($reads, $this->reads);
        $absent = $this->get($path . '?ids[]=3&ids[]=9');
        self::assertSame(404, $absent->getStatusCode());
        self::assertSame($missing, $absent->getContent());
        $this->readFails = true;
        self::assertSame(502, $this->get($path . '?ids[]=3')->getStatusCode());
        $this->authorization = 'fails';
        self::assertSame(502, $this->get($path . '?ids[]=3')->getStatusCode());
        self::assertSame([], $this->deletes);
    }

    #[DataProvider('featureForms')]
    public function testAccessRevokedWhileTheSelectionIsReadIsADenial(string $path, string $form): void
    {
        $gprint = $form === 'gprint_preset_delete';
        $this->readError = $gprint ? new GprintPresetAccessDenied(false) : new PaletteColorAccessDenied(false);
        self::assertSame(403, $this->get($path . '?ids[]=3')->getStatusCode());
        $this->readError = $gprint ? new GprintPresetAccessDenied(true) : new PaletteColorAccessDenied(true);
        self::assertSame(401, $this->get($path . '?ids[]=3')->getStatusCode());
        $this->readError = new \InvalidArgumentException('rejected');
        self::assertSame(400, $this->get($path . '?ids[]=3')->getStatusCode());
        self::assertSame([], $this->deletes);
    }

    #[DataProvider('featureLists')]
    public function testDeletesOnlyFromAPostWithTheTokenSelectionAndRevisions(string $path, string $form, string $list): void
    {
        $uri = $path . '?ids[]=3&rows=10';
        $fields = self::fields([3]);
        foreach ([
            'missing token' => array_diff_key($fields, ['_token' => true]),
            'extra field' => $fields + ['extra' => '1'],
            'another selection' => ['selection' => '[4]'] + $fields,
            'malformed selection' => ['selection' => '['] + $fields,
            'malformed revisions' => ['revisions' => '['] + $fields,
            'too few revisions' => ['revisions' => '[]'] + $fields,
            'scalar revisions' => ['revisions' => '1'] + $fields,
        ] as $case => $body) {
            self::assertSame(422, $this->submit($uri, [$form => $body])->getStatusCode(), $case);
        }
        self::assertSame(422, $this->submit($uri, [$form => $fields], 'https://attacker.invalid')->getStatusCode());
        // A row that is in use cannot be deleted, even with a valid form.
        self::assertSame(422, $this->submit($path . '?ids[]=7', [$form => self::fields([7])])->getStatusCode());
        self::assertSame([], $this->deletes);

        foreach ([
            [new \InvalidArgumentException('The row changed since you opened this form.'), 409, 'changed since'],
            [new \InvalidArgumentException('Not allowed.'), 422, 'Not allowed.'],
            [new \RuntimeException('database down'), 502, 'Delete outcome is uncertain.'],
        ] as [$error, $status, $text]) {
            $this->deleteError = $error;
            $refused = $this->submit($uri, [$form => $fields]);
            self::assertSame($status, $refused->getStatusCode(), $text);
            self::assertStringContainsString($text, (string) $refused->getContent());
            self::assertStringNotContainsString('database down', (string) $refused->getContent());
        }
        $gprint = $form === 'gprint_preset_delete';
        $this->deleteError = $gprint ? new GprintPresetAccessDenied(false) : new PaletteColorAccessDenied(false);
        self::assertSame(403, $this->submit($uri, [$form => $fields])->getStatusCode());
        $this->deleteError = $gprint ? new GprintPresetAccessDenied(true) : new PaletteColorAccessDenied(true);
        self::assertSame(401, $this->submit($uri, [$form => $fields])->getStatusCode());
        $this->deleteError = null;
        self::assertSame([], $this->deletes);
        $this->authorizations = 0;

        $deleted = $this->submit($uri, [$form => $fields]);
        self::assertSame(303, $deleted->getStatusCode());
        // The list's filters come back normalised, whatever subset the query carried.
        $location = (string) $deleted->headers->get('Location');
        self::assertStringStartsWith($list . '?deleted=1&filter=&rows=10&page=1&sort_column=name&sort_direction=ASC&has_graphs=false', $location);
        self::assertSame($form === 'palette_color_delete' ? '&named=true' : '', substr($location, strlen($list . '?deleted=1&filter=&rows=10&page=1&sort_column=name&sort_direction=ASC&has_graphs=false')));
        self::assertStringContainsString('no-store', (string) $deleted->headers->get('Cache-Control'));
        self::assertSame([[42, [3], [3 => 'revision']]], $this->deletes);
        // The Color use cases authorize again, as they did before the flow was shared.
        self::assertSame($gprint ? 1 : 3, $this->authorizations);
    }

    private function authorize(\Throwable $denied, \Throwable $unauthenticated): Actor
    {
        $this->authorizations++;
        return match ($this->authorization) {
            'denied' => throw $denied,
            'unauthenticated' => throw $unauthenticated,
            'fails' => throw new \RuntimeException('authorization backend down'),
            default => $this->actor ?? new Actor(42, 'operator'),
        };
    }

    /**
     * @param array<int, GprintPreset|PaletteColor> $rows
     * @param list<int> $ids
     * @return list<GprintPreset|PaletteColor>
     */
    private function read(array $rows, array $ids): array
    {
        $this->reads++;
        if ($this->readError !== null) {
            throw $this->readError;
        }
        if ($this->readFails) {
            throw new \RuntimeException('database unavailable');
        }
        return array_values(array_intersect_key($rows, array_flip($ids)));
    }

    /**
     * @param list<int> $ids
     * @param array<int|string, mixed> $revisions
     */
    private function delete(int $actor, array $ids, array $revisions): void
    {
        if ($this->deleteError !== null) {
            throw $this->deleteError;
        }
        $this->deletes[] = [$actor, $ids, $revisions];
    }

    /**
     * @param list<int> $ids
     * @return array<string, string>
     */
    private static function fields(array $ids): array
    {
        return ['selection' => json_encode($ids, JSON_THROW_ON_ERROR), 'revisions' => json_encode(array_fill_keys($ids, 'revision'), JSON_THROW_ON_ERROR), '_token' => 'csrf-token'];
    }

    private function get(string $uri): Response
    {
        return $this->kernel->handle(Request::create($uri));
    }

    /** @param array<string, mixed> $body */
    private function submit(string $uri, array $body, string $origin = 'http://localhost'): Response
    {
        return $this->kernel->handle(Request::create($uri, 'POST', $body, server: ['HTTP_ORIGIN' => $origin]));
    }
}
