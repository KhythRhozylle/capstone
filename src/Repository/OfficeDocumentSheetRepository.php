<?php

namespace App\Repository;

use App\Entity\OfficeDocumentRecord;
use App\Entity\OfficeDocumentSheet;
use App\Entity\SasUnit;
use App\Entity\User;
use App\Service\StaffScope;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OfficeDocumentSheet> */
class OfficeDocumentSheetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OfficeDocumentSheet::class);
    }

    /** @return list<OfficeDocumentSheet> */
    public function forUnit(SasUnit $unit): array
    {
        return $this->findBy(['unit' => $unit], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * Sheets of other offices the official may see because of a wider scope (directors, VPSAS).
     * Only sheets that hold records are listed, so empty tabs of every office do not crowd the page.
     *
     * @return list<OfficeDocumentSheet>
     */
    public function othersWithRecords(User $user, ?SasUnit $own): array
    {
        $scope = StaffScope::for($user);
        if (!$scope->unrestricted && null === $scope->directorateCode) {
            return [];
        }
        $query = $this->createQueryBuilder('s')
            ->join('s.unit', 'u')->addSelect('u')
            ->andWhere('EXISTS (SELECT 1 FROM '.OfficeDocumentRecord::class.' r WHERE r.sheet = s AND r.archivedAt IS NULL)')
            ->orderBy('u.name', \SortDirection::Ascending)->addOrderBy('s.position', \SortDirection::Ascending)->addOrderBy('s.id', \SortDirection::Ascending);
        if (null !== $own) {
            $query->andWhere('s.unit != :own')->setParameter('own', $own);
        }
        if ($scope->directorateCode) {
            $query->join('u.directorate', 'd')->andWhere('d.code = :directorate')->andWhere('u.code != :vpsas')
                ->setParameter('directorate', $scope->directorateCode)->setParameter('vpsas', 'VPSAS');
        }

        return $query->getQuery()->getResult();
    }

    public function nextPosition(SasUnit $unit): int
    {
        return 1 + (int) $this->createQueryBuilder('s')->select('MAX(s.position)')->andWhere('s.unit = :unit')->setParameter('unit', $unit)->getQuery()->getSingleScalarResult();
    }

    public function nameTaken(SasUnit $unit, string $name, ?int $exceptId = null): bool
    {
        $query = $this->createQueryBuilder('s')->select('COUNT(s.id)')
            ->andWhere('s.unit = :unit')->andWhere('LOWER(s.name) = :name')
            ->setParameter('unit', $unit)->setParameter('name', mb_strtolower($name));
        if (null !== $exceptId) {
            $query->andWhere('s.id != :id')->setParameter('id', $exceptId);
        }

        return (int) $query->getQuery()->getSingleScalarResult() > 0;
    }
}
