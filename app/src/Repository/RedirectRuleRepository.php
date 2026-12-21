<?php

namespace App\Repository;

use App\Entity\RedirectRule;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Override;

/**
 * @extends BaseRepository<RedirectRule>
 */
class RedirectRuleRepository extends BaseRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RedirectRule::class);
    }

    /**
     * @return RedirectRule[]
     */
    #[Override]
    public function findAll(): array
    {
        return parent::findBy([], ['created' => 'ASC']);
    }

    /**
     * @return Query<RedirectRule>
     */
    public function getSearchQuery(string $searchKey = ''): Query
    {
        $queryBuilder = $this->createQueryBuilder('rr');

        if ($searchKey !== '') {
            $queryBuilder->andWhere('rr.matchingPattern LIKE :search')
                ->setParameter('search', '%' . $searchKey . '%');
        }

        return $queryBuilder->getQuery();
    }
}
