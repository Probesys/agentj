<?php

namespace App\Repository;

use App\Entity\ProtectedLink;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends BaseRepository<ProtectedLink>
 */
class ProtectedLinkRepository extends BaseRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProtectedLink::class);
    }

    public function findOneByToken(string $token): ?ProtectedLink
    {
        if (!ProtectedLink::isValidToken($token)) {
            return null;
        }

        return $this->findOneBy(['token' => $token]);
    }
}
