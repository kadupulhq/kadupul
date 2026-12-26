<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AutomationEditSubmission;

use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\GraphRuleRejected;
use Kadupul\Automation\Infrastructure\Symfony\AutomationEditSubmission;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

// The outcome contract the automation edit pages share, at each stage a save can stop.

const MESSAGES = ['unexpected' => 'unexpected!', 'denied' => 'denied!', 'uncertain' => 'uncertain!'];

test('an unsubmitted form is shown and a confirmed save redirects', function (): void {
    $never = static fn(array $data): Response => throw new \LogicException('An unsubmitted or invalid form must not be saved.');
    expect(handle(Request::create('/edit'), $never)[0])->toBe(200);

    [$outcome] = handle(post(['name' => 'Traffic']), static fn(array $data): Response => new RedirectResponse('/saved/' . $data['name'], 303));
    expect($outcome)->toBeInstanceOf(RedirectResponse::class)
        ->and($outcome->getTargetUrl())->toBe('/saved/Traffic');

    // An extra field is an error on the form, and the form is not saved.
    [$outcome, $form] = handle(post(['name' => 'Traffic', 'role' => 'admin']), $never);
    expect($outcome)->toBe(422)
        ->and(errors($form))->toBe(['unexpected!']);
});

test('each refusal of a save keeps its own status and message', function (): void {
    [$outcome] = handle(post(['name' => 'x']), static fn(array $data): Response => throw new AutomationTemplateAccessDenied());
    expect($outcome)->toBeInstanceOf(Response::class)
        ->and([$outcome->getStatusCode(), $outcome->getContent(), $outcome->headers->get('Cache-Control')])->toBe([403, 'denied!', 'no-store, private']);
    [$outcome] = handle(post(['name' => 'x']), static fn(array $data): Response => throw new AutomationTemplateAccessDenied(true));
    expect($outcome)->toBeInstanceOf(Response::class)
        ->and($outcome->getStatusCode())->toBe(401);

    // A rejection goes to its field when the form has it, and to the form otherwise.
    [$outcome, $form] = handle(post(['name' => 'x']), static fn(array $data): Response => throw new GraphRuleRejected('Name %n% is taken.', ['%n%' => 'x'], 'name'));
    expect($outcome)->toBe(422)
        ->and([errors($form), errors($form->get('name'))])->toBe([[], ['[Name %n% is taken.|x]']]);
    [, $form] = handle(post(['name' => 'x']), static fn(array $data): Response => throw new GraphRuleRejected('Choose a type.', [], 'graph_type_id'));
    expect(errors($form))->toBe(['[Choose a type.|]']);

    foreach (['The rule changed since you opened this form.' => 409, 'Graph rule not found.' => 404, 'Invalid selection.' => 422] as $message => $status) {
        [$outcome, $form] = handle(post(['name' => 'x']), static fn(array $data): Response => throw new \InvalidArgumentException($message));
        expect([$outcome, errors($form)])->toBe([$status, ['[' . $message . '|]']]);
    }

    // Any other failure leaves the outcome unknown: the page says so and never reports success.
    [$outcome, $form] = handle(post(['name' => 'x']), static fn(array $data): Response => throw new \RuntimeException('connection lost'));
    expect([$outcome, errors($form)])->toBe([502, ['uncertain!']]);
});

test('the page renders its form and saved flag and head gets no body', function (): void {
    $twig = new Environment(new ArrayLoader(['edit.html.twig' => '{{ rule }}|{{ saved ? "saved" : "open" }}|{{ form.vars.name }}']));
    [, $form] = handle(Request::create('/edit'), static fn(array $data): Response => new Response());

    $shown = AutomationEditSubmission::page(Request::create('/edit', 'GET', ['saved' => '1']), $twig, 'edit.html.twig', ['rule' => 'Traffic'], $form, 200);
    expect([$shown->getStatusCode(), $shown->getContent(), $shown->headers->get('Cache-Control')])->toBe([200, 'Traffic|saved|rule', 'no-store, private']);
    // An array for the flag is not the flag.
    expect(AutomationEditSubmission::page(Request::create('/edit', 'GET', ['saved' => ['1']]), $twig, 'edit.html.twig', ['rule' => 'Traffic'], $form, 200)->getContent())->toBe('Traffic|open|rule');

    $head = AutomationEditSubmission::page(Request::create('/edit', 'HEAD'), $twig, 'edit.html.twig', ['rule' => 'Traffic'], $form, 422);
    expect([$head->getStatusCode(), $head->getContent()])->toBe([422, '']);
});

test('responding sends the save redirect or shows the page with the outcome status', function (): void {
    $twig = new Environment(new ArrayLoader(['edit.html.twig' => '{{ rule }}|{{ form.vars.valid ? "valid" : "invalid" }}']));
    $page = ['template' => 'edit.html.twig', 'context' => ['rule' => 'Traffic']];
    $form = fn(): FormInterface => handle(Request::create('/edit'), static fn(array $data): Response => new Response())[1];
    $translate = static fn(string $message, array $parameters): string => $message;

    $saved = AutomationEditSubmission::respond(post(['name' => 'x']), $twig, $page, $form(), $translate, MESSAGES, static fn(array $data): Response => new RedirectResponse('/edit/7', 303));
    expect([$saved->getStatusCode(), $saved->headers->get('Location')])->toBe([303, '/edit/7']);

    $shown = AutomationEditSubmission::respond(Request::create('/edit'), $twig, $page, $form(), $translate, MESSAGES, static fn(array $data): never => throw new \LogicException('Nothing was submitted.'));
    expect([$shown->getStatusCode(), $shown->getContent()])->toBe([200, 'Traffic|valid']);

    $stale = AutomationEditSubmission::respond(post(['name' => 'x']), $twig, $page, $form(), $translate, MESSAGES, static fn(array $data): never => throw new \InvalidArgumentException('The rule changed since you opened this form.'));
    expect([$stale->getStatusCode(), $stale->getContent()])->toBe([409, 'Traffic|invalid']);
});

test('a revision is absent for a new record and never matches when the field is missing', function (): void {
    expect(AutomationEditSubmission::revision(['revision' => 'abc'], false))->toBeNull()
        ->and(AutomationEditSubmission::revision(['revision' => 'abc'], true))->toBe('abc')
        ->and(AutomationEditSubmission::revision([], true))->toBe('')
        ->and(AutomationEditSubmission::revision(['revision' => ['abc']], true))->toBe('');
});

test('a form without array data is refused', function (): void {
    $form = $this->createMock(FormInterface::class);
    $form->method('getData')->willReturn(null);
    $this->expectException(\UnexpectedValueException::class);
    AutomationEditSubmission::data($form);
});

/**
 * @param callable(array<string, mixed>): Response $save
 * @return array{Response|int, FormInterface<mixed>}
 */
function handle(Request $request, callable $save): array
{
    $form = Forms::createFormFactoryBuilder()->addExtension(new HttpFoundationExtension())->getFormFactory()
        ->createNamedBuilder('rule', FormType::class, ['name' => ''])->add('name', TextType::class)->getForm();
    $translate = static fn(string $message, array $parameters): string => '[' . $message . '|' . implode(',', $parameters) . ']';

    return [AutomationEditSubmission::handle($request, $form, $translate, MESSAGES, $save), $form];
}

/** @param array<string, string> $fields */
function post(array $fields): Request
{
    return Request::create('/edit', 'POST', ['rule' => $fields]);
}

/**
 * @param FormInterface<mixed> $form
 * @return list<string>
 */
function errors(FormInterface $form): array
{
    $messages = [];
    foreach ($form->getErrors() as $error) {
        $messages[] = $error->getMessage();
    }

    return $messages;
}
