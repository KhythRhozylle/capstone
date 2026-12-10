<?php

namespace App\EventListener;

use App\Entity\DocumentRequest;
use App\Entity\OfficeDocumentColumn;
use App\Entity\OfficeDocumentRecord;
use App\Entity\OfficeDocumentSheet;
use App\Entity\OfficeDocumentStatus;
use App\Entity\SasUnit;
use App\Service\ActivityActor;
use App\Service\ActivityContext;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Document-level monitoring: when document records, register tabs, columns, statuses or document requests are saved,
 * describes what changed (with the values before and after) for the request's activity log entry. The entry is
 * filed under the office that owns the document, so each office keeps its own document history.
 */
#[AsDoctrineListener(event: Events::onFlush)]
class DocumentActivityRecorder
{
    /** Readable names of the fields worth showing; anything else (timestamps, ordering) is left out. */
    private const FIELDS = [
        OfficeDocumentRecord::class => ['particular' => 'Particular', 'amount' => 'Amount', 'receivedAt' => 'Date received', 'receivedBy' => 'Received by', 'releasedAt' => 'Date released', 'releasedBy' => 'Released by', 'status' => 'Status', 'campus' => 'Campus', 'sheet' => 'Register tab', 'archivedAt' => 'Archived'],
        OfficeDocumentSheet::class => ['name' => 'Name', 'color' => 'Colour'],
        OfficeDocumentColumn::class => ['label' => 'Label', 'type' => 'Type', 'deletedAt' => 'Removed'],
        OfficeDocumentStatus::class => ['label' => 'Label', 'color' => 'Colour', 'releasing' => 'Marks as released'],
        DocumentRequest::class => ['status' => 'Status', 'purpose' => 'Purpose', 'releasedAt' => 'Date released'],
    ];

    /** The most specific change wins when one action saves several things. */
    private const PRIORITY = [OfficeDocumentRecord::class => 50, DocumentRequest::class => 40, OfficeDocumentColumn::class => 30, OfficeDocumentSheet::class => 20, OfficeDocumentStatus::class => 10];

    public function __construct(private readonly ActivityContext $context)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $manager = $args->getObjectManager();
        $work = $manager->getUnitOfWork();
        foreach ($work->getScheduledEntityInsertions() as $entity) {
            $this->describe($manager, $entity, 'created', []);
        }
        foreach ($work->getScheduledEntityUpdates() as $entity) {
            $this->describe($manager, $entity, 'updated', $work->getEntityChangeSet($entity));
        }
        foreach ($work->getScheduledEntityDeletions() as $entity) {
            $this->describe($manager, $entity, 'deleted', []);
        }
    }

    /** @param array<string, array{0: mixed, 1: mixed}> $changeSet */
    private function describe(EntityManagerInterface $manager, object $entity, string $event, array $changeSet): void
    {
        $class = $entity::class;
        if (!isset(self::FIELDS[$class])) {
            return;
        }
        $changes = [];
        foreach ($changeSet as $field => [$before, $after]) {
            if ('extraData' === $field && $entity instanceof OfficeDocumentRecord) {
                $changes += $this->extraChanges($manager, (array) $before, (array) $after);
                continue;
            }
            if (!isset(self::FIELDS[$class][$field])) {
                continue;
            }
            [$old, $new] = [self::format($before), self::format($after)];
            if ($old !== $new) {
                $changes[self::FIELDS[$class][$field]] = [$old, $new];
            }
        }
        if ('updated' === $event && [] === $changes) {
            return;
        }
        $unit = match (true) {
            $entity instanceof OfficeDocumentRecord, $entity instanceof OfficeDocumentSheet, $entity instanceof OfficeDocumentColumn, $entity instanceof DocumentRequest => $entity->getUnit(),
            default => null,
        };
        [$type, $summary] = $this->summary($entity, $event, $changes);
        $this->context->describe(self::PRIORITY[$class], $type, 'created' === $event ? $entity : null, 'created' === $event ? null : $entity->getId(), $summary, $changes, $unit?->getId(), $unit?->getName(), ActivityActor::directorateOf($unit));
    }

    /**
     * @param array<string, array{0: ?string, 1: ?string}> $changes
     *
     * @return array{0: string, 1: string}
     */
    private function summary(object $entity, string $event, array $changes): array
    {
        $verb = ['created' => 'Added', 'updated' => 'Updated', 'deleted' => 'Deleted'][$event];

        return match (true) {
            $entity instanceof OfficeDocumentRecord => ['Document record', match (true) {
                isset($changes['Archived']) => (null === $changes['Archived'][1] ? 'Restored' : 'Archived').' document record “'.self::short($entity->getParticular()).'”',
                isset($changes['Status']) && 1 === \count($changes) => 'Changed the status of “'.self::short($entity->getParticular()).'” to '.$changes['Status'][1],
                isset($changes['Register tab']) && 1 === \count($changes) => 'Moved “'.self::short($entity->getParticular()).'” to '.$changes['Register tab'][1],
                default => $verb.' document record “'.self::short($entity->getParticular()).'”'.('created' === $event ? ' in '.$entity->getSheet()->getName() : ''),
            }],
            $entity instanceof DocumentRequest => ['Document request', isset($changes['Status'])
                ? 'Changed document request '.$entity->getReferenceCode().' to '.$changes['Status'][1]
                : $verb.' document request '.$entity->getReferenceCode()],
            $entity instanceof OfficeDocumentSheet => ['Register tab', isset($changes['Name']) && 'updated' === $event ? 'Renamed register tab to '.$entity->getName() : $verb.' register tab '.$entity->getName()],
            $entity instanceof OfficeDocumentColumn => ['Register column', isset($changes['Removed']) ? (null === $changes['Removed'][1] ? 'Restored' : 'Removed').' column '.$entity->getLabel() : $verb.' column '.$entity->getLabel().' in '.$entity->getSheet()->getName()],
            $entity instanceof OfficeDocumentStatus => ['Document status', $verb.' status option '.$entity->getLabel()],
            default => ['Record', $verb.' a record'],
        };
    }

    /**
     * Custom columns are stored by column id; show them under the column's name.
     *
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    private function extraChanges(EntityManagerInterface $manager, array $before, array $after): array
    {
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            [$old, $new] = [self::format($before[$key] ?? null), self::format($after[$key] ?? null)];
            if ($old === $new) {
                continue;
            }
            $label = is_numeric($key) ? $manager->getRepository(OfficeDocumentColumn::class)->find((int) $key)?->getLabel() : null;
            $changes[$label ?? 'Field '.$key] = [$old, $new];
        }

        return $changes;
    }

    private static function format(mixed $value): ?string
    {
        $text = match (true) {
            null === $value, '' === $value => null,
            $value instanceof \DateTimeInterface => $value->format('M j, Y'),
            $value instanceof \BackedEnum => method_exists($value, 'label') ? $value->label() : (string) $value->value,
            \is_bool($value) => $value ? 'Yes' : 'No',
            $value instanceof SasUnit, $value instanceof OfficeDocumentSheet => $value->getName(),
            $value instanceof OfficeDocumentStatus => $value->getLabel(),
            \is_object($value) && method_exists($value, '__toString') => (string) $value,
            \is_scalar($value) => (string) $value,
            default => null,
        };

        return null === $text ? null : mb_substr($text, 0, 300);
    }

    private static function short(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        return mb_strlen($text) > 60 ? mb_substr($text, 0, 57).'…' : $text;
    }
}
