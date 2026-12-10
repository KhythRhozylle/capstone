<?php

namespace App\Service;

use App\Entity\Announcement;
use App\Entity\User;
use App\Enum\AnnouncementScope;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class AnnouncementPublisher
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly UserRepository $users,
        private readonly AppNotifier $notifier,
        private readonly AnnouncementAccess $access,
        private readonly UrlGeneratorInterface $urls,
        private readonly OfficeProfileContext $profiles,
    ) {
    }

    /** Saves the author's changes. Readers were notified when it was published, so no new notifications are sent. */
    public function update(Announcement $announcement, User $actor): void
    {
        if (!$this->access->canManage($actor, $announcement)) {
            throw new AccessDeniedException('Only the person who posted this announcement can change it.');
        }
        if (!$this->access->canPublishScope($actor, $announcement->getScope())) {
            throw new AccessDeniedException('You cannot publish announcements for this audience.');
        }
        if (AnnouncementScope::Campus === $announcement->getScope() && null === $announcement->getCampus()) {
            throw new \DomainException('Choose a campus for a campus announcement.');
        }
        if (AnnouncementScope::Campus !== $announcement->getScope()) {
            $announcement->setCampus(null);
        }
        $announcement->markUpdated();
        $this->manager->flush();
    }

    public function delete(Announcement $announcement, User $actor): void
    {
        if (!$this->access->canManage($actor, $announcement)) {
            throw new AccessDeniedException('Only the person who posted this announcement can delete it.');
        }
        $this->manager->remove($announcement);
        $this->manager->flush();
    }

    public function publish(Announcement $announcement, User $actor): void
    {
        if (!$this->access->canPublishScope($actor, $announcement->getScope())) {
            throw new AccessDeniedException('You cannot publish announcements for this audience.');
        }
        if (AnnouncementScope::Campus === $announcement->getScope() && null === $announcement->getCampus()) {
            throw new \DomainException('Choose a campus for a campus announcement.');
        }

        $announcement->setPublishedBy($actor);
        $announcement->setAuthorProfile($this->profiles->supports($actor) ? $this->profiles->current($actor)->value : null);
        if (AnnouncementScope::Campus !== $announcement->getScope()) {
            $announcement->setCampus(null);
        }
        $this->manager->persist($announcement);
        $this->manager->flush();

        if (AnnouncementScope::Offices === $announcement->getScope()) {
            $recipients = array_filter($this->users->findAll(), $this->access->isOffice(...));
            $route = 'staff_announcements';
        } else {
            $recipients = array_filter(
                $this->users->findByRole('ROLE_STUDENT'),
                static fn (User $student): bool => AnnouncementScope::Campus !== $announcement->getScope()
                    || $student->getCampus()?->getId() === $announcement->getCampus()?->getId(),
            );
            $route = 'portal_announcements';
        }

        $this->notifier->notifyMany(
            $recipients,
            $announcement->getTitle(),
            $announcement->getBody(),
            $this->urls->generate($route),
        );
    }
}
