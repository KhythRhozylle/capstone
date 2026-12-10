<?php

namespace App\Tests\Controller;

use App\Entity\Campus;
use App\Entity\StudentProfile;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class VpsasStudentDirectoryTest extends WebTestCase
{
    private const TAB_KEY = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private array $databaseEnvironment = [];
    private KernelBrowser $client;
    private EntityManagerInterface $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->databaseEnvironment = [$_ENV['DATABASE_URL'] ?? null, $_SERVER['DATABASE_URL'] ?? null];
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($this->manager))->createSchema($this->manager->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        [$env, $server] = $this->databaseEnvironment;
        if (null === $env) { unset($_ENV['DATABASE_URL']); } else { $_ENV['DATABASE_URL'] = $env; }
        if (null === $server) { unset($_SERVER['DATABASE_URL']); } else { $_SERVER['DATABASE_URL'] = $server; }
    }

    public function testStudentsCardOpensTheStudentDirectoryWithTheirDetails(): void
    {
        $campus = new Campus('MAIN', 'Main Campus I');
        $this->manager->persist($campus);
        $recent = $this->student('ana@example.test', 'Ana', 'Reyes', '2024-0001', $campus, '2026-11-20 08:00');
        $older = $this->student('ben@example.test', 'Ben', 'Cruz', '2024-0002', null, '2026-10-01 08:00');
        $this->student('cara@example.test', 'Cara', 'Lim', '2024-0003', null, null);
        $this->person('staff@example.test', ['ROLE_STAFF']);
        $this->client->loginUser($this->person('vpsas@example.test', ['ROLE_VPSAS']));

        $this->client->request('GET', '/vpsas');
        self::assertResponseIsSuccessful();
        $card = $this->client->getCrawler()->filter('a.metric-card[href="/vpsas/students"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('3', $card->filter('.metric-value')->text());

        $this->client->click($card->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Students');
        // Only student accounts, most recent sign-in first, never-signed-in last.
        $rows = $this->client->getCrawler()->filter('.student-directory-table tbody tr');
        self::assertSame(['Ana Reyes', 'Ben Cruz', 'Cara Lim'], $rows->each(static fn ($row) => $row->filter('strong')->text()));
        $first = $rows->first()->text();
        foreach (['ana@example.test', '2024-0001', 'BS Information Technology', 'College of Arts and Sciences', '3rd Year', 'Main Campus I', '09171234567', 'Nov 20, 2026'] as $detail) {
            self::assertStringContainsString($detail, $first);
        }
        self::assertStringContainsString('Not yet recorded', $rows->last()->text());
        self::assertStringNotContainsString('staff@example.test', $this->client->getResponse()->getContent());

        $this->client->request('GET', '/vpsas/students', ['q' => '2024-0002']);
        self::assertSame(['Ben Cruz'], $this->client->getCrawler()->filter('.student-directory-table tbody tr strong')->each(static fn ($node) => $node->text()));
        $this->client->request('GET', '/vpsas/students', ['q' => 'ana reyes']);
        self::assertSame(['Ana Reyes'], $this->client->getCrawler()->filter('.student-directory-table tbody tr strong')->each(static fn ($node) => $node->text()));
        $this->client->request('GET', '/vpsas/students', ['q' => 'nobody']);
        self::assertSelectorTextContains('.student-directory-table', 'No students match your search.');
        $this->client->request('GET', '/vpsas/students', ['page' => '0']);
        self::assertResponseStatusCodeSame(422);
        self::assertNotNull($recent->getId());
        self::assertNotNull($older->getId());
    }

    public static function otherRoles(): iterable
    {
        yield 'student' => [['ROLE_STUDENT']];
        yield 'staff' => [['ROLE_STAFF']];
        yield 'director' => [['ROLE_DIRECTOR']];
        yield 'secretariat' => [['ROLE_VPSAS_SECRETARIAT']];
    }

    #[DataProvider('otherRoles')]
    public function testOnlyVpsasCanSeeTheStudentDirectory(array $roles): void
    {
        $this->client->loginUser($this->person('other@example.test', $roles));
        $this->client->request('GET', '/vpsas/students');
        self::assertResponseStatusCodeSame(403);
    }

    public function testSigningInRecordsTheLastLoginTime(): void
    {
        $student = $this->student('login@example.test', 'Lia', 'Santos', '2024-0009', null, null);
        $student->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($student, 'Secret123!'));
        $this->manager->flush();
        self::assertNull($student->getLastLoginAt());

        $before = new \DateTimeImmutable('-1 minute');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Log in', ['_username' => 'login@example.test', '_password' => 'Secret123!', '_browser_session' => self::TAB_KEY]);
        self::assertResponseRedirects('http://localhost/');

        $this->manager->clear();
        $lastLogin = $this->manager->find(User::class, $student->getId())->getLastLoginAt();
        self::assertNotNull($lastLogin);
        self::assertGreaterThanOrEqual($before, $lastLogin);
    }

    private function student(string $email, string $first, string $last, string $number, ?Campus $campus, ?string $lastLogin): User
    {
        $user = $this->person($email, ['ROLE_STUDENT'], $first, $last)->setCampus($campus);
        $profile = (new StudentProfile())->setUser($user)->setStudentNumber($number)->setProgram('BS Information Technology')
            ->setCollege('College of Arts and Sciences')->setYearLevel('3rd Year')->setContactNumber('09171234567');
        $user->setStudentProfile($profile);
        if (null !== $lastLogin) {
            $user->recordLogin(new \DateTimeImmutable($lastLogin, new \DateTimeZone('Asia/Manila')));
        }
        $this->manager->persist($profile);
        $this->manager->flush();

        return $user;
    }

    private function person(string $email, array $roles, string $first = 'Campus', string $last = 'Member'): User
    {
        $user = (new User())->setEmail($email)->setFirstName($first)->setLastName($last)->setRoles($roles)->setPassword('unused');
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }
}
