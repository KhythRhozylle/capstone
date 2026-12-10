<?php

namespace App\Repository;

use App\Entity\OfficeDocumentRecord;
use App\Entity\OfficeDocumentSheet;
use App\Entity\User;
use App\Service\StaffScope;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OfficeDocumentRecord> */
class OfficeDocumentRecordRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OfficeDocumentRecord::class);
    }

    /** @return array{active: int, archived: int} */
    public function countsForSheet(OfficeDocumentSheet $sheet): array
    {
        return $this->countsBySheet([$sheet])[$sheet->getId()];
    }

    /**
     * Record counts of several tabs in one query, keyed by sheet id.
     *
     * @param list<OfficeDocumentSheet> $sheets
     *
     * @return array<int, array{active: int, archived: int}>
     */
    public function countsBySheet(array $sheets): array
    {
        $counts = [];
        foreach ($sheets as $sheet) {
            $counts[$sheet->getId()] = ['active' => 0, 'archived' => 0];
        }
        if ([] === $counts) {
            return [];
        }
        $rows = $this->createQueryBuilder('r')
            ->select('IDENTITY(r.sheet) AS sheet', 'CASE WHEN r.archivedAt IS NULL THEN 0 ELSE 1 END AS archived', 'COUNT(r.id) AS total')
            ->andWhere('r.sheet IN (:sheets)')->setParameter('sheets', array_keys($counts))
            ->groupBy('sheet', 'archived')->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $counts[(int) $row['sheet']][(int) $row['archived'] ? 'archived' : 'active'] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * The records the official may see, optionally limited to one register tab.
     *
     * @return list<OfficeDocumentRecord>
     */
    public function forOfficial(User $user, bool $archived = false, ?OfficeDocumentSheet $sheet = null): array
    {
        $scope = StaffScope::for($user);
        $query = $this->createQueryBuilder('r')
            ->join('r.unit', 'u')->addSelect('u')
            ->join('r.campus', 'c')->addSelect('c')
            ->orderBy('r.id', \SortDirection::Descending);
        $query->andWhere($archived ? 'r.archivedAt IS NOT NULL' : 'r.archivedAt IS NULL');
        if ($archived) {
            $query->orderBy('r.archivedAt', \SortDirection::Descending);
        }
        if (null !== $sheet) {
            $query->andWhere('r.sheet = :sheet')->setParameter('sheet', $sheet);
        }
        if ($scope->directorateCode) {
            $query->join('u.directorate', 'd')->andWhere('d.code = :directorate')->andWhere('u.code != :vpsas')
                ->setParameter('directorate', $scope->directorateCode)->setParameter('vpsas', 'VPSAS');
        } elseif (!$scope->unrestricted) {
            if (null === $scope->unit) {
                return [];
            }
            $query->andWhere('r.unit = :unit')->setParameter('unit', $scope->unit);
        }

        return $query->getQuery()->getResult();
    }
}
