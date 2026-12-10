<?php

namespace App\Repository;

use App\Entity\Appointment;
use App\Entity\Campus;
use App\Entity\DocumentRequest;
use App\Entity\Feedback;
use App\Entity\ServiceRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Feedback> */
class FeedbackRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Feedback::class);
    }

    public function forSubject(Appointment|ServiceRequest|DocumentRequest $subject): ?Feedback
    {
        $field = match (true) {
            $subject instanceof Appointment => 'appointment',
            $subject instanceof ServiceRequest => 'serviceRequest',
            $subject instanceof DocumentRequest => 'documentRequest',
        };

        return $this->findOneBy([$field => $subject]);
    }

    /**
     * Average rating and number of responses for each unit that has been rated, best rated first.
     *
     * @return list<array{unit: string, average: float, responses: int}>
     */
    public function summaryByUnit(): array
    {
        $rows = $this->getEntityManager()->createQuery(
            'SELECT u.name AS unit, AVG(COALESCE(f.score, f.rating)) AS average, COUNT(f.id) AS responses
             FROM App\Entity\Feedback f JOIN f.unit u
             GROUP BY u.id, u.name
             ORDER BY average DESC, responses DESC'
        )->getArrayResult();

        return array_map(static fn (array $row): array => [
            'unit' => (string) $row['unit'],
            'average' => round((float) $row['average'], 2),
            'responses' => (int) $row['responses'],
        ], $rows);
    }

    /**
     * All feedback within a scope, for the statistics: the offices a person oversees (null = every office), their
     * campus, and optionally one office and a period.
     *
     * @return list<Feedback>
     */
    public function inScope(?array $unitIds, ?Campus $campus, ?int $unitId = null, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): array
    {
        $query = $this->createQueryBuilder('f')->addSelect('u', 'student')->join('f.unit', 'u')->join('f.student', 'student')
            ->orderBy('f.createdAt', \SortDirection::Descending);
        if (null !== $unitIds) {
            $query->andWhere('IDENTITY(f.unit) IN (:units)')->setParameter('units', $unitIds ?: [-1]);
        }
        if (null !== $unitId) {
            $query->andWhere('IDENTITY(f.unit) = :unit')->setParameter('unit', $unitId);
        }
        if ($campus) {
            $query->andWhere('student.campus = :campus')->setParameter('campus', $campus);
        }
        if (null !== $from) {
            $query->andWhere('f.createdAt >= :from')->setParameter('from', $from->setTime(0, 0));
        }
        if (null !== $to) {
            $query->andWhere('f.createdAt < :to')->setParameter('to', $to->setTime(0, 0)->modify('+1 day'));
        }

        return $query->getQuery()->getResult();
    }

    /** @return list<Feedback> the feedback this person has sent, newest first */
    public function sentBy(\App\Entity\User $respondent): array
    {
        return $this->createQueryBuilder('f')->addSelect('u')->join('f.unit', 'u')
            ->andWhere('f.student = :respondent')->setParameter('respondent', $respondent)
            ->orderBy('f.createdAt', \SortDirection::Descending)->getQuery()->getResult();
    }

    /** Whether this person already rated the office's service in general since the given time. */
    public function hasGeneralSince(\App\Entity\User $respondent, \App\Entity\SasUnit $unit, \DateTimeImmutable $since): bool
    {
        return null !== $this->createQueryBuilder('f')->select('f.id')
            ->andWhere('f.student = :respondent')->andWhere('f.unit = :unit')->andWhere('f.kind = :general')->andWhere('f.createdAt >= :since')
            ->setParameter('respondent', $respondent)->setParameter('unit', $unit)->setParameter('general', \App\Enum\FeedbackKind::General)->setParameter('since', $since)
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    /** @return list<Feedback> */
    public function forUnits(?array $unitIds, ?Campus $campus = null): array
    {
        $query = $this->createQueryBuilder('f')->orderBy('f.createdAt', \SortDirection::Descending)->setMaxResults(100);
        if (null !== $unitIds) {
            $query->andWhere('IDENTITY(f.unit) IN (:units)')->setParameter('units', $unitIds ?: [-1]);
        }

        if ($campus) {
            $query->join('f.student', 'student')->andWhere('student.campus = :campus')->setParameter('campus', $campus);
        }

        return $query->getQuery()->getResult();
    }

    /** @return array{average: float|null, responses: int, distribution: array<int, int>} */
    public function overall(?array $unitIds = null, ?Campus $campus = null): array
    {
        $distribution = array_fill_keys([5, 4, 3, 2, 1], 0);
        // The average uses each response's exact score (the mean of its answers); the distribution its rounded rating.
        $query = $this->createQueryBuilder('f')->select('f.rating AS rating, COUNT(f.id) AS total, SUM(COALESCE(f.score, f.rating)) AS scoreSum')->groupBy('f.rating');
        if (null !== $unitIds) {
            $query->andWhere('IDENTITY(f.unit) IN (:units)')->setParameter('units', $unitIds ?: [-1]);
        }
        if ($campus) {
            $query->join('f.student', 'student')->andWhere('student.campus = :campus')->setParameter('campus', $campus);
        }
        $rows = $query->getQuery()->getArrayResult();
        $sum = 0;
        $count = 0;
        foreach ($rows as $row) {
            $distribution[(int) $row['rating']] = (int) $row['total'];
            $sum += (float) $row['scoreSum'];
            $count += (int) $row['total'];
        }

        return [
            'average' => $count ? round($sum / $count, 2) : null,
            'responses' => $count,
            'distribution' => $distribution,
        ];
    }
}
