<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PaletteColorReviewPresentation;

use Kadupul\Graphing\Application\Port\PaletteColorAccess;
use Kadupul\Graphing\Application\Port\PaletteColorPreferences;
use Kadupul\Graphing\Application\Port\PaletteColorStore;
use Kadupul\Graphing\Application\Query\PaletteColorAccessDenied;
use Kadupul\Graphing\Domain\PaletteColor;
use Kadupul\Graphing\Domain\PaletteColorFilters;
use Kadupul\Graphing\Domain\PaletteColorPage;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;

test('unnamed color has a visible and accessible hex fallback', function (): void {
    $kernel = kernel();
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $store = $this->createMock(PaletteColorStore::class);
        $store->method('defaultRows')->willReturn(25);
        $store->method('defaultHasGraphs')->willReturn(false);
        $store->method('list')->willReturnCallback(static fn(PaletteColorFilters $filters): PaletteColorPage => new PaletteColorPage([
            new PaletteColor(7, '', 'AbC', false), new PaletteColor(8, '0', '123', false),
            new PaletteColor(9, " \t\n", '456', false),
        ], 3, $filters));
        $container->set(PaletteColorStore::class, $store);
        $container->set(PaletteColorPreferences::class, $this->createMock(PaletteColorPreferences::class));
        $response = $kernel->handle(Request::create('/graphing/colors?named=false'));
        expect($response->getStatusCode())->toBe(200);
        $xpath = xpath($response->getContent());
        expect($xpath->evaluate('string(//tbody/tr[1]/td[2]/a)'))->toBe('AbC')
            ->and($xpath->evaluate('string(//input[@name="ids[]" and @value="7"]/@aria-label)'))->toBe('Select AbC')
            ->and($xpath->evaluate('string(//tbody/tr[2]/td[2]/a)'))->toBe('0')
            ->and($xpath->evaluate('string(//input[@name="ids[]" and @value="8"]/@aria-label)'))->toBe('Select 0')
            ->and($xpath->evaluate('string(//tbody/tr[3]/td[2]/a)'))->toBe('456')
            ->and($xpath->evaluate('string(//input[@name="ids[]" and @value="9"]/@aria-label)'))->toBe('Select 456');
        foreach ([7 => 'AbC', 8 => '123', 9 => '456'] as $id => $hex) {
            $selectionId = 'palette-select-' . $id;
            expect($xpath->evaluate('count(//input[@type="checkbox" and @name="ids[]" and @id="' . $selectionId . '" and @value="' . $id . '"])'))->toBe(1.0)
                ->and($xpath->evaluate('string(//label[@for="' . $selectionId . '"])'))->toBe('Select');
            $previewId = 'palette-preview-' . $id;
            expect($xpath->evaluate('count(//input[@type="color" and @id="' . $previewId . '" and @disabled])'))->toBe(1.0)
                ->and($xpath->evaluate('string(//label[@for="' . $previewId . '"])'))->toBe($hex)
                ->and($xpath->evaluate('string(//input[@id="' . $previewId . '"]/@aria-label)'))->toBe('Color preview');
        }
    } finally {
        $kernel->shutdown();
    }
});

test('bare legacy menu redirect does not read catalog or overwrite remembered filters', function (): void {
    $kernel = kernel();
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $store = $this->createMock(PaletteColorStore::class);
        foreach (['defaultRows', 'defaultHasGraphs', 'list'] as $method) $store->expects($this->never())->method($method);
        $container->set(PaletteColorStore::class, $store);
        $response = $kernel->handle(Request::create('/graphing/colors/legacy'));
        expect($response->getStatusCode())->toBe(302)
            ->and($response->headers->get('Location'))->toBe('/graphing/colors');
        $cleared = $kernel->handle(Request::create('/graphing/colors/legacy?clear=1&header=false'));
        expect($cleared->getStatusCode())->toBe(302)
            ->and($cleared->headers->get('Location'))->toBe('/graphing/colors?reset=1')
            ->and($kernel->handle(Request::create('/graphing/colors/legacy?clear[x]=1'))->getStatusCode())->toBe(400);
    } finally {
        $kernel->shutdown();
    }
});

test('remote collector renders explicit filters without writing primary preferences', function (): void {
    $kernel = kernel(collector: 2);
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $store = $this->createMock(PaletteColorStore::class);
        $store->method('defaultRows')->willReturn(25);
        $store->method('defaultHasGraphs')->willReturn(false);
        $store->expects($this->once())->method('list')->willReturnCallback(static function (PaletteColorFilters $filters): PaletteColorPage {
            expect($filters->query()['filter'])->toBe('remote');
            return new PaletteColorPage([], 0, $filters);
        });
        $container->set(PaletteColorStore::class, $store);
        $preferences = $this->createMock(PaletteColorPreferences::class);
        $preferences->expects($this->never())->method('save');
        $container->set(PaletteColorPreferences::class, $preferences);
        expect($kernel->handle(Request::create('/graphing/colors?filter=remote&named=false'))->getStatusCode())->toBe(200);
    } finally {
        $kernel->shutdown();
    }
});

test('delete get form carries originating filters as successful controls', function (): void {
    $kernel = kernel();
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $store = $this->createMock(PaletteColorStore::class);
        $store->method('defaultRows')->willReturn(25);
        $store->method('defaultHasGraphs')->willReturn(false);
        $store->method('list')->willReturnCallback(static fn(PaletteColorFilters $filters): PaletteColorPage => new PaletteColorPage([new PaletteColor(7, 'same', '123', false)], 26, $filters));
        $container->set(PaletteColorStore::class, $store);
        $container->set(PaletteColorPreferences::class, $this->createMock(PaletteColorPreferences::class));
        $filters = ['filter' => '東京 & x', 'rows' => '25', 'page' => '2', 'sort_column' => 'hex', 'sort_direction' => 'DESC', 'has_graphs' => 'false', 'named' => 'false'];
        $response = $kernel->handle(Request::create('/graphing/colors?' . http_build_query($filters)));
        expect($response->getStatusCode())->toBe(200);
        $xpath = xpath($response->getContent());
        foreach ($filters as $key => $value) {
            expect($xpath->evaluate('string(//form[@aria-describedby="palette-selection-help"]/input[@type="hidden" and @name="' . $key . '"]/@value)'))->toBe($value, $key);
        }
    } finally {
        $kernel->shutdown();
    }
});

test('deletion confirmation identifies unnamed and duplicate named colors by hex', function (): void {
    $kernel = kernel();
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $store = $this->createMock(PaletteColorStore::class);
        $store->method('findMany')->willReturn([new PaletteColor(7, '', '123', false), new PaletteColor(8, " \t", '456', false), new PaletteColor(9, 'same', '789', false), new PaletteColor(10, 'same', 'abc', false)]);
        $container->set(PaletteColorStore::class, $store);
        $response = $kernel->handle(Request::create('/graphing/colors/actions/delete?ids[]=7&ids[]=8&ids[]=9&ids[]=10'));
        expect($response->getStatusCode())->toBe(200);
        $xpath = xpath($response->getContent());
        foreach ([1 => '123', 2 => '456', 3 => '789', 4 => 'abc'] as $index => $hex) {
            $text = $xpath->evaluate('string(//main/ul/li[' . $index . '])');
            expect($text)->toContain($hex);
            if ($index > 2) expect($text)->toContain('same');
        }
    } finally {
        $kernel->shutdown();
    }
});

test('known duplicate hex is rendered as french validation with same origin csrf', function (): void {
    $kernel = kernel(locale: 'fr');
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $store = $this->createMock(PaletteColorStore::class);
        $store->expects($this->once())->method('save')->with(42, null, 'duplicate', 'AbC', '')
            ->willThrowException(new \InvalidArgumentException('A Color with this hex value already exists.'));
        $container->set(PaletteColorStore::class, $store);
        $get = Request::create('/graphing/colors/new', 'GET', [], ['Cacti' => 'fixture']);
        $get->setLocale('fr');
        $form = $kernel->handle($get);
        expect($form->getStatusCode())->toBe(200);
        $token = xpath($form->getContent())->evaluate('string(//input[@name="palette_color[_token]"]/@value)');
        expect($token)->not->toBe('');
        $post = Request::create('/graphing/colors/new', 'POST', ['palette_color' => [
            'name' => 'duplicate', 'hex' => 'AbC', 'revision' => '', '_token' => $token,
        ]], ['Cacti' => 'fixture']);
        $post->headers->set('Origin', 'http://localhost');
        $post->setLocale('fr');
        $response = $kernel->handle($post);
        expect($response->getStatusCode())->toBe(422)
            ->and($response->getContent())->toContain('Une couleur avec cette valeur hexadécimale existe déjà.')
            ->and($response->getContent())->not->toContain('incertain');
    } finally {
        $kernel->shutdown();
    }
});

test('console only actor is rejected before parsing or store handoff', function (string $path, string $method): void {
    $kernel = kernel(false);
    try {
        $container = $kernel->getContainer()->get('test.service_container');
        $store = $this->createMock(PaletteColorStore::class);
        foreach (['defaultRows', 'defaultHasGraphs', 'find', 'findMany', 'list', 'save', 'delete', 'snapshot', 'export', 'import'] as $call) {
            $store->expects($this->never())->method($call);
        }
        $container->set(PaletteColorStore::class, $store);
        $response = $kernel->handle(Request::create($path, $method));
        expect($response->getStatusCode())->toBe(403);
    } finally {
        $kernel->shutdown();
    }
})->with('denied routes');

dataset('denied routes', function (): array {
    return [
        ['/graphing/colors?filter[]=bad', 'GET'], ['/graphing/colors/new?rows[]=bad', 'GET'],
        ['/graphing/colors/7/edit?rows[]=bad', 'GET'], ['/graphing/colors/actions/delete?ids[]=bad', 'GET'],
        ['/graphing/colors/legacy?action[]=bad', 'GET'], ['/graphing/colors/import?bad[]=x', 'GET'],
        ['/graphing/colors/export?filter[]=bad', 'GET'], ['/graphing/colors/new', 'POST'],
        ['/graphing/colors/7/edit', 'POST'], ['/graphing/colors/actions/delete', 'POST'],
        ['/graphing/colors/import', 'POST'], ['/graphing/colors/legacy', 'POST'],
    ];
});

function kernel(bool $allowed = true, string $locale = 'en', int $collector = 1): Kernel
{
    $kernel = new Kernel('test', true);
    $kernel->boot();
    $container = $kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (name TEXT, value TEXT)');
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $configuration = test()->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['forced_locale' => $locale, 'collector_id' => $collector]);
    $container->set(LegacyConfiguration::class, $configuration);
    $actor = new Actor(42, 'console-only');
    $console = test()->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn($actor);
    $container->set(ConsoleAccess::class, $console);
    $access = test()->createMock(PaletteColorAccess::class);
    if ($allowed) {
        $access->method('authorize')->willReturn($actor);
    } else {
        $access->method('authorize')->willThrowException(new PaletteColorAccessDenied(false));
    }
    $container->set(PaletteColorAccess::class, $access);
    return $kernel;
}

function xpath(string $html): \DOMXPath
{
    $document = new \DOMDocument();
    @$document->loadHTML($html);
    return new \DOMXPath($document);
}
