<?php

namespace App\Controller;

use App\Entity\RedirectRule;
use App\Form\RedirectRuleType;
use App\Repository\RedirectRuleRepository;
use App\Service\Referrer;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

#[IsGranted('ROLE_SUPER_ADMIN')]
#[Route(path: '/redirect-rules', condition: "env('FEATURE_FLAG_LINK_PROTECTION') == 'true'")]
final class RedirectRuleController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RedirectRuleRepository $redirectRuleRepository,
        private Referrer $referrer,
    ) {
    }

    #[Route('/', name: 'list_redirect_rules')]
    public function index(Request $request, PaginatorInterface $paginator): Response
    {
        $redirectRulesQuery = $this->redirectRuleRepository->getSearchQuery(
            searchKey: $request->query->getString('search', '')
        );

        $perPage = (int) $this->getParameter('app.per_page_global');
        $perPage = $request->getSession()->has('perPage') ? $request->getSession()->get('perPage') : $perPage;

        $redirectRules = $paginator->paginate(
            $redirectRulesQuery,
            $request->query->getInt('page', 1),
            $perPage,
            [
                'defaultSortFieldName' => 'rr.created',
                'defaultSortDirection' => 'asc',
            ]
        );

        return $this->render('redirect_rule/index.html.twig', [
            'redirectRules' => $redirectRules,
        ]);
    }

    #[Route(path: '/new', name: 'create_redirect_rule', methods: 'GET|POST')]
    public function new(Request $request): Response
    {
        $redirectRule = new RedirectRule();

        $form = $this->createForm(RedirectRuleType::class, $redirectRule, [
            'action' => $this->generateUrl('create_redirect_rule'),
            'csrf_token_id' => 'create-redirect-rule',
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $redirectRule = $form->getData();

            $this->entityManager->persist($redirectRule);
            $this->entityManager->flush();
            $this->addFlash('success', new TranslatableMessage('Message.Flash.newRuleCreated'));

            return $this->redirectToRoute('list_redirect_rules');
        }

        return $this->render('redirect_rule/new.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route(path: '/{id}/edit', name: 'edit_redirect_rule', methods: 'GET|POST')]
    public function update(
        Request $request,
        RedirectRule $redirectRule,
    ): Response {
        $form = $this->createForm(RedirectRuleType::class, $redirectRule, [
            'action' => $this->generateUrl('edit_redirect_rule', ['id' => $redirectRule->getId()]),
            'csrf_token_id' => 'edit-redirect-rule',
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($redirectRule);
            $this->entityManager->flush();

            $this->addFlash('success', new TranslatableMessage('Message.Flash.ruleUpdated'));

            return $this->redirectToRoute('list_redirect_rules');
        }

        return $this->render('redirect_rule/edit.html.twig', [
            'form' => $form,
            'rule' => $redirectRule,
        ]);
    }

    #[Route(path: '/{id}/delete', name: 'delete_redirect_rule', methods: 'POST')]
    public function delete(
        Request $request,
        RedirectRule $redirectRule,
    ): Response {
        $csrfToken = $request->request->getString('_token', '');

        if (!$this->isCsrfTokenValid('redirect-rules', $csrfToken)) {
            $this->addFlash('error', new TranslatableMessage('Generics.flash.invalidCsrfToken'));
            return $this->redirectToRoute('list_redirect_rules');
        }

        $this->entityManager->remove($redirectRule);
        $this->entityManager->flush();

        return $this->redirectToRoute('list_redirect_rules');
    }

    #[Route(path: '/batchDelete', name: 'redirect_rules_batch_delete', methods: 'POST')]
    public function batchDeleteEmail(Request $request): Response
    {
        $csrfToken = $request->request->getString('_csrf_token', '');

        if (!$this->isCsrfTokenValid('delete redirect rule', $csrfToken)) {
            $this->addFlash('error', new TranslatableMessage('Generics.flash.invalidCsrfToken'));
            return $this->redirect($this->referrer->get());
        }

        foreach ($request->request->all('id') as $id) {
            $redirectRule = $this->redirectRuleRepository->find($id);
            if ($redirectRule) {
                $this->entityManager->remove($redirectRule);
            }
        }
        $this->entityManager->flush();

        return $this->redirect($this->referrer->get());
    }
}
