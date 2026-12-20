<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Application\Port\DataTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataTemplateConflict;
use Kadupul\Graphing\Domain\DataTemplateNotFound;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\Graphing\Infrastructure\Symfony\Form\DataTemplateActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class DataTemplateActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'data_template';
    private const string INVALID = 'Invalid Data Template selection.';

    #[Route('/templates/data-sources/actions/{operation}', name: 'data_template_action', requirements: ['operation' => 'delete|duplicate|change-profile'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_11')]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, DataTemplateAccess $access, DataTemplateEditorGateway $gateway, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        if ($console->consoleActor() === null) {
            return $this->message('Access denied.', 401, $translator);
        }
        try {
            $actor = $access->authorize();
        } catch (DataTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        try {
            $ids = TemplateSelectionForm::ids(
                $request->query->all()['ids'] ?? null,
                'Select at least one Data Template.',
                'Select at most 100 Data Templates at a time.',
                self::INVALID,
                DataTemplateSelection::validateIds(...),
            );
            $snapshot = $gateway->select($actor->id, $ids);
        } catch (DataTemplateAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\InvalidArgumentException $error) {
            return $this->message($error->getMessage(), 400, $translator);
        } catch (DataTemplateNotFound) {
            return $this->message('One or more selected Data Templates no longer exist.', 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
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
            if (TemplateEditorForm::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $this->apply($actor->id, $operation, $form->getData(), $ids, $gateway);

                    return new RedirectResponse($urls->generate('admin_data_templates'), 303, self::HEADERS);
                } catch (DataTemplateAccessDenied $error) {
                    return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (DataTemplateNotFound) {
                    return $this->message('One or more selected Data Templates no longer exist.', 404, $translator);
                } catch (DataTemplateConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans('The selected Data Templates changed since you opened this page. Reload before retrying.', [], self::DOMAIN)));
                } catch (DataTemplateRejected $error) {
                    $target = $error->field !== null && $form->has($error->field) ? $form->get($error->field) : $form;
                    $target->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (\InvalidArgumentException) {
                    $form->addError(new FormError($translator->trans(self::INVALID, [], self::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans(match ($operation) {
                        'duplicate' => 'Duplicate outcome is uncertain. Check the Data Template list before retrying.',
                        'change-profile' => 'Change Profile outcome is uncertain. Check the Data Template list before retrying.',
                        default => 'Delete outcome is uncertain. Check the Data Template list before retrying.',
                    }, [], self::DOMAIN)));
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/data_template_action.html.twig', [
            'operation' => $operation,
            'templates' => $selected,
            'form' => $form->createView(),
            'used' => $used,
        ]), $status, self::HEADERS);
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

    private function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }

    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans('Unable to load the selected Data Templates. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }
}
