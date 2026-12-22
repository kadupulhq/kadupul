<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony;

use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The submitted save of a Graph or Data Source. An untemplated record is saved in two
 * steps: the first chooses what it is built from and leads on to the second.
 */
final readonly class RecordSave
{
    /** @param array<string, string> $editQuery what the editor's address keeps after a save */
    public function __construct(
        private ConsolePage $page,
        private UrlGeneratorInterface $urls,
        private string $createRoute,
        private string $editRoute,
        private string $invalid,
        private array $editQuery = [],
    ) {}

    /**
     * @param FormInterface<array<string, mixed>> $form the editor's form, whose data is its fields by name
     * @param \Closure(array<string, mixed>, string): array{id: int, changed: bool, untemplated_step: bool, host_id: int} $save
     * @return Response|int the redirect after a save, or the status to redraw the form with
     */
    public function apply(FormInterface $form, int $id, \Closure $save): Response|int
    {
        $data = $form->getData();
        $revision = is_string($data['revision'] ?? null) ? $data['revision'] : '';
        if ($id > 0 && !ConsolePage::isRevision($revision)) {
            $form->addError($this->page->error($this->invalid));

            return 422;
        }
        $saved = $save($data, $revision);
        if ($saved['untemplated_step']) {
            $next = $saved['host_id'] > 0 ? ['host_id' => $saved['host_id']] : [];

            return $this->page->redirect($this->urls->generate($this->createRoute, $next + ['untemplated' => '1']));
        }

        return $this->page->redirect($this->urls->generate($this->editRoute, ['id' => $saved['id'], 'saved' => $saved['changed'] ? '1' : 'unchanged'] + $this->editQuery));
    }
}
