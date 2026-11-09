<?php

namespace App\Tests\Command;

use App\Entity\Campus;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class PreparePublicationAccountsCommandTest extends KernelTestCase
{
    private array $databaseEnvironment;
    private EntityManagerInterface $manager;
    private CommandTester $command;

    protected function setUp(): void
    {
        parent::setUp();
        $this->databaseEnvironment = [$_ENV['DATABASE_URL'] ?? null, $_SERVER['DATABASE_URL'] ?? null];
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        self::bootKernel();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($this->manager))->createSchema($this->manager->getMetadataFactory()->getAllMetadata());
        $this->command = new CommandTester((new Application(self::$kernel))->find('app:prepare-publication-accounts'));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        [$env, $server] = $this->databaseEnvironment;
        if (null === $env) {
            unset($_ENV['DATABASE_URL']);
        } else {
            $_ENV['DATABASE_URL'] = $env;
        }
        if (null === $server) {
            unset($_SERVER['DATABASE_URL']);
        } else {
            $_SERVER['DATABASE_URL'] = $server;
        }
    }

    public function testCreatesWorkingPublicationLoginsWithoutStaffPrivilegesOrChangingOtherAccounts(): void
    {
        $campus = $this->campus();
        $official = (new User())->setEmail('vpsas@norsu.edu.ph')->setRoles(['ROLE_VPSAS'])->setPassword('existing-hash');
        $this->manager->persist($official);
        $this->manager->flush();

        self::assertSame(Command::SUCCESS, $this->command->execute(['--no-interaction' => true]));
        $output = $this->command->getDisplay();
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $passwords = [];
        foreach (['tn@norsu.edu.ph' => 'The NORSUnian', 'sidlakom@norsu.edu.ph' => 'Sidlakom', 'handurawan@norsu.edu.ph' => 'Handurawan'] as $email => $name) {
            $account = $this->manager->getRepository(User::class)->findOneBy(['email' => $email]);
            self::assertNotNull($account);
            self::assertSame($name, $account->getFullName());
            self::assertSame(['ROLE_PUBLICATION', 'ROLE_USER'], $account->getRoles());
            self::assertFalse($account->isStaff());
            self::assertNull($account->getStaffUnit());
            self::assertSame($campus->getId(), $account->getCampus()->getId());
            self::assertSame(1, preg_match('/'.preg_quote($email, '/').'\s+([a-f0-9]{32}!aA1)/', $output, $match));
            $passwords[] = $match[1];
            self::assertTrue($hasher->isPasswordValid($account, $match[1]));
            self::assertNotSame($match[1], $account->getPassword());
        }
        self::assertCount(3, array_unique($passwords));
        self::assertSame(4, $this->manager->getRepository(User::class)->count([]));
        self::assertSame('existing-hash', $official->getPassword());
        self::assertSame(['ROLE_VPSAS', 'ROLE_USER'], $official->getRoles());
    }

    public function testRepeatedExecutionKeepsPasswordsAndDoesNotDisplayCredentialsAgain(): void
    {
        $this->campus();
        self::assertSame(Command::SUCCESS, $this->command->execute(['--no-interaction' => true]));
        $passwordHashes = array_map(static fn (User $user): string => $user->getPassword(), $this->manager->getRepository(User::class)->findBy([], ['email' => 'ASC']));
        self::assertSame(Command::SUCCESS, $this->command->execute(['--no-interaction' => true]));
        self::assertStringContainsString('already exist', $this->command->getDisplay());
        self::assertStringNotContainsString('Initial password', $this->command->getDisplay());
        self::assertSame($passwordHashes, array_map(static fn (User $user): string => $user->getPassword(), $this->manager->getRepository(User::class)->findBy([], ['email' => 'ASC'])));
        self::assertSame(3, $this->manager->getRepository(User::class)->count([]));
    }

    public function testExistingPublicationAccountIsPreservedWhileMissingAccountsAreCreated(): void
    {
        $this->campus();
        $publication = (new User())->setEmail('sidlakom@norsu.edu.ph')->setFirstName('Existing editorial name')->setRoles(['ROLE_PUBLICATION'])->setPassword('preserve-password');
        $this->manager->persist($publication);
        $this->manager->flush();
        self::assertSame(Command::SUCCESS, $this->command->execute(['--no-interaction' => true]));
        self::assertSame('Existing editorial name', $publication->getFullName());
        self::assertSame('preserve-password', $publication->getPassword());
        self::assertStringNotContainsString('sidlakom@norsu.edu.ph', $this->command->getDisplay());
        self::assertSame(3, $this->manager->getRepository(User::class)->count([]));
    }

    public function testConflictingEmailDoesNotConvertUsersOrPartiallyCreateAccounts(): void
    {
        $this->campus();
        $student = (new User())->setEmail('handurawan@norsu.edu.ph')->setRoles(['ROLE_STUDENT'])->setPassword('student-password');
        $this->manager->persist($student);
        $this->manager->flush();
        self::assertSame(Command::FAILURE, $this->command->execute(['--no-interaction' => true]));
        self::assertStringContainsString('already belongs to another account', $this->command->getDisplay());
        self::assertSame(1, $this->manager->getRepository(User::class)->count([]));
        self::assertSame(['ROLE_STUDENT', 'ROLE_USER'], $student->getRoles());
        self::assertSame('student-password', $student->getPassword());
    }

    public function testMissingMainCampusCreatesNothing(): void
    {
        self::assertSame(Command::FAILURE, $this->command->execute(['--no-interaction' => true]));
        self::assertStringContainsString('MAIN campus must exist', $this->command->getDisplay());
        self::assertSame(0, $this->manager->getRepository(User::class)->count([]));
    }

    private function campus(): Campus
    {
        $campus = new Campus('MAIN', 'Dumaguete Main Campus');
        $this->manager->persist($campus);
        $this->manager->flush();

        return $campus;
    }
}
