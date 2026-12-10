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

class DocumentTypeSuggestionsTest extends WebTestCase
{
    private array $environment = [];
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private int $studentId;
    private int $staffId;
    private int $unitId;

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
        $campus = new Campus('TEST', 'Test campus');
        $directorate = new SasDirectorate('SDS', 'Student Development Services');
        $unit = (new SasUnit('GOV', 'Student Government', $directorate))->setHandlesDocuments(true);
        $student = (new User())->setEmail('document-type-student@example.test')->setFirstName('Student')->setLastName('Tester')->setRoles(['ROLE_STUDENT'])->setPassword('unused')->setCampus($campus);
        $staff = (new User())->setEmail('document-type-head@example.test')->setFirstName('Office')->setLastName('Tester')->setRoles(['ROLE_STAFF', 'ROLE_UNIT_HEAD'])->setPassword('unused')->setCampus($campus)->setStaffUnit($unit);
        foreach ([$campus, $directorate, $unit, $student, $staff] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        $this->studentId = $student->getId();
        $this->staffId = $staff->getId();
        $this->unitId = $unit->getId();
        $this->login($this->studentId);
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

    public function testStudentAndStaffFormsOfferFiveSuggestionsInAnEditableTextField(): void
    {
        $expected = [
            'Certificate of Good Moral Character',
            'Certificate of Enrollment (SAS)',
            'SAS Certification',
            'Referral letter',
            'SAS clearance',
        ];
        foreach ([[$this->studentId, '/portal/documents/new', 'document_request'], [$this->staffId, '/staff/documents/new', 'staff_document']] as [$userId, $url, $formName]) {
            $this->login($userId);
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $input = $crawler->filter('input[name="'.$formName.'[documentType]"]');
            self::assertCount(1, $input);
            self::assertSame('text', $input->attr('type'));
            self::assertSame('255', $input->attr('maxlength'));
            self::assertNotNull($input->attr('required'));
            self::assertSame($input->attr('id').'_suggestions', $input->attr('list'));
            self::assertSame($expected[0], $input->attr('value'));
            self::assertCount(0, $crawler->filter('select[name="'.$formName.'[documentType]"]'));
            self::assertSame($expected, $crawler->filter('datalist#'.$input->attr('list').' option')->each(static fn (Crawler $option): string => $option->attr('value')));
        }
    }

    public function testStudentCanRequestACustomDocumentAndSeeItsNameThroughRelease(): void
    {
        $name = 'Certificate of Student Leadership';
        $this->submitStudent('  '.$name.'  ', 'Custom student document');
        self::assertResponseRedirects(null, 302);
        $document = $this->freshDocument('Custom student document');
        self::assertSame(DocumentType::Other, $document->getDocumentType());
        self::assertSame($name, $document->getDocumentTypeName());
        self::assertSame($name, $this->storedType($document->getId())['custom_document_type']);
        self::assertSame($this->studentId, $document->getStudent()->getId());
        self::assertSame($this->unitId, $document->getUnit()->getId());
        self::assertSame(RequestStatus::Submitted, $document->getStatus());
        $id = $document->getId();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', $name);
        $this->client->request('GET', '/portal/documents');
        self::assertSelectorTextContains('main', $name);

        $this->login($this->staffId);
        foreach (['/staff/document-tracking', '/staff/documents/'.$id] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', $name);
        }
        $this->client->request('GET', '/staff/documents/'.$id.'/edit');
        $this->client->submitForm('Save changes', ['staff_document[status]' => RequestStatus::Released->value]);
        self::assertResponseRedirects('/staff/documents/'.$id, 303);
        $document = $this->freshDocument('Custom student document');
        self::assertSame($name, $document->getDocumentTypeName());
        self::assertSame(RequestStatus::Released, $document->getStatus());
        self::assertNotNull($document->getReleasedAt());
    }

    public function testSuggestedLabelsAndLegacyEnumValuesKeepTheirCanonicalType(): void
    {
        $knownTypes = [DocumentType::GoodMoral, DocumentType::CertificateOfEnrollment, DocumentType::Certification, DocumentType::ReferralLetter, DocumentType::Clearance];
        $submissions = array_map(static fn (DocumentType $type): array => [$type->label(), $type], $knownTypes);
        $submissions[] = ['  sas certification  ', DocumentType::Certification];
        $submissions[] = [DocumentType::CertificateOfEnrollment->value, DocumentType::CertificateOfEnrollment];
        foreach ($submissions as $index => [$input, $type]) {
            $purpose = 'Suggested document '.$index;
            $this->submitStudent($input, $purpose);
            self::assertResponseRedirects(null, 302);
            $document = $this->freshDocument($purpose);
            self::assertSame($type, $document->getDocumentType());
            self::assertSame($type->label(), $document->getDocumentTypeName());
            self::assertSame(['document_type' => $type->value, 'custom_document_type' => null], $this->storedType($document->getId()));
        }
        self::assertSame(count($submissions), $this->manager->getRepository(DocumentRequest::class)->count([]));
    }

    public function testStaffCanCreateAndEditCustomNamesAndSelectingASuggestionClearsTheStoredCustomName(): void
    {
        $this->login($this->staffId);
        $this->submitStaff('  Certificate of Participation  ', 'Staff custom document');
        self::assertResponseRedirects(null, 303);
        $document = $this->freshDocument('Staff custom document');
        $id = $document->getId();
        self::assertSame(['document_type' => 'other', 'custom_document_type' => 'Certificate of Participation'], $this->storedType($id));
        $crawler = $this->client->request('GET', '/staff/documents/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSame('Certificate of Participation', $crawler->filter('input[name="staff_document[documentType]"]')->attr('value'));
        $this->client->submitForm('Save changes', ['staff_document[documentType]' => '  Completion verification  ']);
        self::assertResponseRedirects('/staff/documents/'.$id, 303);
        self::assertSame('Completion verification', $this->freshDocument('Staff custom document')->getDocumentTypeName());
        self::assertSame(['document_type' => 'other', 'custom_document_type' => 'Completion verification'], $this->storedType($id));
        $this->client->request('GET', '/staff/documents/'.$id.'/edit');
        $this->client->submitForm('Save changes', ['staff_document[documentType]' => DocumentType::GoodMoral->label()]);
        self::assertResponseRedirects('/staff/documents/'.$id, 303);
        $document = $this->freshDocument('Staff custom document');
        self::assertSame(DocumentType::GoodMoral, $document->getDocumentType());
        self::assertSame(DocumentType::GoodMoral->label(), $document->getDocumentTypeName());
        self::assertSame(['document_type' => DocumentType::GoodMoral->value, 'custom_document_type' => null], $this->storedType($id));
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', DocumentType::GoodMoral->label());
        self::assertSelectorTextNotContains('main', 'Completion verification');
    }

    public function testBothFormsRejectBlankWhitespaceAndOverlengthDocumentNamesWithoutWritingRecords(): void
    {
        foreach ([$this->studentId, $this->staffId] as $userId) {
            $this->login($userId);
            foreach (['', '   ', str_repeat('x', 256)] as $index => $name) {
                if ($userId === $this->studentId) {
                    $this->submitStudent($name, 'Invalid document '.$index);
                } else {
                    $this->submitStaff($name, 'Invalid document '.$index);
                }
                self::assertResponseStatusCodeSame(422);
                self::assertSelectorTextContains('form', 2 === $index ? '255' : 'Enter a document type or choose a suggestion.');
                self::assertSame(0, $this->manager->getRepository(DocumentRequest::class)->count([]));
                self::assertSame(0, $this->manager->getRepository(StatusHistory::class)->count([]));
                self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
            }
        }
    }

    public function testCustomDocumentMarkupIsEscapedInFormsListsAndDetails(): void
    {
        $name = '<script data-document-name-xss>alert("document")</script>';
        $this->login($this->staffId);
        $this->submitStaff($name, 'Escaped custom document', RequestStatus::Released);
        self::assertResponseRedirects(null, 303);
        $document = $this->freshDocument('Escaped custom document');
        $id = $document->getId();
        foreach (['/staff/document-tracking', '/staff/documents/'.$id, '/staff/documents/'.$id.'/edit'] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('script[data-document-name-xss]'));
            self::assertStringContainsString('&lt;script', $this->client->getResponse()->getContent());
            if (str_ends_with($url, '/edit')) {
                self::assertSame($name, $crawler->filter('input[name="staff_document[documentType]"]')->attr('value'));
            } else {
                self::assertSelectorTextContains('main', $name);
            }
        }
        $this->login($this->studentId);
        foreach (['/portal/documents', '/portal/documents/'.$id] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('script[data-document-name-xss]'));
            self::assertStringContainsString('&lt;script', $this->client->getResponse()->getContent());
            self::assertSelectorTextContains('body', $name);
        }
    }

    private function login(int $id): void
    {
        $this->client->loginUser($this->manager->find(User::class, $id));
    }

    private function submitStudent(string $type, string $purpose): void
    {
        $this->client->request('GET', '/portal/documents/new');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Submit request', [
            'document_request[unit]' => (string) $this->unitId,
            'document_request[documentType]' => $type,
            'document_request[purpose]' => $purpose,
        ]);
    }

    private function submitStaff(string $type, string $purpose, RequestStatus $status = RequestStatus::Submitted): void
    {
        $this->client->request('GET', '/staff/documents/new');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Create document', [
            'staff_document[student]' => (string) $this->studentId,
            'staff_document[unit]' => (string) $this->unitId,
            'staff_document[documentType]' => $type,
            'staff_document[purpose]' => $purpose,
            'staff_document[status]' => $status->value,
        ]);
    }

    private function freshDocument(string $purpose): DocumentRequest
    {
        $this->manager->clear();
        $document = $this->manager->getRepository(DocumentRequest::class)->findOneBy(['purpose' => $purpose]);
        self::assertNotNull($document);

        return $document;
    }

    private function storedType(int $id): array
    {
        return $this->manager->getConnection()->fetchAssociative('SELECT document_type, custom_document_type FROM document_request WHERE id = ?', [$id]);
    }
}
