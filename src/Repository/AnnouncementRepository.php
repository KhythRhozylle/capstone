<?php

namespace App\Repository;

use App\Entity\Announcement;
use App\Entity\Campus;
use App\Enum\AnnouncementScope;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Announcement> */
class AnnouncementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Announcement::class);
    }

    /** @return list<Announcement> */
    public function forArchiveView(\DateTimeImmutable $cutoff, bool $archived, bool $includeOffices = false): array
    {
        $query = $this->createQueryBuilder('a')
            ->andWhere('a.publishedAt '.($archived ? '<=' : '>').' :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->orderBy('a.publishedAt', \SortDirection::Descending);
        $this->restrictScope($query, null, $includeOffices);

        return $query->getQuery()->getResult();
    }

    /** @return list<Announcement> */
    public function visibleFor(?Campus $campus, int $limit = 20, bool $includeOffices = false): array
    {
        $query = $this->createQueryBuilder('a')
            ->orderBy('a.publishedAt', \SortDirection::Descending)
            ->setMaxResults($limit);
        $this->restrictScope($query, $campus, $includeOffices);

        return $query->getQuery()->getResult();
    }

    /** @return list<Announcement> */
    public function latestUniversityWide(int $limit = 3): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.scope = :scope')
            ->setParameter('scope', AnnouncementScope::University)
            ->orderBy('a.publishedAt', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    private function restrictScope(QueryBuilder $query, ?Campus $campus, bool $includeOffices): void
    {
        $campusScope = 'a.scope = :campusScope';
        if ($campus instanceof Campus) {
            $campusScope = '('.$campusScope.' AND a.campus = :campus)';
            $query->setParameter('campus', $campus);
        }
        $scopes = ['a.scope = :university', $campusScope];
        $query->setParameter('university', AnnouncementScope::University)
            ->setParameter('campusScope', AnnouncementScope::Campus);
        if ($includeOffices) {
            $scopes[] = 'a.scope = :offices';
            $query->setParameter('offices', AnnouncementScope::Offices);
        }
        $query->andWhere('('.implode(' OR ', $scopes).')');
    }
}
