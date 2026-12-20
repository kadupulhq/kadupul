<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Application\Port\UserDomainStore;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Domain\UserDomainAccessDenied;
use Kadupul\IdentityAccess\Domain\UserDomainConflict;
use Kadupul\IdentityAccess\Domain\UserDomainEdit;
use Kadupul\IdentityAccess\Domain\UserDomainNotFound;
use Kadupul\IdentityAccess\Domain\UserDomainRejected;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Form\UserDomainEditType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class UserDomainEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'user_domain';
    private const string UNAVAILABLE = 'Unable to load the User Domain. Reload before retrying.';
    private const string NOT_FOUND = 'User Domain not found.';
    private const string STALE = 'The User Domain changed since you opened this page. Reload before retrying.';

    #[Route('/administration/domains/new', name: 'user_domain_create', defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/administration/domains/{id}/edit', name: 'user_domain_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_1')]
    public function __invoke(
        Request $request,
        ConsoleAccess $console,
        UserDomainStore $store,
        FormFactoryInterface $forms,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
        int $id = 0,
    ): Response {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        if ($id > UserDomainEdit::ID_MAX) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        }

        $query = $request->query->all();
        if (isset($query['saved']) && !is_string($query['saved'])) {
            return $this->text('Invalid User Domain request.', 400, $translator);
        }

        try {
            $state = $store->find($id);
        } catch (UserDomainNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }

        $form = $forms->create(UserDomainEditType::class, $state->formData(), [
            'state' => $state,
            'action' => $urls->generate($id === 0 ? 'user_domain_create' : 'user_domain_edit', $id === 0 ? [] : ['id' => $id]),
            'csrf_token_id' => $id === 0 ? 'user_domain_create' : 'user_domain_edit',
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted()) {
            if (self::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    /** @var array<string, mixed> $data */
                    $data = $form->getData();
                    $revision = is_string($data['revision'] ?? null) && $data['revision'] !== '' ? $data['revision'] : null;
                    if ($id > 0 && ($revision === null || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1)) {
                        throw new UserDomainRejected('Invalid User Domain request.');
                    }
                    $savedId = $store->save($actor->id, $id, $state->edit($data), $id === 0 ? null : $revision);

                    return new RedirectResponse($urls->generate('user_domain_edit', [
                        'id' => $savedId,
                        'saved' => '1',
                    ]), 303, self::HEADERS);
                } catch (UserDomainRejected $error) {
                    $target = $error->field !== null && $form->has($error->field) ? $form->get($error->field) : $form;
                    $target->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (UserDomainConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                } catch (UserDomainAccessDenied) {
                    return $this->text('Access denied.', 403, $translator);
                } catch (UserDomainNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                }
            }
        }

        $saved = $request->isMethod('GET') && ($query['saved'] ?? null) === '1';

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('identity_access/user_domain_edit.html.twig', [
            'state' => $state,
            'form' => $form->createView(),
            'saved' => $saved,
        ]), $status, self::HEADERS);
    }

    /**
     * @template T
     * @param FormInterface<T> $form
     */
    private static function hasExtraData(FormInterface $form): bool
    {
        if ($form->getExtraData() !== []) {
            return true;
        }
        foreach ($form as $child) {
            if (self::hasExtraData($child)) {
                return true;
            }
        }

        return false;
    }

    private function text(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }
}
