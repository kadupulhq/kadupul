<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceFormPage;

use Kadupul\Inventory\Infrastructure\Symfony\DeviceFormPage;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

test('navigation validation and private errors', function (): void {
    $translator = $this->createMock(TranslatorInterface::class);
    $translator->method('trans')->willReturnCallback(fn($message) => $message);
    $page = new DeviceFormPage(new Environment(new ArrayLoader()), $translator);
    $parameters = $page->parameters(new Request(['list' => ['q' => 'router', 'page' => '2']]), 17);
    expect($parameters['id'])->toBe(17)
        ->and($parameters['list']['q'])->toBe('router')
        ->and($parameters['list']['page'])->toBe(2);
    $response = $page->parameters(new Request(['list' => 'invalid']), 17);
    expect($response)->toBeInstanceOf(Response::class)
        ->and($response->getStatusCode())->toBe(400)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('denied submission does not render a form', function (): void {
    $page = new DeviceFormPage(new Environment(new ArrayLoader()), $this->createMock(TranslatorInterface::class));
    $form = $this->createMock(FormInterface::class);
    $form->expects($this->never())->method('createView');
    $response = new Response('Access denied.', 403);
    expect($page->render('missing.html.twig', new \stdClass(), $form, new Request(), [], $response))->toBe($response);
});
