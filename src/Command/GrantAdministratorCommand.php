<?php

namespace App\Command;

use App\Entity\AccountAuditLog;
use App\Repository\UserRepository;
use App\Service\AccountAudit;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Recovery only: restores administrator access to an existing active SAS account, for example if every
 * administrator was locked out. It never creates accounts or changes passwords. Day-to-day changes are made
 * in User Management, where they are also audited.
 */
#[AsCommand(name: 'app:grant-admin', description: 'Recovery: give an existing active SAS account the administrator role.')]
class GrantAdministratorCommand
{
    public function __construct(private readonly UserRepository $users, private readonly EntityManagerInterface $manager, private readonly AccountAudit $audit)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('Email of the existing SAS account')] string $email): int
    {
        $user = $this->users->findOneByEmailInsensitive($email);
        if (null === $user || !$user->isSas()) {
            $io->error('No SAS account uses this email. Nothing was changed.');

            return Command::FAILURE;
        }
        if (!$user->isActive()) {
            $io->error('This account is not active. Nothing was changed.');

            return Command::FAILURE;
        }
        if ($user->isAdmin()) {
            $io->success('This account is already an administrator.');

            return Command::SUCCESS;
        }
        $this->manager->wrapInTransaction(function () use ($user): void {
            $user->setRoles([...array_diff($user->getRoles(), ['ROLE_USER']), 'ROLE_ADMIN']);
            $this->audit->record(AccountAuditLog::UPDATED, $user, 'Administrator access restored from the server console.', ['administrator' => ['No', 'Yes']]);
            $this->manager->flush();
        });
        $io->success(sprintf('%s is now an administrator.', $user->getEmail()));

        return Command::SUCCESS;
    }
}
