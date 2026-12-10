<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\Entity\Campus;
use App\Entity\OfficeDocumentRecord;
use App\Entity\OfficeDocumentStatus;
use App\Entity\User;
use App\Service\OfficeDocumentSheets;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class GlobalSearchTest extends WebTestCase
{
    private array $databaseEnvironment;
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
        self::getContainer()->get(AppFixtures::class)->load($this->manager);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (['_ENV', '_SERVER'] as $index => $global) {
            if (null === $this->databaseEnvironment[$index]) {
                unset($GLOBALS[$global]['DATABASE_URL']);
            } else {
                $GLOBALS[$global]['DATABASE_URL'] = $this->databaseEnvironment[$index];
            }
        }
    }

    public function testSearchRequiresSignIn(): void
    {
        $this->client->request('GET', '/search?q=letter');
        self::assertResponseRedirects();
    }

    public function testStaffFindOfficeRecordsByTheirContents(): void
    {
        $official = $this->manager->getRepository(User::class)->findOneBy(['email' => 'studentgovernment@norsu.edu.ph']);
        $record = new OfficeDocumentRecord(self::getContainer()->get(OfficeDocumentSheets::class)->defaultFor($official->getStaffUnit()));
        $record->setCampus($this->manager->getRepository(Campus::class)->findOneBy([]));
        $record->setParticular('Scholarship endorsement letter');
        $record->setReceivedAt(new \DateTimeImmutable('2026-10-20'));
        $record->setReceivedBy('Receiving Officer');
        $record->setStatus($this->manager->getRepository(OfficeDocumentStatus::class)->findOneBy(['code' => 'pending']));
        $this->manager->persist($record);
        $this->manager->flush();
        $this->client->loginUser($official);

        $this->client->request('GET', '/search?q=scholarship');
        self::assertResponseIsSuccessful();
        $groups = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['groups'];
        self::assertSame('Office register', $groups[0]['group']);
        self::assertSame('Scholarship endorsement letter', $groups[0]['items'][0]['title']);
        self::assertSame('/staff/document-records/'.$record->getId(), $groups[0]['items'][0]['href']);

        $this->client->request('GET', '/search?q=pending');
        $groups = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['groups'];
        self::assertSame('Office register', $groups[0]['group']);

        $this->client->request('GET', '/search?q=s');
        self::assertSame([], json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['groups']);
        $this->client->request('GET', '/search?q=zzzznomatch');
        self::assertSame([], json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['groups']);
    }

    public function testStudentsDoNotSeeOfficeRegisters(): void
    {
        $official = $this->manager->getRepository(User::class)->findOneBy(['email' => 'studentgovernment@norsu.edu.ph']);
        $record = new OfficeDocumentRecord(self::getContainer()->get(OfficeDocumentSheets::class)->defaultFor($official->getStaffUnit()));
        $record->setCampus($this->manager->getRepository(Campus::class)->findOneBy([]));
        $record->setParticular('Confidential register entry');
        $record->setReceivedAt(new \DateTimeImmutable('2026-10-20'));
        $record->setReceivedBy('Receiving Officer');
        $record->setStatus($this->manager->getRepository(OfficeDocumentStatus::class)->findOneBy(['code' => 'pending']));
        $this->manager->persist($record);
        $this->manager->flush();
        $student = (new User())->setEmail('search-student@example.test')->setFirstName('Search')->setLastName('Student')->setRoles(['ROLE_STUDENT'])->setPassword('unused')->setCampus($this->manager->getRepository(Campus::class)->findOneBy([]));
        $this->manager->persist($student);
        $this->manager->flush();
        $this->client->loginUser($student);

        $this->client->request('GET', '/search?q=confidential');
        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['groups']);
    }
}
