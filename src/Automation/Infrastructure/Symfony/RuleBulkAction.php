<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony;

use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\GraphRule;
use Kadupul\Automation\Domain\TreeRule;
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
 * The confirm-then-apply flow of a bulk action on the rules selected on a
 * Graph Rule or Tree Rule list. A GET shows the selection with a CSRF-protected
 * form carrying the selection and each rule's revision; the POST applies the
 * action. The selection travels as ids[] in the URL, so its shape and
 * existence are checked before the form.
 *
 * The console and realm checks stay in each action controller, where the
 * entry-point classifier reads them; this runs once the actor is admitted.
 */
final readonly class RuleBulkAction
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    /** The rule tables key their rows by an unsigned mediumint. */
    private const int MAX_ID = 16777215;

    public function __construct(
        private FormFactoryInterface $forms,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {}

    public function handle(Request $request, string $operation, int $actor, RuleBulkActionSpec $spec): Response
    {
        try {
            $ids = self::ids($request->query->all()['ids'] ?? null, $spec);
        } catch (\InvalidArgumentException $error) {
            // An empty or oversized selection is told apart from a malformed one, all before any read.
            return $this->message($spec, $error->getMessage(), 400);
        }
        try {
            $selected = ($spec->find)($ids);
        } catch (\Throwable) {
            return $this->message($spec, $spec->unavailable, 502);
        }
        if (count($selected) !== count($ids)) {
            return $this->message($spec, $spec->missing, 404);
        }
        $form = $this->forms->create($spec->formType, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_map(static fn(GraphRule|TreeRule $rule): string => $rule->revision, $selected), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ] + ($spec->duplicate ? ['name_format' => $spec->nameFormat] : []), [
            'duplicate' => $spec->duplicate,
            'action' => $this->urls->generate($spec->route, ['operation' => $operation, 'ids' => $ids]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($this->translator->trans($spec->unexpected, [], $spec->domain)));
            }
            if ($form->isValid()) {
                try {
                    $data = self::data($form);
                    $revisions = AutomationBulkAction::revisions($ids, AutomationBulkAction::field($data, 'selection'), AutomationBulkAction::field($data, 'revisions'), $spec->invalid);
                    ($spec->apply)($ids, $revisions, AutomationBulkAction::field($data, 'name_format'));
                    return new RedirectResponse($this->urls->generate($spec->returnRoute), 303, self::HEADERS);
                } catch (AutomationTemplateAccessDenied $error) {
                    return $this->message($spec, 'Access denied.', $error->unauthenticated ? 401 : 403);
                } catch (\InvalidArgumentException $error) {
                    $status = str_contains($error->getMessage(), 'changed since') ? 409 : (str_contains($error->getMessage(), 'no longer exist') ? 404 : 422);
                    $form->addError(new FormError($this->translator->trans($error->getMessage(), [], $spec->domain)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($this->translator->trans($spec->uncertain, [], $spec->domain)));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $this->twig->render($spec->template, [
            'operation' => $operation,
            'rules' => array_values($selected),
            'form' => $form->createView(),
        ]), $status, self::HEADERS);
    }

    /** A plain response for a request refused before any form is shown. */
    private function message(RuleBulkActionSpec $spec, string $message, int $status): Response
    {
        return new Response($this->translator->trans($message, [], $spec->domain), $status, self::HEADERS);
    }

    /**
     * The list submits ids[] in the query string; anything but a short list of decimal IDs is refused.
     *
     * @return list<int> ascending and distinct
     */
    private static function ids(mixed $raw, RuleBulkActionSpec $spec): array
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
        $ids = [];
        foreach ($raw as $id) {
            if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,7}\z/D', $id) !== 1 || (int) $id > self::MAX_ID) {
                throw new \InvalidArgumentException($spec->invalid);
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * @template T
     * @param FormInterface<T> $form
     * @return array<string, mixed>
     */
    private static function data(FormInterface $form): array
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
