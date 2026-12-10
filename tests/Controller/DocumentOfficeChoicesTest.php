<?php

namespace App\Tests\Controller;

use App\Entity\Campus;
use App\Entity\DocumentRequest;
use App\Entity\Notification;
use App\Entity\SasDirectorate;
use App\Entity\SasUnit;
use App\Entity\StatusHistory;
use App\Entity\User;
use App\Enum\DocumentType;
use App\Enum\RequestStatus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

class DocumentOfficeChoicesTest extends WebTestCase
{
    private const OFFICE_NAMES = [
        'VPSAS' => 'Office of the Vice President for Student Affairs & Services',
        'SDS_OFFICE' => 'Student Development Services',
        'GOV' => 'Student Government',
        'DISC' => 'Board of Discipline & League of Student Organizations',
        'PUB' => 'Student Publication',
        'INTL' => 'Foreign International Student Services',
        'SWS_OFFICE' => 'Student Welfare Services',
        'CARE' => 'CARE: Counseling, Assessment, Resources & Enhancement',
        'ENT' => 'Student Enterprise Development',
        'ISPS_OFFICE' => 'Institutional Student Programs & Services',
        'SPORT' => 'Sports Development Program',
        'CLINIC' => 'University Clinic',
        'SCHOL' => 'Scholarship and Financial Assistance',
        'FAITH' => 'Multi-Faith Services',
        'HOUS' => 'Food, Student Housing & Residential',
        'SSN' => 'Services for Students with Special Needs',
    ];

    private array $environment;
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private Campus $campus;
    private User $student;
    /** @var array<string, SasUnit> */
    private array $units = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'MAILER_DSN' => 'null://null'] as $name => $value) {
            $this->environment[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->manager->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        (new SchemaTool($this->manager))->createSchema($this->manager->getMetadataFactory()->getAllMetadata());

        $this->campus = new Campus('TEST', 'Test campus');
        $this->manager->persist($this->campus);
        $directorates = [];
        foreach (['SDS', 'SWS', 'ISPS'] as $code) {
            $directorates[$code] = new SasDirectorate($code, $code.' directorate');
            $this->manager->persist($directorates[$code]);
        }
        foreach ([...self::OFFICE_NAMES, 'OSAS' => 'Legacy office', 'CUSTOM' => 'Unlisted office'] as $code => $name) {
            $directorate = match ($code) {
                'SWS_OFFICE', 'CARE', 'ENT' => 'SWS',
                'ISPS_OFFICE', 'SPORT', 'CLINIC', 'SCHOL', 'FAITH', 'HOUS', 'SSN' => 'ISPS',
                default => 'SDS',
            };
            // Persist old display names to prove the form follows the chart without renaming records.
            $storedName = match ($code) {
                'DISC' => 'Board of Discipline & Campus Student Organization',
                'INTL' => 'Foreign / International Student Services',
                default => 'Stored '.$code,
            };
            $unit = (new SasUnit($code, $storedName, $directorates[$directorate]))
                ->setHandlesDocuments(!in_array($code, ['VPSAS', 'SDS_OFFICE', 'SWS_OFFICE', 'ISPS_OFFICE', 'CARE'], true))
                ->setHandlesCare('CARE' === $code)
                ->setHandlesGrievance('DISC' === $code)
                ->setHandlesAppointments('CUSTOM' !== $code);
            $this->units[$code] = $unit;
            $this->manager->persist($unit);
        }
        $this->student = $this->person('document-student@example.test', ['ROLE_STUDENT']);
        $this->manager->flush();
        $this->client->loginUser($this->student);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->environment as $name => [$env, $server]) {
            if (null === $env) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $env;
            }
            if (null === $server) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }
        }
    }

    public function testDocumentFormListsAllSixteenChartOfficesUsingTheirExistingEntityIds(): void
    {
        $before = $this->unitConfiguration();
        $crawler = $this->client->request('GET', '/portal/documents/new');
        self::assertResponseIsSuccessful();
        $options = $crawler->filter('select[name="document_request[unit]"] option');
        self::assertCount(16, $options);
        $actual = [];
        $options->each(function (Crawler $option) use (&$actual): void {
            $unit = $this->manager->find(SasUnit::class, (int) $option->attr('value'));
            self::assertNotNull($unit);
            $actual[$unit->getCode()] = $option->text();
        });
        $expected = self::OFFICE_NAMES;
        ksort($actual);
        ksort($expected);
        self::assertSame($expected, $actual);
        self::assertArrayNotHasKey('OSAS', $actual);
        self::assertArrayNotHasKey('CUSTOM', $actual);
        self::assertSame($before, $this->unitConfiguration());
    }

    public function testEveryChartOfficeAcceptsARealDocumentRequestAndKeepsItsTracking(): void
    {
        $before = $this->unitConfiguration();
        foreach (self::OFFICE_NAMES as $code => $name) {
            $this->submit($code);
            self::assertResponseRedirects(null, 302);
            $document = $this->manager->getRepository(DocumentRequest::class)->findOneBy(['purpose' => 'Document for '.$code]);
            self::assertNotNull($document, $code);
            self::assertSame($this->units[$code]->getId(), $document->getUnit()->getId(), $code);
            self::assertSame($this->student->getId(), $document->getStudent()->getId());
            self::assertSame($this->campus->getId(), $document->getCampus()->getId());
            self::assertSame(DocumentType::Certification, $document->getDocumentType());
            self::assertSame(RequestStatus::Submitted, $document->getStatus());
            self::assertSame(sprintf('DOC-%s-%05d', date('Y'), $document->getId()), $document->getReferenceCode());
            $history = $this->manager->getRepository(StatusHistory::class)->findBy(['entityType' => DocumentRequest::class, 'entityId' => $document->getId()]);
            self::assertCount(1, $history);
            self::assertSame(RequestStatus::Submitted->label(), $history[0]->getToStatus());
            self::assertSame($this->student->getId(), $history[0]->getActor()->getId());
            $this->client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', $document->getReferenceCode());
            self::assertSelectorTextContains('main', 'Document for '.$code);
        }
        self::assertSame(16, $this->manager->getRepository(DocumentRequest::class)->count([]));
        self::assertSame(16, $this->manager->getRepository(Notification::class)->count(['recipient' => $this->student]));
        self::assertSame($before, $this->unitConfiguration());
    }

    public function testUnlistedLegacyAndUnknownOfficeIdsAreRejectedByTheServer(): void
    {
        foreach ([$this->units['OSAS']->getId(), $this->units['CUSTOM']->getId(), 999999] as $id) {
            $crawler = $this->client->request('GET', '/portal/documents/new');
            $form = $crawler->selectButton('Submit request')->form();
            $values = $form->getPhpValues();
            $values['document_request']['unit'] = (string) $id;
            $values['document_request']['documentType'] = DocumentType::Certification->value;
            $values['document_request']['purpose'] = 'A forged office selection';
            $this->client->request('POST', '/portal/documents/new', $values);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('form', 'The selected choice is invalid.');
            self::assertSame(0, $this->manager->getRepository(DocumentRequest::class)->count([]));
            self::assertSame(0, $this->manager->getRepository(StatusHistory::class)->count([]));
            self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
        }
    }

    public function testNewOfficeChoicesPreserveStudentPrivacyAndStaffOfficeScope(): void
    {
        $otherStudent = $this->person('other-student@example.test', ['ROLE_STUDENT']);
        $governmentHead = $this->person('government-head@example.test', ['ROLE_STAFF', 'ROLE_UNIT_HEAD'])->setStaffUnit($this->units['GOV']);
        $this->manager->flush();
        $this->submit('GOV');
        self::assertResponseRedirects();
        $government = $this->manager->getRepository(DocumentRequest::class)->findOneBy(['purpose' => 'Document for GOV']);
        $this->submit('ENT');
        self::assertResponseRedirects();
        $enterprise = $this->manager->getRepository(DocumentRequest::class)->findOneBy(['purpose' => 'Document for ENT']);
        $this->client->loginUser($otherStudent);
        foreach ([$government, $enterprise] as $document) {
            $this->client->request('GET', '/portal/documents/'.$document->getId());
            self::assertResponseStatusCodeSame(404);
        }
        $this->client->request('GET', '/portal/documents');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('main', $government->getReferenceCode());
        self::assertSelectorTextNotContains('main', $enterprise->getReferenceCode());
        $this->client->loginUser($governmentHead);
        $this->client->request('GET', '/staff/documents/'.$government->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', $government->getReferenceCode());
        $this->client->request('GET', '/staff/documents/'.$enterprise->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/staff/document-tracking');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', $government->getReferenceCode());
        self::assertSelectorTextNotContains('main', $enterprise->getReferenceCode());
    }

    private function submit(string $code): void
    {
        $this->client->request('GET', '/portal/documents/new');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Submit request', [
            'document_request[unit]' => (string) $this->units[$code]->getId(),
            'document_request[documentType]' => DocumentType::Certification->value,
            'document_request[purpose]' => 'Document for '.$code,
        ]);
    }

    private function person(string $email, array $roles): User
    {
        $user = (new User())->setEmail($email)->setFirstName('Document')->setLastName('Tester')->setPassword('unused')->setRoles($roles)->setCampus($this->campus);
        $this->manager->persist($user);

        return $user;
    }

    private function unitConfiguration(): array
    {
        $configuration = [];
        foreach ($this->units as $code => $unit) {
            $unit = $this->manager->find(SasUnit::class, $unit->getId());
            $this->manager->refresh($unit);
            $configuration[$code] = [$unit->getId(), $unit->getName(), $unit->getDirectorate()->getId(), $unit->handlesDocuments(), $unit->handlesAppointments(), $unit->handlesCare(), $unit->handlesGrievance()];
        }

        return $configuration;
    }
}
