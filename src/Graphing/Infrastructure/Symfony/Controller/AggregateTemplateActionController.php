<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\AggregateTemplateEditing;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\Form\AggregateTemplateActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Confirms, then applies, Delete on the aggregate templates selected on the
 * list. One confirmation and one worker call cover the whole selection. The
 * selection and the CSRF token are checked before any write; the only worker
 * call before that is the read that builds the page.
 */
final readonly class AggregateTemplateActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'aggregate_template';
    private const string INVALID = 'Invalid Aggregate Template selection.';

    #[Route('/templates/aggregates/actions/{operation}', name: 'aggregate_template_action', requirements: ['operation' => 'delete'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, AggregateTemplateEditorAccess $access, AggregateTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], self::DOMAIN), 401, self::HEADERS);
        }
        try {
            $access->authorize();
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        try {
            $ids = self::ids($request->query->all()['ids'] ?? null);
            $selected = $editing->select($ids);
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\InvalidArgumentException $error) {
            // An empty or oversized selection is told apart from a malformed one, all before any read.
            return $this->message($error->getMessage(), 400, $translator);
        } catch (AggregateTemplateNotFound) {
            return $this->message('One or more selected Aggregate Templates no longer exist.', 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        $form = $forms->create(AggregateTemplateActionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_column($selected, 'revision', 'id'), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ], ['action' => $urls->generate('aggregate_template_action', ['operation' => $operation, 'ids' => $ids])]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $data = $form->getData();
                    $editing->delete(new AggregateTemplateSelection(self::revisions($ids, self::field($data, 'selection'), self::field($data, 'revisions'))));

                    return new RedirectResponse($urls->generate('admin_aggregate_templates'), 303, self::HEADERS);
                } catch (AggregateTemplateAccessDenied $error) {
                    return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (AggregateTemplateNotFound) {
                    return $this->message('One or more selected Aggregate Templates no longer exist.', 404, $translator);
                } catch (AggregateTemplateConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans('The selected Aggregate Templates changed since you opened this page. Reload before retrying.', [], self::DOMAIN)));
                } catch (\InvalidArgumentException) {
                    $form->addError(new FormError($translator->trans(self::INVALID, [], self::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Delete outcome is uncertain. Check the Aggregate Template list before retrying.', [], self::DOMAIN)));
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/aggregate_template_action.html.twig', [
            'templates' => $selected, 'form' => $form->createView(),
        ]), $status, self::HEADERS);
    }

    private function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }

    /** A worker that did not answer, on a read: the caller may retry. */
    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans('Unable to load the selected Aggregate Templates. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }

    /** @param array<mixed> $data */
    private static function field(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * The list submits ids[] in the query string; anything but a short list of decimal IDs is refused.
     *
     * @return list<int> ascending and distinct
     */
    private static function ids(mixed $raw): array
    {
        if ($raw === null || $raw === []) {
            throw new \InvalidArgumentException('Select at least one Aggregate Template.');
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        if (count($raw) > AggregateTemplateSelection::MAX) {
            throw new \InvalidArgumentException('Select at most 100 Aggregate Templates at a time.');
        }
        foreach ($raw as $id) {
            if (!is_string($id)) {
                throw new \InvalidArgumentException(self::INVALID);
            }
        }
        try {
            // A repeated checkbox is one template.
            return AggregateTemplateSelection::validateIds(array_values(array_unique($raw)));
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException(self::INVALID);
        }
    }

    /**
     * The posted selection must be the one in the URL, with one revision per selected template.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private static function revisions(array $ids, string $selection, string $revisions): array
    {
        try {
            $submitted = json_decode($selection, false, 2, JSON_THROW_ON_ERROR);
            $decoded = json_decode($revisions, true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        if ($submitted !== $ids || !is_array($decoded) || array_keys($decoded) !== $ids) {
            throw new \InvalidArgumentException(self::INVALID);
        }

        $expected = [];
        foreach ($decoded as $id => $revision) {
            if (!is_string($revision)) {
                throw new \InvalidArgumentException(self::INVALID);
            }
            $expected[(int) $id] = $revision;
        }

        return $expected;
    }
}
