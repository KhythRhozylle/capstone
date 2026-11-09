<?php

namespace App\Service;

use App\Entity\Feedback;
use App\Enum\AppointmentMode;
use App\Enum\AppointmentStatus;
use Doctrine\ORM\EntityManagerInterface;

class DashboardStats
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return array<string, mixed> */
    public function compile(): array
    {
        return [
            'students' => $this->count('App\Entity\User', 'u', 'JOIN u.studentProfile p'),
            'appointments' => $this->count('App\Entity\Appointment'),
            'documents' => $this->count('App\Entity\DocumentRequest'),
            'campusComparison' => $this->campusComparison(),
            'appointmentsByMode' => $this->appointmentsByMode(),
            'appointmentsByStatus' => $this->appointmentsByStatus(),
            'satisfaction' => $this->satisfaction(),
        ];
    }

    /** @return array{overall: array{average: float|null, responses: int, distribution: array<int, int>}, byUnit: list<array{unit: string, average: float, responses: int}>} */
    private function satisfaction(): array
    {
        $feedback = $this->em->getRepository(Feedback::class);

        return ['overall' => $feedback->overall(), 'byUnit' => $feedback->summaryByUnit()];
    }

    private function count(string $class, string $alias = 'e', string $join = ''): int
    {
        return (int) $this->em->createQuery(\sprintf('SELECT COUNT(%s.id) FROM %s %s %s', $alias, $class, $alias, $join))->getSingleScalarResult();
    }

    /** @return list<array{name: string, appointments: int, documents: int}> */
    private function campusComparison(): array
    {
        $campuses = $this->em->createQuery('SELECT c.id, c.name FROM App\Entity\Campus c ORDER BY c.name')->getResult();
        $totals = [];
        foreach (['appointments' => 'Appointment', 'documents' => 'DocumentRequest'] as $key => $entity) {
            $totals[$key] = array_column($this->em->createQuery(
                'SELECT IDENTITY(e.campus) AS campus, COUNT(e.id) AS total FROM App\\Entity\\'.$entity.' e GROUP BY e.campus'
            )->getArrayResult(), 'total', 'campus');
        }
        $rows = [];
        foreach ($campuses as $campus) {
            $row = ['name' => $campus['name']];
            foreach ($totals as $key => $counts) {
                $row[$key] = (int) ($counts[$campus['id']] ?? 0);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array<string, int> */
    private function appointmentsByMode(): array
    {
        return $this->groupedCounts('Appointment', 'mode', AppointmentMode::cases());
    }

    /** @return array<string, int> */
    private function appointmentsByStatus(): array
    {
        return $this->groupedCounts('Appointment', 'status', AppointmentStatus::cases());
    }

    /** @param list<\BackedEnum> $cases
     * @return array<string, int>
     */
    private function groupedCounts(string $entity, string $field, array $cases): array
    {
        $counts = [];
        foreach ($this->em->createQuery('SELECT e.'.$field.' AS value, COUNT(e.id) AS total FROM App\\Entity\\'.$entity.' e GROUP BY e.'.$field)->getArrayResult() as $row) {
            $value = $row['value'] instanceof \BackedEnum ? $row['value']->value : $row['value'];
            $counts[$value] = (int) $row['total'];
        }
        $out = [];
        foreach ($cases as $case) {
            $out[$case->label()] = $counts[$case->value] ?? 0;
        }

        return $out;
    }
}