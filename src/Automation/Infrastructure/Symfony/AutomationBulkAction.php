<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony;

use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Infrastructure\Symfony\Form\AutomationBulkActionType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The confirm-then-apply flow of a bulk action on rows selected on an
 * automation list. A GET shows the selection with a CSRF-protected form
 * carrying the selection and each row's revision; the POST applies the
 * action. The selection travels as ids[] in the URL, so its shape and
 * existence are checked before the form.
 */
final readonly class AutomationBulkAction
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private FormFactoryInterface $forms,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {}

    /**
     * Runs after the controller has admitted the actor: the console and realm
     * checks stay in each action, where the entry-point classifier reads them.
     */
    public function handle(Request $request, int $actor, AutomationBulkActionSpec $spec): Response
    {
        try {
            $ids = self::ids($request->query->all()['ids'] ?? null, $spec);
        } catch (\InvalidArgumentException $error) {
            // An empty or oversized selection is told apart from a malformed one, all before any read.
            return $this->message($spec, $error->getMessage(), 400);
        }
        try {
            $selected = ($spec->find)($ids);
            $initial = ($spec->formData)($ids);
        } catch (\Throwable) {
            return $this->message($spec, $spec->unavailable, 502);
        }
        if (count($selected) !== count($ids)) {
            return $this->message($spec, $spec->missing, 404);
        }
        $form = $this->forms->create(AutomationBulkActionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_map(static fn(array $row): string => $row['revision'], $selected), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ] + $initial, $spec->formOptions + [
            'action' => $this->urls->generate($spec->route, $spec->routeParameters + ['ids' => $ids]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($this->translator->trans('Unexpected fields were submitted.', [], 'automation')));
            }
            if ($form->isValid()) {
                try {
                    $data = self::data($form);
                    $revisions = self::revisions($ids, self::field($data, 'selection'), self::field($data, 'revisions'), $spec->invalid);
                    $response = ($spec->apply)($actor, $ids, $revisions, $data);
                    return $response ?? new RedirectResponse($this->urls->generate($spec->returnRoute), 303, self::HEADERS);
                } catch (AutomationTemplateAccessDenied $error) {
                    return $this->message($spec, 'Access denied.', $error->unauthenticated ? 401 : 403);
                } catch (\InvalidArgumentException $error) {
                    $status = str_contains($error->getMessage(), 'changed since') ? 409 : (str_contains($error->getMessage(), 'no longer exist') ? 404 : 422);
                    $form->addError(new FormError($this->translator->trans($error->getMessage(), [], 'automation')));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($this->translator->trans($spec->uncertain, [], 'automation')));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $this->twig->render($spec->template, $spec->templateParameters + [
            'item_names' => array_values(array_map(static fn(array $row): string => $row['name'], $selected)),
            'form' => $form->createView(),
        ]), $status, self::HEADERS);
    }

    /** A plain response for a request refused before any form is shown. */
    public function message(AutomationBulkActionSpec $spec, string $message, int $status): Response
    {
        return new Response($this->translator->trans($message, [], 'automation'), $status, self::HEADERS);
    }

    /**
     * The list submits ids[] in the query string; anything but a short list of decimal IDs is refused.
     *
     * @return non-empty-list<int> ascending and distinct
     */
    public static function ids(mixed $raw, AutomationBulkActionSpec $spec): array
    {
        if ($raw === null || $raw === []) {
            throw new \InvalidArgumentException($spec->empty);
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new \InvalidArgumentException($spec->invalid);
        }
        if (count($raw) > $spec->maxSelection) {
            throw new \InvalidArgumentException($spec->tooMany);
        }
        $digits = strlen((string) $spec->maxId);
        $ids = [];
        foreach ($raw as $id) {
            if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,' . ($digits - 1) . '}\z/D', $id) !== 1 || (int) $id > $spec->maxId) {
                throw new \InvalidArgumentException($spec->invalid);
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * The posted selection must be the one in the URL, with one revision per selected row.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public static function revisions(array $ids, string $selection, string $revisions, string $invalid): array
    {
        try {
            $submitted = json_decode($selection, false, 2, JSON_THROW_ON_ERROR);
            $decoded = json_decode($revisions, true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException($invalid);
        }
        if ($submitted !== $ids || !is_array($decoded) || array_keys($decoded) !== $ids) {
            throw new \InvalidArgumentException($invalid);
        }
        $expected = [];
        foreach ($decoded as $id => $revision) {
            if (!is_string($revision)) {
                throw new \InvalidArgumentException($invalid);
            }
            $expected[(int) $id] = $revision;
        }
        return $expected;
    }

    /** @param array<string, mixed> $data */
    public static function field(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * @template T
     * @param FormInterface<T> $form
     * @return array<string, mixed>
     */
    private static function data(FormInterface $form): array
    {
        $data = $form->getData();
        $fields = [];
        foreach (is_array($data) ? $data : [] as $key => $value) {
            if (is_string($key)) {
                $fields[$key] = $value;
            }
        }
        return $fields;
    }
}
