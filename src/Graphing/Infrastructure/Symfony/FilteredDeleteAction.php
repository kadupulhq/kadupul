<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony;

use Kadupul\Graphing\Domain\GprintPreset;
use Kadupul\Graphing\Domain\PaletteColor;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The confirm-then-delete flow of the rows selected on a filtered Graphing
 * list. A GET shows the selection and the rows that cannot be deleted; the
 * POST deletes them when the form carries the same selection and the
 * revisions it showed. The list's filters travel in the query and return with
 * the redirect.
 *
 * The console check stays in each controller, where the entry-point
 * classifier reads it; this runs once a console actor is present.
 */
final readonly class FilteredDeleteAction
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private FormFactoryInterface $forms,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {}

    /** Runs once the controller has authorized $actor, the ID of an actor with the feature's realm. */
    public function handle(Request $request, int $actor, FilteredDeleteActionSpec $spec): Response
    {
        try {
            $query = $request->query->all();
            $ids = self::ids($query['ids'] ?? null, $spec);
            unset($query['ids']);
            $filters = $query === [] ? [] : ($spec->filters)($query);
            $rows = ($spec->find)($ids);
        } catch (\Throwable $error) {
            $denial = ($spec->denial)($error);
            if ($denial !== null) {
                return $this->message($spec, 'Access denied.', $denial);
            }
            return $error instanceof \InvalidArgumentException
                ? $this->message($spec, $spec->invalid, 400)
                : $this->message($spec, $spec->unavailable, 502);
        }
        if (count($rows) !== count($ids)) {
            return $this->message($spec, $spec->missing, 404);
        }
        $used = array_values(array_filter($rows, static fn(GprintPreset|PaletteColor $row): bool => !$row->isDeletable()));
        $form = $this->forms->create($spec->formType, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_column(array_map(static fn(GprintPreset|PaletteColor $row): array => ['id' => $row->id, 'revision' => $row->revision], $rows), 'revision', 'id'), JSON_THROW_ON_ERROR),
        ], [
            'action' => $this->urls->generate($spec->route, ['ids' => $ids] + $filters),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($this->translator->trans($spec->unexpected, [], $spec->domain)));
            }
            $selected = json_decode(self::text($form->get('selection')->getData()), false, 8);
            if (!is_array($selected) || $selected !== $ids) {
                $form->addError(new FormError($this->translator->trans($spec->changed, [], $spec->domain)));
            }
            if ($used !== []) {
                $form->addError(new FormError($this->translator->trans($spec->inUse, [], $spec->domain)));
            }
            if ($form->isValid()) {
                try {
                    $revisions = json_decode(self::text($form->get('revisions')->getData()), true, 8, JSON_THROW_ON_ERROR);
                    if (!is_array($revisions) || count($revisions) !== count($ids)) {
                        throw new \InvalidArgumentException($spec->invalid);
                    }
                    ($spec->delete)($actor, $ids, $revisions);
                    return new RedirectResponse($this->urls->generate($spec->listRoute, ['deleted' => 1] + $filters), 303, self::HEADERS);
                } catch (\Throwable $error) {
                    $denial = ($spec->denial)($error);
                    if ($denial !== null) {
                        return $this->message($spec, 'Access denied.', $denial);
                    }
                    if ($error instanceof \InvalidArgumentException || $error instanceof \JsonException) {
                        $status = str_contains($error->getMessage(), 'changed since') ? 409 : 422;
                        $form->addError(new FormError($this->translator->trans($error->getMessage(), [], $spec->domain)));
                    } else {
                        $status = 502;
                        $form->addError(new FormError($this->translator->trans($spec->uncertain, [], $spec->domain)));
                    }
                }
            }
        }
        return new Response($this->twig->render($spec->template, [
            'presets' => $rows,
            'used' => $used,
            'form' => $form->createView(),
            'filters' => $filters,
        ]), $status, self::HEADERS);
    }

    private function message(FilteredDeleteActionSpec $spec, string $message, int $status): Response
    {
        return new Response($this->translator->trans($message, [], $spec->domain), $status, self::HEADERS);
    }

    /** @return list<int> ascending and distinct */
    private static function ids(mixed $raw, FilteredDeleteActionSpec $spec): array
    {
        if (!is_array($raw) || $raw === [] || count($raw) > $spec->maxSelection) {
            throw new \InvalidArgumentException($spec->invalid);
        }
        $ids = [];
        foreach ($raw as $id) {
            if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $id) !== 1) {
                throw new \InvalidArgumentException($spec->invalid);
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /** A hidden field's submitted text; anything else is not a selection or revisions. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
