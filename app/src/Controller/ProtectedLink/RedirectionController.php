<?php

namespace App\Controller\ProtectedLink;

use App\Entity\ProtectedLink;
use App\Enum\RedirectDecision;
use App\Repository\ProtectedLinkRepository;
use App\Service\RedirectionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class RedirectionController extends AbstractController
{
    public function __construct(
        private ProtectedLinkRepository $protectedLinkRepository,
        private RedirectionService $redirectionService,
    ) {
    }

    #[Route(path: '/i/' . '{token}', name: 'protected_link_redirect', methods: ['GET'])]
    public function redirectProtectedLink(string $token): Response
    {
        $link = $this->protectedLinkRepository->findOneByToken($token);

        $decision = $this->redirectionService->checkLink($link);

        // Redirect according to the decision
        if ($decision === RedirectDecision::ALLOW) {
            $this->redirectionService->trackVisit($link, $decision);

            return $this->redirect($link->getDestination());
        } elseif ($decision === RedirectDecision::WARN) {
            $this->redirectionService->trackVisit($link, $decision);

            return $this->render('redirect_rule/confirm.html.twig', [
                'destination' => $link->getDestination(),
                'decision' => RedirectDecision::WARN->value,
            ]);
        } else {
            $this->redirectionService->trackVisit($link, RedirectDecision::BLOCK);

            return $this->render('redirect_rule/confirm.html.twig', [
                'destination' => $link->getDestination(),
                'decision' => RedirectDecision::BLOCK->value,
            ]);
        }
    }
}
