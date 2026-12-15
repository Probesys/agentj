<?php

namespace App\Controller\ProtectedLink;

use App\Enum\RedirectDecision;
use App\Repository\DomainRepository;
use App\Repository\ProtectedLinkRepository;
use App\Service\RedirectionService;
use App\Util\Email;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class RedirectionController extends AbstractController
{
    public function __construct(
        #[Autowire(env: 'bool:FEATURE_FLAG_LINK_PROTECTION')]
        private bool $isLinkProtectionEnabled,
        private ProtectedLinkRepository $protectedLinkRepository,
        private RedirectionService $redirectionService,
        private DomainRepository $domainRepository,
    ) {
    }

    #[Route(path: '/i/{token}', name: 'protected_link_redirect', methods: ['GET'])]
    public function redirectProtectedLink(string $token): Response
    {
        $link = $this->protectedLinkRepository->findOneByToken($token);

        // If link protection has been set off, allow all ProtectedLinks
        if (!$this->isLinkProtectionEnabled) {
            return $this->redirect($link->getDestination());
        }

        $decision = $this->redirectionService->checkLink($link);

        // Redirect according to the decision
        if ($decision === RedirectDecision::ALLOW) {
            $this->redirectionService->trackVisit($link, $decision);

            return $this->redirect($link->getDestination());
        } else {
            $this->redirectionService->trackVisit($link, $decision);

            $domain = $this->domainRepository->findOneByDomain(
                Email::extractDomain($link->getRecipient()),
            );

            return $this->render('redirect_rule/confirm.html.twig', [
                'destination' => $link->getDestination(),
                'decision' => $decision,
                'domain' => $domain,
            ]);
        }
    }
}
