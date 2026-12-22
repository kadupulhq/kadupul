<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Application\Port\DataTemplateEditorGateway;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataTemplateActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class DataTemplateActionController
{
    private const string DOMAIN = 'data_template';
    private const string INVALID = 'Invalid Data Template selection.';
    private const string UNAVAILABLE = 'Unable to load the selected Data Templates. Reload before retrying.';
    private const string NOT_FOUND = 'One or more selected Data Templates no longer exist.';
    private const string STALE = 'The selected Data Templates changed since you opened this page. Reload before retrying.';

    #[Route('/templates/data-sources/actions/{operation}', name: 'data_template_action', requirements: ['operation' => 'delete|duplicate|change-profile'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_11')]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, DataTemplateAccess $access, DataTemplateEditorGateway $gateway, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }

        try {
            $ids = TemplateSelectionForm::ids(
                $request->query->all()['ids'] ?? null,
                'Select at least one Data Template.',
                'Select at most 100 Data Templates at a time.',
                self::INVALID,
                DataTemplateSelection::validateIds(...),
            );
        } catch (\InvalidArgumentException $error) {
            return $page->text($error->getMessage(), 400);
        }

        $snapshot = $page->read(fn(): array => $gateway->select($actor->id, $ids), missing: self::NOT_FOUND);
        if ($snapshot instanceof Response) {
            return $snapshot;
        }

        $selected = $snapshot['templates'];
        $profiles = $snapshot['profiles'];
        $firstProfile = array_key_first($profiles);
        $defaultProfile = $firstProfile === null ? '' : (string) $firstProfile;

        $form = $forms->create(DataTemplateActionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_column($selected, 'revision', 'id'), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ] + match ($operation) {
            'duplicate' => ['title_format' => DataTemplateSelection::TITLE_FORMAT],
            'change-profile' => ['data_source_profile_id' => $defaultProfile],
            default => [],
        }, [
            'operation' => $operation,
            'profiles' => $profiles,
            'action' => $urls->generate('data_template_action', ['operation' => $operation, 'ids' => $ids]),
        ]);
        $form->handleRequest($request);

        $used = $operation === 'delete' && array_sum(array_column($selected, 'usage')) > 0;
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted() && !$used) {
            $page->refuseExtraFields($form);
            if ($form->isValid()) {
                $uncertain = match ($operation) {
                    'duplicate' => 'Duplicate outcome is uncertain. Check the Data Template list before retrying.',
                    'change-profile' => 'Change Profile outcome is uncertain. Check the Data Template list before retrying.',
                    default => 'Delete outcome is uncertain. Check the Data Template list before retrying.',
                };
                $outcome = $page->submit($form, function () use ($page, $form, $gateway, $actor, $operation, $ids, $urls): Response|int {
                    try {
                        $this->apply($actor->id, $operation, $form->getData(), $ids, $gateway);
                    } catch (\InvalidArgumentException) {
                        $form->addError($page->error(self::INVALID));

                        return 422;
                    }

                    return $page->redirect($urls->generate('admin_data_templates'));
                }, self::NOT_FOUND, self::STALE, $uncertain, target: TemplateEditorForm::named(...));
                if ($outcome instanceof Response) {
                    return $outcome;
                }
                $status = $outcome;
            }
        }

        return $page->html($request, fn(): string => $twig->render('graphing/data_template_action.html.twig', [
            'operation' => $operation,
            'templates' => $selected,
            'form' => $form->createView(),
            'used' => $used,
        ]), $status);
    }

    /**
     * @param array<mixed> $data
     * @param list<int> $ids
     */
    private function apply(int $actorId, string $operation, array $data, array $ids, DataTemplateEditorGateway $gateway): void
    {
        $selection = new DataTemplateSelection(TemplateSelectionForm::revisions(
            $ids,
            TemplateSelectionForm::field($data, 'selection'),
            TemplateSelectionForm::field($data, 'revisions'),
            self::INVALID,
        ));
        if ($operation === 'duplicate') {
            $gateway->duplicate($actorId, $selection, TemplateSelectionForm::field($data, 'title_format'));

            return;
        }
        if ($operation === 'change-profile') {
            $rawProfile = TemplateSelectionForm::field($data, 'data_source_profile_id');
            if (preg_match('/\A[1-9][0-9]{0,7}\z/D', $rawProfile) !== 1 || (int) $rawProfile > DataTemplateSelection::ID_MAX) {
                throw new DataTemplateRejected('Choose one of the offered values.', [], 'data_source_profile_id');
            }
            $gateway->changeProfile($actorId, $selection, (int) $rawProfile);

            return;
        }
        $gateway->delete($actorId, $selection);
    }

    private function page(TranslatorInterface $translator): ConsolePage
    {
        return new ConsolePage($translator, self::DOMAIN, self::UNAVAILABLE);
    }
}
