<?php

namespace App\Service;

use App\Dto\MarketplaceQuery;
use App\Entity\User;
use App\Repository\AnnouncementRepository;
use App\Repository\AppointmentRepository;
use App\Repository\DocumentationGuideRepository;
use App\Repository\DocumentRequestRepository;
use App\Repository\MarketplaceProductRepository;
use App\Repository\NotificationRepository;
use App\Repository\OfficeDocumentRecordRepository;
use App\Security\DocumentationGuideVoter;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Searches the records a signed-in user may already see (their own requests, their office's register,
 * announcements, guides and marketplace listings) and returns links to them.
 */
class GlobalSearch
{
    public const MIN_LENGTH = 2;
    private const PER_GROUP = 5;

    public function __construct(
        private readonly DocumentRequestRepository $documents,
        private readonly AppointmentRepository $appointments,
        private readonly AnnouncementRepository $announcements,
        private readonly DocumentationGuideRepository $guides,
        private readonly MarketplaceProductRepository $products,
        private readonly OfficeDocumentRecordRepository $records,
        private readonly NotificationRepository $notifications,
        private readonly UrlGeneratorInterface $urls,
        private readonly AuthorizationCheckerInterface $security,
    ) {
    }

    /** @return list<array{group: string, items: list<array{title: string, subtitle: string, href: string}>}> */
    public function search(User $user, string $term): array
    {
        $term = trim($term);
        if (mb_strlen($term) < self::MIN_LENGTH) {
            return [];
        }
        $needle = mb_strtolower($term);
        // isGranted follows the role hierarchy; getRoles() alone misses inherited roles.
        $staff = $this->security->isGranted('ROLE_STAFF');
        $groups = [];

        if ($staff) {
            $scope = StaffScope::for($user);
            $documents = $this->documents->findForStaff($scope->unit, $scope->campus, $scope->directorateCode);
            $appointments = $this->appointments->findForStaff($scope->unit, $scope->campus, $scope->directorateCode);
            $groups[] = $this->group('Office register', $this->records->forOfficial($user), $needle, fn ($r) => [
                $r->getParticular(), $r->getCampus()?->getName(), $r->getUnit()->getName(), $r->getReceivedBy(), $r->getReleasedBy(), $r->getStatus()?->label(), $r->getAmount(),
                $r->getReceivedAt()?->format('Y-m-d M j, Y'), $r->getReleasedAt()?->format('Y-m-d M j, Y'),
            ], fn ($r) => [
                $r->getParticular(),
                \sprintf('%s · %s · %s', $r->getCampus()?->getName(), $r->getStatus()?->label(), $r->getReceivedAt()?->format('M j, Y')),
                $this->urls->generate('office_document_show', ['id' => $r->getId()]),
            ]);
            $documentRoute = 'staff_document_show';
            $appointmentRoute = 'staff_appointment_show';
            $announcementRoute = 'staff_announcements';
        } else {
            $documents = $this->documents->findForStudent($user);
            $appointments = $this->appointments->findForStudent($user);
            $documentRoute = 'portal_document_show';
            $appointmentRoute = 'portal_appointment_show';
            $announcementRoute = 'portal_announcements';
        }

        $groups[] = $this->group('Document requests', $documents, $needle, fn ($d) => [
            $d->getReferenceCode(), $d->getDocumentTypeName(), $d->getPurpose(), $d->getStatus()->label(), $d->getStudent()->getFullName(), $d->getCampus()->getName(),
        ], fn ($d) => [
            $d->getReferenceCode().' · '.$d->getDocumentTypeName(),
            \sprintf('%s · %s', $d->getStudent()->getFullName(), $d->getStatus()->label()),
            $this->urls->generate($documentRoute, ['id' => $d->getId()]),
        ]);
        $groups[] = $this->group('Appointments', $appointments, $needle, fn ($a) => [
            $a->getReferenceCode(), $a->getPurpose(), $a->getTopic(), $a->getStatus()->label(), $a->getStudent()->getFullName(), $a->getUnit()->getName(), $a->getScheduledAt()->format('M j, Y'),
        ], fn ($a) => [
            $a->getReferenceCode().' · '.($a->getTopic() ?: $a->getPurpose()),
            \sprintf('%s · %s · %s', $a->getUnit()->getName(), $a->getScheduledAt()->format('M j, Y g:i A'), $a->getStatus()->label()),
            $this->urls->generate($appointmentRoute, ['id' => $a->getId()]),
        ]);
        $groups[] = $this->group('Announcements', $this->announcements->visibleFor($user->getCampus(), 200, $staff), $needle, fn ($n) => [
            $n->getTitle(), $n->getBody(),
        ], fn ($n) => [
            $n->getTitle(), $n->getPublishedAt()->format('M j, Y'), $this->urls->generate($announcementRoute),
        ]);
        if ($this->security->isGranted(DocumentationGuideVoter::VIEW)) {
            $groups[] = $this->group('Documentation guides', $this->guides->findBy([], ['updatedAt' => 'DESC']), $needle, fn ($g) => [
                $g->getTitle(), $g->getBody(),
            ], fn ($g) => [
                $g->getTitle(), 'Updated '.$g->getUpdatedAt()->format('M j, Y'), $this->urls->generate('documentation_show', ['id' => $g->getId()]),
            ]);
        }
        $groups[] = $this->group('Notifications', $this->notifications->latestFor($user, 100), $needle, static fn ($n) => [$n->getTitle(), $n->getBody()], fn ($n) => [
            $n->getTitle(), $n->getCreatedAt()->format('M j, Y g:i A'), $n->getLink() ?: $this->urls->generate($staff ? 'notifications_index' : 'portal_notifications'),
        ]);
        $groups[] = $this->group('Marketplace', $this->products->search(new MarketplaceQuery(q: mb_substr($term, 0, 120)))['products'], $needle, static fn ($p) => [$p->getName(), $p->getDescription()], fn ($p) => [
            $p->getName(), '₱ '.number_format((float) $p->getPrice(), 2).' · '.$p->getSeller()->getFullName(), $this->urls->generate('marketplace_show', ['id' => $p->getId()]),
        ]);

        return array_values(array_filter($groups, static fn (array $group): bool => [] !== $group['items']));
    }

    /**
     * @param iterable<object>                $rows
     * @param callable(object): list<?string> $haystack
     * @param callable(object): array{0: string, 1: string, 2: string} $present
     *
     * @return array{group: string, items: list<array{title: string, subtitle: string, href: string}>}
     */
    private function group(string $label, iterable $rows, string $needle, callable $haystack, callable $present): array
    {
        $items = [];
        foreach ($rows as $row) {
            if (!str_contains(mb_strtolower(implode(' ', array_filter($haystack($row), static fn ($value): bool => null !== $value && '' !== $value))), $needle)) {
                continue;
            }
            [$title, $subtitle, $href] = $present($row);
            $items[] = ['title' => $title, 'subtitle' => $subtitle, 'href' => $href];
            if (\count($items) >= self::PER_GROUP) {
                break;
            }
        }

        return ['group' => $label, 'items' => $items];
    }
}
