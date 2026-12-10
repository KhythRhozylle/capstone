<?php

namespace App\Repository;

use App\Entity\Campus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Campus> */
class CampusRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Campus::class);
    }

    /** @return list<Campus> */
    public function alphabetical(): array
    {
        return $this->createQueryBuilder('c')->orderBy('c.name', \SortDirection::Ascending)->getQuery()->getResult();
    }

    public function nameTaken(string $name, ?int $exceptId = null): bool
    {
        $query = $this->createQueryBuilder('c')->select('COUNT(c.id)')->andWhere('LOWER(c.name) = :name')->setParameter('name', mb_strtolower($name));
        if (null !== $exceptId) {
            $query->andWhere('c.id != :id')->setParameter('id', $exceptId);
        }

        return (int) $query->getQuery()->getSingleScalarResult() > 0;
    }
}
