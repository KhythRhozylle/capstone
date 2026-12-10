<?php

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/** @extends ServiceEntityRepository<User> */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(\sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    /** @return list<User> */
    public function findByRole(string $role): array
    {
        $users = 'ROLE_USER' === $role ? $this->findAll() : $this->roleCandidates([$role]);

        return array_values(array_filter($users, static fn (User $user) => \in_array($role, $user->getRoles(), true)));
    }

    public const STUDENT_PAGE_SIZE = 25;

    /**
     * Student accounts (users with a student profile, as counted on the VPSAS dashboard),
     * most recent sign-in first; students who never signed in come last.
     *
     * @return array{students: list<User>, total: int, totalPages: int, page: int}
     */
    public function findStudentDirectory(string $search = '', int $page = 1): array
    {
        $builder = $this->createQueryBuilder('u')
            ->join('u.studentProfile', 'profile')->addSelect('profile')
            ->leftJoin('u.campus', 'campus')->addSelect('campus');
        if ('' !== trim($search)) {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($search))).'%';
            $builder->andWhere("(LOWER(u.firstName) LIKE :term ESCAPE '!' OR LOWER(u.lastName) LIKE :term ESCAPE '!'
                OR LOWER(CONCAT(CONCAT(u.firstName, ' '), u.lastName)) LIKE :term ESCAPE '!'
                OR LOWER(u.email) LIKE :term ESCAPE '!' OR LOWER(profile.studentNumber) LIKE :term ESCAPE '!')")
                ->setParameter('term', $term);
        }
        $total = (int) (clone $builder)->select('COUNT(u.id)')->getQuery()->getSingleScalarResult();
        $totalPages = max(1, (int) ceil($total / self::STUDENT_PAGE_SIZE));
        $page = max(1, min($page, $totalPages));
        $students = $builder
            ->addSelect('CASE WHEN u.lastLoginAt IS NULL THEN 1 ELSE 0 END AS HIDDEN neverLoggedIn')
            ->orderBy('neverLoggedIn', \SortDirection::Ascending)->addOrderBy('u.lastLoginAt', \SortDirection::Descending)
            ->addOrderBy('u.lastName', \SortDirection::Ascending)->addOrderBy('u.firstName', \SortDirection::Ascending)
            ->setFirstResult(($page - 1) * self::STUDENT_PAGE_SIZE)->setMaxResults(self::STUDENT_PAGE_SIZE)
            ->getQuery()->getResult();

        return ['students' => $students, 'total' => $total, 'totalPages' => $totalPages, 'page' => $page];
    }

    public function findOneByEmailInsensitive(string $email): ?User
    {
        return $this->createQueryBuilder('u')->andWhere('LOWER(u.email) = :email')
            ->setParameter('email', mb_strtolower(trim($email)))->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    /**
     * Every account inside SAS (assigned an SAS office or holding an SAS role), with office and directorate loaded.
     * Students and self-registered employees outside SAS are never included.
     *
     * @return list<User>
     */
    public function findSasAccounts(): array
    {
        $query = $this->createQueryBuilder('u')
            ->leftJoin('u.staffUnit', 'unit')->addSelect('unit')
            ->leftJoin('unit.directorate', 'directorate')->addSelect('directorate')
            ->leftJoin('u.campus', 'campus')->addSelect('campus');
        $conditions = ['u.staffUnit IS NOT NULL'];
        foreach (User::SAS_ROLES as $index => $role) {
            $conditions[] = "u.roles LIKE :role$index ESCAPE '!'";
            $query->setParameter('role'.$index, '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], json_encode($role, JSON_THROW_ON_ERROR)).'%');
        }
        $users = $query->andWhere(implode(' OR ', $conditions))->getQuery()->getResult();

        return array_values(array_filter($users, static fn (User $user): bool => $user->isSas()));
    }

    /**
     * Every account, with what the User Management categories show, loaded in one query.
     *
     * @return list<User>
     */
    public function findAllForDirectory(): array
    {
        return $this->createQueryBuilder('u')
            ->leftJoin('u.staffUnit', 'unit')->addSelect('unit')
            ->leftJoin('unit.directorate', 'directorate')->addSelect('directorate')
            ->leftJoin('u.campus', 'campus')->addSelect('campus')
            ->leftJoin('u.studentProfile', 'profile')->addSelect('profile')
            ->getQuery()->getResult();
    }

    /** @return list<User> */
    public function findStaff(): array
    {
        return array_values(array_filter($this->roleCandidates([
            'ROLE_STAFF', 'ROLE_GUIDANCE', 'ROLE_DIRECTOR', 'ROLE_VPSAS', 'ROLE_VPSAS_SECRETARIAT',
        ]), static fn (User $user) => $user->isStaff()));
    }

    /**
     * Narrow candidates in SQL before hydrating users. Keep the exact PHP role check
     * because JSON text comparisons can use a case-insensitive database collation.
     *
     * @param list<string> $roles
     * @return list<User>
     */
    private function roleCandidates(array $roles): array
    {
        $query = $this->createQueryBuilder('u')
            ->leftJoin('u.studentProfile', 'profile')->addSelect('profile')
            ->leftJoin('u.staffUnit', 'unit')->addSelect('unit')
            ->leftJoin('unit.directorate', 'directorate')->addSelect('directorate');
        $conditions = [];
        foreach ($roles as $index => $role) {
            $conditions[] = "u.roles LIKE :role$index ESCAPE '!'";
            $query->setParameter('role'.$index, '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], json_encode($role, JSON_THROW_ON_ERROR)).'%');
        }

        return $query->andWhere(implode(' OR ', $conditions))->getQuery()->getResult();
    }
}
