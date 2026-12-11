<?php

namespace App\Controller\ProtectedLink;

use App\Entity\ProtectedLink;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class RedirectionController extends AbstractController
{
    #[Route(path: ProtectedLink::PATH_PREFIX . '{token}', name: 'protected_link_redirect', methods: ['GET'])]
    public function show(string $token): Response
    {
        return $this->redirect('/');
    }
}
