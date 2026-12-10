<?php

namespace App\Service;

use App\Dto\SasAccountQuery;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Repository\UserRepository;

/**
 * The User Management list, in three categories: SAS staff (managed here), staff outside SAS and students (both
 * register themselves; administrators can still correct, reset, deactivate or delete them). Gives the category counts, the summary of the open category,
 * and its searched, filtered, sorted and paged accounts.
 */
class SasAccountDirectory
{
    public const PAGE_SIZE = 15;

    public function __construct(private readonly UserRepository $users, private readonly SasPositions $positions)
    {
    }

    /** Which category an account belongs to. SAS comes first: an SAS account is never listed elsewhere. */
    public static function categoryOf(User $user): string
    {
        if ($user->isSas()) {
            return 'sas';
        }

        return $user->isStudent() || null !== $user->getStudentProfile() ? 'students' : 'employees';
    }

    /**
     * @return array{rows: list<array{user: User, position: ?\App\Enum\SasPosition, unit: ?\App\Entity\SasUnit, directorate: ?string}>, categories: array<string, int>, summary: array<string, int>, total: int, page: int, pages: int}
     */
    public function search(SasAccountQuery $query): array
    {
        $rows = [];
        $categories = array_fill_keys(SasAccountQuery::CATEGORIES, 0);
        $summary = ['total' => 0, 'active' => 0, 'inactive' => 0, 'suspended' => 0, 'admins' => 0];
        foreach ($this->users->findAllForDirectory() as $user) {
            $category = self::categoryOf($user);
            ++$categories[$category];
            if ($category !== $query->category) {
                continue;
            }
            $held = 'sas' === $category ? $this->positions->describe($user) : ['position' => null, 'unit' => null];
            $row = ['user' => $user, 'position' => $held['position'], 'unit' => $held['unit'], 'directorate' => null === $held['unit'] ? null : (SasPositions::directorateCode($held['unit']) ?? SasPositions::VPSAS_OFFICE)];
            ++$summary['total'];
            ++$summary[$user->getAccountStatus()->value];
            $summary['admins'] += $user->isAdmin() ? 1 : 0;
            if ($this->matches($row, $query)) {
                $rows[] = $row;
            }
        }
        usort($rows, $this->sorter($query->sort));
        $total = \count($rows);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $query->page), $pages);

        return ['rows' => \array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE), 'categories' => $categories, 'summary' => $summary, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @param array{user: User, position: ?\App\Enum\SasPosition, unit: ?\App\Entity\SasUnit, directorate: ?string} $row */
    private function matches(array $row, SasAccountQuery $query): bool
    {
        $user = $row['user'];
        $needle = mb_strtolower(trim($query->q));
        $haystack = $user->getFullName().' '.$user->getEmail().' '.$user->getStudentProfile()?->getStudentNumber();
        if ('' !== $needle && !str_contains(mb_strtolower($haystack), $needle)) {
            return false;
        }
        // Directorate, office and position only exist for SAS staff.
        if ('sas' === $query->category) {
            if ('' !== $query->directorate && $row['directorate'] !== $query->directorate) {
                return false;
            }
            if (0 !== $query->office && $row['unit']?->getId() !== $query->office) {
                return false;
            }
            if ('' !== $query->position && $row['position']?->value !== $query->position) {
                return false;
            }
        }

        return match ($query->status) {
            '' => true,
            'admin' => $user->isAdmin(),
            default => $user->getAccountStatus() === AccountStatus::from($query->status),
        };
    }

    private function sorter(string $sort): \Closure
    {
        $byName = static fn (array $a, array $b): int => [mb_strtolower($a['user']->getLastName()), mb_strtolower($a['user']->getFirstName())] <=> [mb_strtolower($b['user']->getLastName()), mb_strtolower($b['user']->getFirstName())];
        // Newest first; accounts with no date go last, then by name.
        $byDate = static fn (callable $date): \Closure => static fn (array $a, array $b): int => [null === $date($a['user']), -($date($a['user'])?->getTimestamp() ?? 0)] <=> [null === $date($b['user']), -($date($b['user'])?->getTimestamp() ?? 0)] ?: $byName($a, $b);

        return match ($sort) {
            'created' => $byDate(static fn (User $user) => $user->getCreatedAt()),
            'last_login' => $byDate(static fn (User $user) => $user->getLastLoginAt()),
            default => $byName,
        };
    }
}
