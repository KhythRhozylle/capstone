<?php

namespace App\Service;

use Symfony\Contracts\Service\ResetInterface;

/**
 * What the current request changed, collected while it runs and written with its activity log entry: the affected
 * record, a readable description, the values before and after, and the office the record belongs to.
 * When one action changes several things (deleting a tab removes its records), the most specific one is kept.
 */
class ActivityContext implements ResetInterface
{
    /** @var array{priority: int, type: string, object: ?object, id: ?int, summary: string, changes: array<string, array{0: ?string, 1: ?string}>, unitId: ?int, office: ?string, directorate: ?string}|null */
    private ?array $subject = null;

    /**
     * @param object|null                                $object  the entity, so a new record's id can be read once it is saved
     * @param array<string, array{0: ?string, 1: ?string}> $changes
     */
    public function describe(int $priority, string $type, ?object $object, ?int $id, string $summary, array $changes, ?int $unitId, ?string $office, ?string $directorate): void
    {
        if (null !== $this->subject && $this->subject['priority'] >= $priority) {
            return;
        }
        $this->subject = ['priority' => $priority, 'type' => $type, 'object' => $object, 'id' => $id, 'summary' => $summary, 'changes' => $changes, 'unitId' => $unitId, 'office' => $office, 'directorate' => $directorate];
    }

    /** @return array{type: string, id: ?int, summary: string, changes: array<string, array{0: ?string, 1: ?string}>, unitId: ?int, office: ?string, directorate: ?string}|null */
    public function subject(): ?array
    {
        if (null === $this->subject) {
            return null;
        }
        $subject = $this->subject;
        $id = $subject['id'];
        if (null === $id && null !== $subject['object'] && method_exists($subject['object'], 'getId')) {
            $id = $subject['object']->getId();
        }
        unset($subject['object'], $subject['priority']);

        return ['id' => $id] + $subject;
    }

    public function reset(): void
    {
        $this->subject = null;
    }
}
