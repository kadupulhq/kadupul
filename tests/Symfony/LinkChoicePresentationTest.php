<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LinkChoicePresentation;

use Kadupul\Kernel;
use Kadupul\Navigation\Domain\ExternalLink;
use Kadupul\Navigation\Infrastructure\Symfony\Form\LinkType;
use Kadupul\Navigation\Infrastructure\Symfony\LinkListParameters;
use Symfony\Component\Form\FormFactoryInterface;

function legacyPageSizes(int $maxInputVars = 6000): array
{
    $process = proc_open([PHP_BINARY, '-d', 'max_input_vars=' . $maxInputVars, dirname(__DIR__) . '/Fixtures/navigation-row-choices-native.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect($process)->toBeResource();
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $errors)
        ->and($errors)->toBe('');
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

test('runtime legacy initialization respects configured input limit', function (): void {
    $all = legacyPageSizes();
    expect($all)->toHaveCount(29);
    foreach ([1000, 120] as $limit) {
        $choices = legacyPageSizes($limit);
        expect($choices)->toBe(array_values(array_filter($all, static fn(int $size): bool => $size <= $limit - 20)));
        foreach ($choices as $size) {
            expect(LinkListParameters::parse(['rows' => (string) $size], 40)['limit'])->toBe($size === -1 ? 40 : $size);
        }
    }
});

test('legacy page sizes remain accepted for preferences and bookmarks', function (): void {
    foreach (legacyPageSizes() as $size) {
        $filters = LinkListParameters::parse(['rows' => (string) $size], 40);
        expect($filters['limit'])->toBe($size === -1 ? 40 : $size);
    }
    foreach (['0', '28', '9999999', '750x'] as $invalid) {
        try {
            LinkListParameters::parse(['rows' => $invalid]);
            $this->fail('Unsupported page size was accepted: ' . $invalid);
        } catch (\InvalidArgumentException) {
            expect(true)->toBeTrue();
        }
    }
});

test('rendered selector preserves every legacy page size', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $twig = $kernel->getContainer()->get('test.service_container')->get('twig');
        foreach (legacyPageSizes() as $size) {
            $html = $twig->render('navigation/links.html.twig', ['links' => [], 'filters' => ['filter' => '', 'rows' => $size, 'sort_column' => 'sortorder', 'sort_direction' => 'ASC', 'page' => 1, 'limit' => $size === -1 ? 40 : $size], 'total' => 0, 'viewPath' => '/link.php']);
            $document = new \DOMDocument();
            expect(@$document->loadHTML($html))->toBeTrue();
            $options = (new \DOMXPath($document))->query('//select[@name="rows"]/option');
            expect(array_map(static fn(\DOMNode $option): int => (int) $option->getAttribute('value'), iterator_to_array($options)))->toBe(legacyPageSizes());
            $selected = (new \DOMXPath($document))->query('//select[@name="rows"]/option[@selected]');
            expect($selected)->toHaveCount(1)
                ->and($selected->item(0)->getAttribute('value'))->toBe((string) $size);
        }
    } finally {
        $kernel->shutdown();
    }
});

test('legacy new sentinel name remains literal through rendering and submission', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->get('translator')->setLocale('en');
        $link = new ExternalLink(1, 1, 'Example', 'https://example.org', 'CONSOLE', '__NEW__', true, 0);
        $fields = $link->fields([]) + ['revision' => str_repeat('a', 64)];
        $form = $container->get(FormFactoryInterface::class)->create(LinkType::class, $fields, ['files' => [], 'sections' => ['__NEW__'], 'csrf_protection' => false]);
        $html = $container->get('twig')->render('navigation/link_edit.html.twig', ['link' => $link, 'form' => $form->createView()]);
        $document = new \DOMDocument();
        expect(@$document->loadHTML($html))->toBeTrue();
        $xpath = new \DOMXPath($document);
        $option = $xpath->query('//select[@name="link[consolesection]"]/option[@value="__NEW__"]');
        expect($option->length)->toBe(1)
            ->and($option->item(0)->textContent)->toBe('__NEW__')
            ->and($option->item(0)->hasAttribute('selected'))->toBeTrue()
            ->and($xpath->query('//select[@name="link[consolesection]"]/option')->length)->toBe(3);
        $fields['refresh'] = '0';
        $fields['enabled'] = '1';
        $form->submit($fields);
        expect($form->isValid())->toBeTrue((string) $form->getErrors(true))
            ->and(ExternalLink::validate($form->getData(), [])['extendedstyle'])->toBe('__NEW__');
    } finally {
        $kernel->shutdown();
    }
});

test('french editor preserves stored names and translates synthetic labels', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->get('translator')->setLocale('fr');
        $form = $container->get(FormFactoryInterface::class)->create(LinkType::class, null, ['files' => ['Title'], 'sections' => ['Title', 'New Name Below'], 'csrf_protection' => false]);
        $html = $container->get('twig')->render('navigation/link_edit.html.twig', ['link' => null, 'form' => $form->createView()]);
        $document = new \DOMDocument();
        expect(@$document->loadHTML('<?xml encoding="UTF-8">' . $html))->toBeTrue();
        $xpath = new \DOMXPath($document);
        foreach ([['consolesection', 'Title', 'Title'], ['filename', 'Title', 'Title'], ['consolesection', 'New Name Below', 'New Name Below'], ['consolesection', ExternalLink::NEW_SECTION_SELECTION, 'Nouveau nom ci-dessous'], ['filename', '0', 'URL ci-dessous']] as [$field, $value, $label]) {
            $option = $xpath->query('//select[@name="link[' . $field . ']"]/option[@value="' . $value . '"]');
            expect($option->length)->toBe(1)
                ->and($option->item(0)->textContent)->toBe($label);
        }
        $form->submit(['title' => 'Example', 'style' => 'CONSOLE', 'filename' => 'Title', 'fileurl' => '', 'consolesection' => 'Title', 'consolenewsection' => '', 'enabled' => '1', 'refresh' => '0', 'revision' => str_repeat('a', 64)]);
        expect($form->isValid())->toBeTrue((string) $form->getErrors(true))
            ->and($form->getData()['filename'])->toBe('Title')
            ->and($form->getData()['consolesection'])->toBe('Title');
    } finally {
        $kernel->shutdown();
    }
});

test('zero section survives editor submission', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $link = new ExternalLink(1, 1, 'Example', 'https://example.org', 'CONSOLE', '0', true, 0);
        $fields = $link->fields([]) + ['revision' => str_repeat('a', 64)];
        $form = $container->get(FormFactoryInterface::class)->create(LinkType::class, $fields, ['files' => [], 'sections' => ['0'], 'csrf_protection' => false]);
        $html = $container->get('twig')->render('navigation/link_edit.html.twig', ['link' => $link, 'form' => $form->createView()]);
        $document = new \DOMDocument();
        expect(@$document->loadHTML($html))->toBeTrue()
            ->and((new \DOMXPath($document))->query('//select[@name="link[consolesection]"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('0');
        $fields['refresh'] = '0';
        $fields['enabled'] = '1';
        $form->submit($fields);
        expect($form->isValid())->toBeTrue((string) $form->getErrors(true))
            ->and(ExternalLink::validate($form->getData(), [])['extendedstyle'])->toBe('0');
    } finally {
        $kernel->shutdown();
    }
});

test('zero section is shown literally in the listing', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->get('translator')->setLocale('en');
        $html = $container->get('twig')->render('navigation/links.html.twig', ['links' => [new ExternalLink(1, 1, 'Example', 'Title', 'CONSOLE', '0', true, 0)], 'filters' => ['filter' => '', 'rows' => 10, 'sort_column' => 'sortorder', 'sort_direction' => 'ASC', 'page' => 1, 'limit' => 10], 'total' => 1, 'viewPath' => '/link.php']);
        $document = new \DOMDocument();
        expect(@$document->loadHTML($html))->toBeTrue()
            ->and(trim((new \DOMXPath($document))->query('//tbody/tr/td[5]')->item(0)->textContent))->toBe('Console (0)');
    } finally {
        $kernel->shutdown();
    }
});

test('english list shows friendly style names', function (): void {
    $kernel = new Kernel('test', true);
    try {
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $container->get('translator')->setLocale('en');
        $links = [];
        foreach (ExternalLink::STYLES as $index => $style) {
            $links[] = new ExternalLink($index + 1, $index, 'Example', 'Title', $style, '', true, 0);
        }
        $html = $container->get('twig')->render('navigation/links.html.twig', ['links' => $links, 'filters' => ['filter' => '', 'rows' => 10, 'sort_column' => 'sortorder', 'sort_direction' => 'ASC', 'page' => 1, 'limit' => 10], 'total' => 4, 'viewPath' => '/link.php']);
        $document = new \DOMDocument();
        expect(@$document->loadHTML($html))->toBeTrue();
        $styles = (new \DOMXPath($document))->query('//tbody/tr/td[5]');
        expect(array_map(static fn(\DOMNode $node): string => trim($node->textContent), iterator_to_array($styles)))->toBe(['Top Tab', 'Console (External Links)', 'Bottom Console', 'Top Console']);
    } finally {
        $kernel->shutdown();
    }
});
