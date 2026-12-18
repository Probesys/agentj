<?php

namespace App\Controller\ProtectedLink;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class RedirectionController extends AbstractController
{
    public function __construct(
        #[Autowire(env: 'bool:FEATURE_FLAG_LINK_PROTECTION')]
        private bool $urlRewritingEnabled,
    ) {
    }

    #[Route(path: '/i/{token}', name: 'protected_link_redirect', methods: ['GET'])]
    public function show(string $token): Response
    {
        // If URL rewriting has been set off, allow all ProtectedLinks
        if (!$this->urlRewritingEnabled) {
            return $this->redirect('/');
        }

        return $this->redirect('/');
    }
}
