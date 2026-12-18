<?php

namespace App\Repository;

use App\Entity\ProtectedLinkVisit;
use App\Enum\RedirectDecision;
use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends BaseRepository<ProtectedLinkVisit>
 */
class ProtectedLinkVisitRepository extends BaseRepository
{
    private const SINCE_DAYS = 30;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProtectedLinkVisit::class);
    }

    public function getCountByCategory(
        RedirectDecision $decision,
        int $sinceDays = self::SINCE_DAYS,
    ): int {
        $fromDate = (new DateTimeImmutable())->modify('-' . $sinceDays . ' days');

        return (int) $this->createQueryBuilder('plv')
            ->select('COUNT(plv.id)')
            ->andWhere('plv.decision = :decision')
            ->setParameter('decision', $decision->value)
            ->andWhere('plv.createdAt > :since')
            ->setParameter('since', $fromDate)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }
}
