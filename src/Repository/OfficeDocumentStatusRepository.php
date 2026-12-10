<?php

namespace App\Repository;

use App\Entity\OfficeDocumentStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OfficeDocumentStatus> */
class OfficeDocumentStatusRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OfficeDocumentStatus::class);
    }

    /** @return list<OfficeDocumentStatus> */
    public function ordered(): array
    {
        return $this->createQueryBuilder('s')->orderBy('s.id', \SortDirection::Ascending)->getQuery()->getResult();
    }

    public function labelTaken(string $label, ?int $exceptId = null): bool
    {
        $query = $this->createQueryBuilder('s')->select('COUNT(s.id)')->andWhere('LOWER(s.label) = :label')->setParameter('label', mb_strtolower($label));
        if (null !== $exceptId) {
            $query->andWhere('s.id != :id')->setParameter('id', $exceptId);
        }

        return (int) $query->getQuery()->getSingleScalarResult() > 0;
    }
}
