<?php

namespace App\Command;

use App\Entity\Campus;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'app:prepare-publication-accounts', description: 'Create the three publication logins without changing existing accounts or passwords.')]
class PreparePublicationAccountsCommand extends Command
{
    private const ACCOUNTS = [
        'tn@norsu.edu.ph' => 'The NORSUnian',
        'sidlakom@norsu.edu.ph' => 'Sidlakom',
        'handurawan@norsu.edu.ph' => 'Handurawan',
    ];

    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $campus = $this->manager->getRepository(Campus::class)->findOneBy(['code' => 'MAIN']);
        if (null === $campus) {
            $io->error('The MAIN campus must exist before creating publication accounts.');

            return Command::FAILURE;
        }

        $missing = [];
        foreach (self::ACCOUNTS as $email => $name) {
            $existing = $this->manager->getRepository(User::class)->findOneBy(['email' => $email]);
            if (null !== $existing && !in_array('ROLE_PUBLICATION', $existing->getRoles(), true)) {
                $io->error(sprintf('The email %s already belongs to another account. No accounts were changed.', $email));

                return Command::FAILURE;
            }
            if (null === $existing) {
                $missing[$email] = $name;
            }
        }

        if (!$missing) {
            $io->success('All three publication accounts already exist. Passwords were left unchanged.');

            return Command::SUCCESS;
        }

        $credentials = $this->manager->wrapInTransaction(function () use ($missing, $campus): array {
            $credentials = [];
            foreach ($missing as $email => $name) {
                $password = bin2hex(random_bytes(16)).'!aA1';
                $user = (new User())
                    ->setEmail($email)
                    ->setFirstName($name)
                    ->setLastName('')
                    ->setRoles(['ROLE_PUBLICATION'])
                    ->setCampus($campus);
                $user->setPassword($this->passwordHasher->hashPassword($user, $password));
                $this->manager->persist($user);
                $credentials[] = [$name, $email, $password];
            }

            return $credentials;
        });

        $io->success(sprintf('Created %d publication account(s). Existing accounts were left unchanged.', count($credentials)));
        $io->text('Save these application login credentials now. They are displayed only when an account is created.');
        $io->table(['Publication', 'Login email', 'Initial password'], $credentials);

        return Command::SUCCESS;
    }
}
