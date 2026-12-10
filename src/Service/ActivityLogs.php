<?php

namespace App\Service;

use App\Entity\AccountAuditLog;
use App\Entity\OfficeActivity;
use App\Entity\SasUnit;
use App\Entity\User;
use App\Repository\SasUnitRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Who may see which activity, as one uncategorized Activity logs list.
 *
 * - Everyone with a workspace sees their own activity.
 * - Office activity (document-level) follows the organization: a Unit Head sees their unit, a Director the offices
 *   and units of their directorate, the VPSAS office its own office. No one sees another office's documents.
 * - Administrators also see account management and security events in the same list.
 */
class ActivityLogs
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly StaffWorkspace $workspace,
        private readonly OfficeProfileContext $profiles,
        private readonly SasUnitRepository $units,
    ) {
    }

    /**
     * Offices whose document activity this person may monitor.
     *
     * @return list<SasUnit>
     */
    public function officeUnits(User $user): array
    {
        if (!$user->isActive()) {
            return [];
        }
        if ($this->profiles->supports($user)) {
            return array_values(array_filter([$this->units->findOneBy(['code' => SasPositions::VPSAS_OFFICE])]));
        }
        if (null !== StaffWorkspace::directorateCode($user)) {
            return $this->workspace->visibleUnits($user) ?? [];
        }
        if (\in_array('ROLE_UNIT_HEAD', $user->getRoles(), true) && null !== $user->getStaffUnit()) {
            return [$user->getStaffUnit()];
        }

        return [];
    }

    /**
     * Everything this person may see, in one list, newest first: their own actions; for Unit Heads and Directors,
     * the document activity of the offices they oversee; for administrators, user management and security events.
     *
     * @return array{items: list<array{userLabel: string, actionLabel: string, description: string, occurredAt: \DateTimeImmutable}>, page: int, pages: int, total: int}
     */
    public function combined(User $user, int $page, int $pageSize = 50): array
    {
        $units = array_map(static fn (SasUnit $unit): int => $unit->getId(), $this->officeUnits($user));
        $activity = $this->manager->createQueryBuilder()->select('a')->from(OfficeActivity::class, 'a')
            ->andWhere('a.accountId = :account OR (a.unitId IN (:units) AND a.category = :document AND a.statusCode < 400)')
            ->setParameter('account', $user->getId())->setParameter('units', [] === $units ? [0] : $units)->setParameter('document', OfficeActivity::CATEGORY_DOCUMENT);
        $this->actionsOnly($activity);

        $system = null;
        if ($user->isAdmin() && $user->isActive()) {
            // Own sign-ins and sign-outs are already among their own actions.
            $system = $this->manager->createQueryBuilder()->select('e')->from(AccountAuditLog::class, 'e')
                ->andWhere('e.actorId IS NULL OR e.actorId != :me OR e.action NOT IN (:own)')
                ->setParameter('me', $user->getId())->setParameter('own', [AccountAuditLog::LOGIN, AccountAuditLog::LOGOUT]);
        }

        $total = (int) (clone $activity)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult()
            + (null === $system ? 0 : (int) (clone $system)->select('COUNT(e.id)')->getQuery()->getSingleScalarResult());
        $pages = max(1, (int) ceil($total / $pageSize));
        $page = min(max(1, $page), $pages);
        // The newest entries of both logs up to this page, merged by time.
        $needed = $page * $pageSize;
        $rows = array_map(static fn (OfficeActivity $a): array => ['userLabel' => $a->getUserLabel(), 'actionLabel' => $a->getActionLabel(), 'description' => $a->getDescription(), 'occurredAt' => $a->getOccurredAt()],
            $activity->orderBy('a.occurredAt', 'DESC')->addOrderBy('a.id', 'DESC')->setMaxResults($needed)->getQuery()->getResult());
        if (null !== $system) {
            foreach ($system->orderBy('e.occurredAt', 'DESC')->addOrderBy('e.id', 'DESC')->setMaxResults($needed)->getQuery()->getResult() as $entry) {
                $rows[] = ['userLabel' => $entry->getActorName(), 'actionLabel' => $entry->getActionLabel(), 'description' => self::describe($entry), 'occurredAt' => $entry->getOccurredAt()];
            }
        }
        usort($rows, static fn (array $x, array $y): int => $y['occurredAt'] <=> $x['occurredAt']);

        return ['items' => \array_slice($rows, ($page - 1) * $pageSize, $pageSize), 'page' => $page, 'pages' => $pages, 'total' => $total];
    }

    /** "What happened (to whom)", with the values before and after when an account was changed. */
    private static function describe(AccountAuditLog $entry): string
    {
        $text = rtrim($entry->getSummary(), '.');
        if ('' !== $entry->getTargetLabel() && $entry->getTargetId() !== $entry->getActorId()) {
            $text .= ' — '.$entry->getTargetLabel();
        }
        $changes = [];
        foreach ($entry->getChanges() as $field => [$before, $after]) {
            if (null !== $before) {
                $changes[] = sprintf('%s: %s → %s', ucfirst($field), '' === (string) $before ? '—' : $before, '' === (string) $after ? '—' : $after);
            }
        }

        return $text.([] === $changes ? '' : ' ('.implode('; ', $changes).')');
    }

    /** Leaves out page views kept from before only actions were logged. */
    private function actionsOnly(QueryBuilder $query): QueryBuilder
    {
        return $query->andWhere('a.method NOT IN (:reads) OR a.route IN (:loggedReads)')
            ->setParameter('reads', ['GET', 'HEAD'])->setParameter('loggedReads', OfficeActivity::LOGGED_READ_ROUTES);
    }
}
