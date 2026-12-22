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
use Kadupul\IdentityAccess\Domain\UserDomainEdit;
use Kadupul\IdentityAccess\Domain\UserDomainNotFound;
use Kadupul\IdentityAccess\Domain\UserDomainRejected;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Form\UserDomainActionType;
use Kadupul\IdentityAccess\Infrastructure\Symfony\Form\UserDomainSubmission;
use Kadupul\Navigation\Contract\Administration\ListSelection;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class UserDomainActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'user_domain';
    private const string UNAVAILABLE = 'Unable to load User Domains. Reload before retrying.';
    private const string NOT_FOUND = 'One or more selected User Domains no longer exist.';
    private const string STALE = 'One or more selected User Domains changed since you opened this page. Reload before retrying.';

    #[Route(
        '/administration/domains/actions/{operation}',
        name: 'user_domain_action',
        requirements: ['operation' => 'delete|disable|enable|make-default|duplicate'],
        defaults: ['_native_session' => 'console'],
        methods: ['GET', 'HEAD', 'POST'],
    )]
    #[IsGranted('KADUPUL_REALM_1')]
    public function __invoke(
        string $operation,
        Request $request,
        ConsoleAccess $console,
        UserDomainStore $store,
        FormFactoryInterface $forms,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
        UserDomainSubmission $submission,
    ): Response {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->text('Access denied.', 401, $translator);
        }

        $rawIds = $request->isMethod('POST')
            ? ($request->request->all()['user_domain_action']['selection'] ?? null)
            : ($request->query->all()['ids'] ?? ($request->query->all()['id'] ?? null));

        $ids = ListSelection::idsFromText($rawIds, UserDomainEdit::ID_MAX);
        if ($ids === null) {
            return $this->text('Invalid User Domain selection.', 400, $translator);
        }
        if ($ids === []) {
            return $this->text('Select at least one User Domain.', 400, $translator);
        }
        if (count($ids) > UserDomainEdit::MAX_SELECTION) {
            return $this->text('Select up to %count% rows at a time.', 400, $translator, ['%count%' => UserDomainEdit::MAX_SELECTION]);
        }
        if ($operation === 'make-default' && count($ids) > 1) {
            return $this->text('Select a single User Domain to make default.', 400, $translator);
        }

        try {
            $items = $store->select($operation, $ids);
        } catch (UserDomainNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (UserDomainRejected $error) {
            return $this->text($error->getMessage(), 400, $translator, $error->parameters);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
        }

        $revisions = [];
        foreach ($items as $item) {
            $revisions[$item['id']] = $item['revision'];
        }

        $defaults = [
            'selection' => implode(',', array_keys($revisions)),
            'revisions' => json_encode($revisions, JSON_THROW_ON_ERROR),
            'title_format' => '<domain_title> (1)',
        ];

        $form = $forms->create(UserDomainActionType::class, $defaults, [
            'operation' => $operation,
            'action' => $urls->generate('user_domain_action', ['operation' => $operation]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted()) {
            $submission->refuseExtraFields($form);
            $submittedRevisions = ListSelection::revisionsFromJson($form->get('revisions')->getData(), $ids);
            if ($submittedRevisions === null) {
                $submission->addError($form, 'Invalid User Domain selection.');
            }
            if ($form->isValid() && $submittedRevisions !== null) {
                try {
                    $outcome = $submission->save($form, function () use ($form, $store, $urls, $actor, $operation, $submittedRevisions): Response {
                        /** @var array<string, mixed> $data */
                        $data = $form->getData();
                        $titleFormat = is_string($data['title_format'] ?? null) ? $data['title_format'] : '';
                        $store->apply($actor->id, $operation, $submittedRevisions, $titleFormat);

                        return new RedirectResponse($urls->generate('admin_user_domains'), 303, self::HEADERS);
                    }, self::STALE, 'Action outcome is uncertain. Reload before retrying.');
                } catch (UserDomainAccessDenied) {
                    return $this->text('Access denied.', 403, $translator);
                } catch (UserDomainNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                }
                if ($outcome instanceof Response) {
                    return $outcome;
                }
                $status = $outcome;
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('identity_access/user_domain_action.html.twig', [
            'operation' => $operation,
            'items' => $items,
            'form' => $form->createView(),
        ]), $status, self::HEADERS);
    }

    /** @param array<string, string|int> $params */
    private function text(string $message, int $status, TranslatorInterface $translator, array $params = []): Response
    {
        return new Response($translator->trans($message, $params, self::DOMAIN), $status, self::HEADERS);
    }
}
