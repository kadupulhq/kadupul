<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony;

use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\EditRejected;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/** The submission of an automation edit form: one outcome contract for every page that saves through a store. */
final class AutomationEditSubmission
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    /**
     * The edit page with its form, or an empty body for HEAD.
     *
     * @template T
     * @param array<string, mixed> $context
     * @param FormInterface<T> $form
     */
    public static function page(Request $request, Environment $twig, string $template, array $context, FormInterface $form, int $status): Response
    {
        return new Response($request->isMethod('HEAD') ? '' : $twig->render($template, $context + [
            'form' => $form->createView(),
            // Read without InputBag::get(), which throws on arrays.
            'saved' => ($request->query->all()['saved'] ?? null) === '1',
        ]), $status, self::HEADERS);
    }

    /**
     * Bind the request and, when the form is valid, save it.
     *
     * @template T
     * @param FormInterface<T> $form
     * @param \Closure(string, array<string, string>): string $translate a store's message in the page's domain
     * @param array{unexpected: string, denied: string, uncertain: string} $messages the page's own translations: each
     *        page keeps these keys in its domain, where the catalogues are checked against literal keys
     * @param callable(array<string, mixed>): Response $save the redirect of a confirmed save
     * @return Response|int the response to send, or the status to show the form with
     */
    public static function handle(Request $request, FormInterface $form, \Closure $translate, array $messages, callable $save): Response|int
    {
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if (!$form->isSubmitted()) {
            return $status;
        }
        if ($form->getExtraData() !== []) {
            $form->addError(new FormError($messages['unexpected']));
        }
        if (!$form->isValid()) {
            return $status;
        }
        $data = self::data($form);
        try {
            return $save($data);
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($messages['denied'], $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (EditRejected $error) {
            $target = $error->field !== null && $form->has($error->field) ? $form->get($error->field) : $form;
            $target->addError(new FormError($translate($error->getMessage(), $error->parameters)));
        } catch (\InvalidArgumentException $error) {
            $form->addError(new FormError($translate($error->getMessage(), [])));
            $status = str_contains($error->getMessage(), 'changed since') ? 409 : (str_contains($error->getMessage(), 'not found') ? 404 : 422);
        } catch (\Throwable) {
            $status = 502;
            $form->addError(new FormError($messages['uncertain']));
        }
        return $status;
    }

    /**
     * Handle the submission, then send the save's redirect or show the page again.
     *
     * @template T
     * @param array{template: string, context: array<string, mixed>} $page
     * @param FormInterface<T> $form
     * @param \Closure(string, array<string, string>): string $translate
     * @param array{unexpected: string, denied: string, uncertain: string} $messages
     * @param callable(array<string, mixed>): Response $save
     */
    public static function respond(Request $request, Environment $twig, array $page, FormInterface $form, \Closure $translate, array $messages, callable $save): Response
    {
        $outcome = self::handle($request, $form, $translate, $messages, $save);

        return $outcome instanceof Response ? $outcome : self::page($request, $twig, $page['template'], $page['context'], $form, $outcome);
    }

    /**
     * The revision a save compares: none for a new record, and an empty one, which never matches, when the field is missing.
     *
     * @param array<string, mixed> $data
     */
    public static function revision(array $data, bool $existing): ?string
    {
        if (!$existing) {
            return null;
        }

        return is_string($data['revision'] ?? null) ? $data['revision'] : '';
    }

    /**
     * @template T
     * @param FormInterface<T> $form
     * @return array<string, mixed>
     */
    public static function data(FormInterface $form): array
    {
        $data = $form->getData();
        if (!is_array($data)) {
            throw new \UnexpectedValueException('The submitted form has no data.');
        }
        $fields = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $fields[$key] = $value;
            }
        }
        return $fields;
    }
}
