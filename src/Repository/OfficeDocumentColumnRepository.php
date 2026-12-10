<?php

namespace App\Repository;

use App\Entity\OfficeDocumentColumn;
use App\Entity\User;
use App\Service\StaffScope;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OfficeDocumentColumn> */
class OfficeDocumentColumnRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OfficeDocumentColumn::class);
    }

    /** @return list<OfficeDocumentColumn> */
    public function forOfficial(User $user, bool $deleted = false): array
    {
        $scope = StaffScope::for($user);
        $query = $this->createQueryBuilder('r')
            ->join('r.unit', 'u')->addSelect('u')
            ->orderBy('r.id', \SortDirection::Ascending);
        $query->andWhere($deleted ? 'r.deletedAt IS NOT NULL' : 'r.deletedAt IS NULL');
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

    /** @return list<OfficeDocumentColumn> The live custom columns of one register tab. */
    public function forSheet(\App\Entity\OfficeDocumentSheet $sheet): array
    {
        return $this->findBy(['sheet' => $sheet, 'deletedAt' => null], ['id' => 'ASC']);
    }

    /** Permanently drops deleted columns of this register that used this name, so the name can be reused. */
    public function purgeDeletedNamed(\App\Entity\OfficeDocumentSheet $sheet, string $label): void
    {
        foreach ($this->findBy(['sheet' => $sheet, 'label' => $label]) as $old) {
            if (null !== $old->getDeletedAt()) {
                $this->getEntityManager()->remove($old);
            }
        }
        $this->getEntityManager()->flush();
    }
}
