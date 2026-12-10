<?php

namespace App\EventListener;

use App\Entity\Announcement;
use App\Entity\Appointment;
use App\Entity\Feedback;
use App\Entity\Notification;
use App\Entity\OfficeDocumentColumn;
use App\Entity\OfficeDocumentRecord;
use App\Entity\OfficeDocumentSheet;
use App\Entity\OfficeMessage;
use App\Entity\User;
use App\Realtime\RealtimeEvents;
use App\Realtime\Topics;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Turns saved changes into real-time signals (sent after the request succeeds, see
 * RealtimeFlushListener). Removed entities are described before Doctrine forgets their ids.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::postRemove)]
class RealtimeEntityListener
{
    /** @var array<int, array{0: string, 1: list<string>, 2: array<string, mixed>}> */
    private array $removing = [];

    public function __construct(private readonly RealtimeEvents $events, private readonly Security $security)
    {
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->recordFor($args->getObject());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->recordFor($args->getObject());
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $entity = $args->getObject();
        if (null !== $signal = $this->describe($entity)) {
            $this->removing[spl_object_id($entity)] = $signal;
        }
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $key = spl_object_id($args->getObject());
        if (isset($this->removing[$key])) {
            $this->events->record(...$this->removing[$key]);
            unset($this->removing[$key]);
        }
    }

    private function recordFor(object $entity): void
    {
        if (null !== $signal = $this->describe($entity)) {
            $this->events->record(...$signal);
        }
    }

    /**
     * @return array{0: string, 1: list<string>, 2: array<string, mixed>}|null
     */
    private function describe(object $entity): ?array
    {
        return match (true) {
            $entity instanceof Notification => ['notification.changed', [Topics::user((int) $entity->getRecipient()->getId())], []],
            $entity instanceof OfficeMessage => ['chat.message', [Topics::user((int) $entity->getRecipient()->getId()), Topics::user((int) $entity->getSender()->getId())],
                ['from' => $entity->getSender()->getId(), 'to' => $entity->getRecipient()->getId()]],
            $entity instanceof Appointment => ['appointment.changed', [Topics::user((int) $entity->getStudent()->getId()), Topics::unit((int) $entity->getUnit()->getId())],
                ['id' => $entity->getId(), 'unit' => $entity->getUnit()->getId()]],
            $entity instanceof Announcement => ['announcement.changed', [Topics::ANNOUNCEMENTS], ['id' => $entity->getId()]],
            $entity instanceof Feedback => ['feedback.changed', [Topics::user((int) $entity->getStudent()->getId()), Topics::unit((int) $entity->getUnit()->getId())],
                ['id' => $entity->getId(), 'unit' => $entity->getUnit()->getId()]],
            $entity instanceof OfficeDocumentRecord => $this->document($entity->getUnit()->getId(), $entity->getSheet()->getId(), $entity->getId()),
            $entity instanceof OfficeDocumentColumn => $this->document($entity->getUnit()->getId(), $entity->getSheet()->getId(), null),
            $entity instanceof OfficeDocumentSheet => $this->document($entity->getUnit()->getId(), $entity->getId(), null),
            default => null,
        };
    }

    /** @return array{0: string, 1: list<string>, 2: array<string, mixed>} */
    private function document(?int $unit, ?int $sheet, ?int $record): array
    {
        $user = $this->security->getUser();

        return ['document.changed', [Topics::unit((int) $unit)], [
            'sheet' => $sheet,
            'record' => $record,
            'by' => $user instanceof User ? $user->getFullName() : null,
            'byId' => $user instanceof User ? $user->getId() : null,
        ]];
    }
}
