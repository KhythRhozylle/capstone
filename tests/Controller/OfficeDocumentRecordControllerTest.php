<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\Entity\Campus;
use App\Entity\OfficeDocumentRecord;
use App\Entity\User;
use App\Entity\OfficeDocumentStatus;
use App\Service\StaffWorkspace;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class OfficeDocumentRecordControllerTest extends WebTestCase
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
        $this->login('studentgovernment@norsu.edu.ph');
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

    public function testDropdownsContainTheCampusListAndExactlyFourStatuses(): void
    {
        $crawler = $this->client->request('GET', '/staff/document-records/new');
        self::assertResponseIsSuccessful();
        self::assertCount($this->manager->getRepository(Campus::class)->count([]), $crawler->filter('select[name="office_document_record[campus]"] option')->reduce(static fn ($option) => '' !== $option->attr('value')));
        self::assertSame(['Pending', 'Approved', 'For releasing', 'Released'], $crawler->filter('select[name="office_document_record[status]"] option')->reduce(static fn ($option) => '' !== $option->attr('value'))->each(static fn ($option) => $option->text()));
        self::assertSelectorNotExists('select[name*="student"]');
        self::assertSelectorExists('.side-nav a[href="/staff/documents"][aria-current="page"]');
    }

    public function testMonitoringAndTrackingAreSeparatePagesUnderTheDocumentsMenu(): void
    {
        $this->client->request('GET', '/staff/documents');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.sheet-panel[data-controller="document-sheet"]');
        self::assertSelectorNotExists('a[href^="/staff/documents/"].table-link');
        self::assertStringNotContainsString('Student document requests', $this->client->getResponse()->getContent());
        self::assertSelectorExists('.side-nav-group[data-nav-group-open-value="true"] a[href="/staff/documents"][aria-current="page"]');
        self::assertSelectorExists('.side-nav-group a[href="/staff/document-tracking"]');
        self::assertSelectorNotExists('.side-nav a.side-nav-link:not(.side-nav-child)[href="/staff/documents"]');

        $this->client->request('GET', '/staff/document-tracking');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Document tracking');
        self::assertSelectorTextContains('main', 'Student document requests');
        // Same list design as the Appointments page.
        self::assertSelectorExists('.people-header .people-actions a.people-add[href="/staff/documents"]');
        self::assertSelectorExists('.people-card[data-controller="paged-table"] table.people-table');
        self::assertSelectorNotExists('.sheet-panel');
        self::assertSelectorExists('.side-nav-group[data-nav-group-open-value="true"] a[href="/staff/document-tracking"][aria-current="page"]');
    }

    public function testOfficialRecordsEditsPrintsExportsAndDeletesAnOfficeDocument(): void
    {
        $this->submit();
        self::assertResponseStatusCodeSame(303);
        $record = $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy([]);
        self::assertNotNull($record);
        $id = $record->getId();
        self::assertSame('BAIS1', $record->getCampus()->getCode());
        self::assertSame('1234.50', $record->getAmount());
        self::assertSame('2026-10-20', $record->getReceivedAt()->format('Y-m-d'));
        self::assertSame('Roche Cabanlit', $record->getReceivedBy());
        self::assertSame('pending', $record->getStatus()->getCode());
        $this->client->request('GET', '/staff/documents');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.office-document-table', 'Office certification payment');
        self::assertSelectorTextContains('.office-document-table', 'Bais Campus I');
        $this->client->request('GET', '/staff/document-records/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Save changes', [
            'office_document_record[status]' => $this->statusId('released'),
            'office_document_record[releasedAt]' => '2026-10-22',
            'office_document_record[releasedBy]' => 'Releasing Officer',
            'office_document_record[particular]' => 'Updated office certification',
        ]);
        self::assertResponseStatusCodeSame(303);
        $record = $this->manager->find(OfficeDocumentRecord::class, $id);
        self::assertSame('released', $record->getStatus()->getCode());
        self::assertSame('2026-10-22', $record->getReleasedAt()->format('Y-m-d'));
        self::assertSame('Roche Cabanlit', $record->getReleasedBy());
        foreach (['/staff/document-records/'.$id.'/print', '/staff/document-records/print'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('table', 'Updated office certification');
            self::assertSelectorTextContains('table', 'Roche Cabanlit');
            self::assertSelectorExists('[data-print-document]');
        }
        foreach (['/staff/document-records/'.$id.'/pdf', '/staff/document-records/pdf'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'application/pdf');
            self::assertStringStartsWith('%PDF-', $this->client->getResponse()->getContent());
            self::assertStringContainsString('%%EOF', $this->client->getResponse()->getContent());
            self::assertStringContainsString('attachment;', $this->client->getResponse()->headers->get('Content-Disposition'));
        }
        $this->client->request('POST', '/staff/document-records/'.$id.'/delete', ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', '/staff/document-records/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Updated office certification');
        $token = $crawler->filter('form[action$="/delete"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/staff/document-records/'.$id.'/delete', ['_token' => $token]);
        // Deleting returns to the register tab the record was in.
        self::assertResponseRedirects('/staff/documents?sheet='.$record->getSheet()->getId(), 303);
        self::assertNotNull($this->manager->find(OfficeDocumentRecord::class, $id)->getArchivedAt());
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertCount(0, $crawler->filter('tr[data-record-id="'.$id.'"]'));
    }

    public function testDeletedDocumentsAreStoredInTheArchiveAndCanBeRestored(): void
    {
        $this->submit();
        $id = $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy([])->getId();
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertSelectorExists('.sheet-archive-btn[data-action="document-sheet#openArchive"]');
        $delete = $crawler->filter('tr[data-record-id="'.$id.'"] button[data-action="document-sheet#remove"]');
        $this->client->request('POST', $delete->attr('data-url'), ['_token' => $delete->attr('data-token')], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/staff/document-records/archive');
        self::assertResponseIsSuccessful();
        $restore = $crawler->filter('button[data-action="document-sheet#restore"]');
        self::assertCount(1, $restore);
        $this->client->request('POST', $restore->attr('data-url'), ['_token' => 'invalid'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $restore->attr('data-url'), ['_token' => $restore->attr('data-token')], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $this->manager->clear();
        self::assertNull($this->manager->find(OfficeDocumentRecord::class, $id)->getArchivedAt());
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertCount(1, $crawler->filter('tr[data-record-id="'.$id.'"]'));
    }

    public function testOfficialsCanAddAndEditStatuses(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertSelectorExists('[data-status-dialog]');
        $token = $crawler->filter('[data-status-dialog]')->attr('data-token');
        $this->client->request('POST', '/staff/document-statuses/new', ['name' => 'On hold', 'color' => '#336699', '_token' => 'invalid'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/staff/document-statuses/new', ['name' => 'On hold', 'color' => 'blue', '_token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/staff/document-statuses/new', ['name' => 'On hold', 'color' => '#336699', '_token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(201);
        $status = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('#ffffff', $status['textColor']);
        $this->client->request('POST', '/staff/document-statuses/new', ['name' => 'ON HOLD', 'color' => '#336699', '_token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/staff/document-statuses/'.$status['id'].'/edit', ['name' => 'Waiting', 'color' => '#ffe599', '_token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $this->submit(['status' => (string) $status['id']]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('Waiting', $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy([])->getStatus()->getLabel());
    }

    public function testOfficialsCanAddAndRenameCampuses(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        $token = $crawler->filter('[data-campus-dialog]')->attr('data-token');
        $this->client->request('POST', '/staff/campuses/new', ['name' => 'Test Satellite Campus', '_token' => 'invalid'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/staff/campuses/new', ['name' => 'Test Satellite Campus', '_token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(201);
        $campus = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/staff/campuses/new', ['name' => 'test satellite campus', '_token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/staff/campuses/'.$campus['id'].'/edit', ['name' => 'Renamed Satellite Campus', '_token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertSelectorExists('[data-campus-dialog] [data-manager-list] input[value="Renamed Satellite Campus"]');
    }

    public function testEveryStatusCanBeSaved(): void
    {
        foreach ($this->manager->getRepository(OfficeDocumentStatus::class)->findAll() as $status) {
            $this->submit(['status' => (string) $status->getId(), 'releasedAt' => '2026-10-22', 'releasedBy' => 'Releasing Officer']);
            self::assertResponseStatusCodeSame(303);
        }
        self::assertSame(4, $this->manager->getRepository(OfficeDocumentRecord::class)->count([]));
    }

    public function testInvalidRecordsAreRejectedWithoutSaving(): void
    {
        foreach ([
            ['particular' => ''],
            ['amount' => '-0.01'],
            ['amount' => 'not money'],
            ['amount' => '10000000000'],
            ['receivedAt' => ''],
            ['campus' => '999999'],
            ['status' => '999999'],
            ['status' => $this->statusId('released'), 'releasedAt' => '', 'releasedBy' => ''],
            ['releasedAt' => '2026-10-19', 'releasedBy' => 'Too early'],
        ] as $changes) {
            $this->submit($changes, false);
            self::assertResponseStatusCodeSame(422, json_encode($changes));
            self::assertSame(0, $this->manager->getRepository(OfficeDocumentRecord::class)->count([]));
        }
    }

    public function testOtherOfficesAndStudentsCannotAccessTheRecordsOrExports(): void
    {
        $this->login('studententerprise@norsu.edu.ph');
        $this->submit(['particular' => 'Foreign office secret']);
        self::assertResponseStatusCodeSame(303);
        $id = $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy([])->getId();
        $this->login('studentgovernment@norsu.edu.ph');
        foreach (['/staff/documents', '/staff/document-records/print'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('Foreign office secret', $this->client->getResponse()->getContent());
        }
        foreach (['', '/edit', '/print', '/pdf'] as $suffix) {
            $this->client->request('GET', '/staff/document-records/'.$id.$suffix);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('POST', '/staff/document-records/'.$id.'/delete');
        self::assertResponseStatusCodeSame(403);
        $campus = $this->manager->getRepository(Campus::class)->findOneBy(['code' => 'MAIN']);
        $student = (new User())->setEmail('register-student@example.test')->setFirstName('Student')->setLastName('Test')->setPassword('unused')->setCampus($campus)->setRoles(['ROLE_STUDENT']);
        $this->manager->persist($student);
        $this->manager->flush();
        $this->client->loginUser($student);
        foreach (['/staff/document-records/new', '/staff/document-records/'.$id, '/staff/document-records/print', '/staff/document-records/pdf'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testDirectorsAndVpsasCanRecordDocumentsForTheirOffices(): void
    {
        foreach (['sds@norsu.edu.ph', 'sws@norsu.edu.ph', 'isps@norsu.edu.ph', 'vpsas@norsu.edu.ph', 'care@norsu.edu.ph'] as $email) {
            $official = $this->login($email);
            $expected = self::getContainer()->get(StaffWorkspace::class)->personalUnit($official)->getId();
            $this->submit(['particular' => $email]);
            self::assertResponseStatusCodeSame(303);
            $record = $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy(['particular' => $email]);
            self::assertSame($expected, $record->getUnit()->getId());
            $this->client->request('GET', '/staff/document-records/'.$record->getId());
            self::assertResponseIsSuccessful();
        }
    }

    public function testOfficialsCanAddEditAndDeleteRowsDirectlyFromTheMonitoringTable(): void
    {
        $campus = $this->manager->getRepository(Campus::class)->findOneBy(['code' => 'BAIS1']);
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-controller="document-sheet"]');
        self::assertSelectorNotExists('.office-document-table button[type="submit"]');
        $form = $crawler->filter('form[name="office_record_new"]')->form([
            'office_record_new[campus]' => $campus->getId(),
            'office_record_new[particular]' => 'Inline register entry',
            'office_record_new[amount]' => '250.50',
            'office_record_new[receivedAt]' => '2026-10-20', 'office_record_new[status]' => $this->statusId('pending'),
            'office_record_new[receivedBy]' => 'Inline Receiver',
            'office_record_new[status]' => $this->statusId('pending'),
        ]);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Inline register entry', $response['html']);
        self::assertStringContainsString('data-new="false"', $response['html']);
        self::assertStringContainsString('data-new="true"', $response['newRow']);
        $record = $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy(['particular' => 'Inline register entry']);
        self::assertNotNull($record);
        $id = $record->getId();
        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        $form = $crawler->filter('tr[data-record-id="'.$id.'"]')->filter('form')->form([
            'office_record_'.$id.'[particular]' => 'Edited directly in the sheet',
            'office_record_'.$id.'[status]' => $this->statusId('approved'),
        ]);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $record = $this->manager->find(OfficeDocumentRecord::class, $id);
        self::assertSame('Edited directly in the sheet', $record->getParticular());
        self::assertSame('approved', $record->getStatus()->getCode());
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNull($response['newRow']);
        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        $delete = $crawler->filter('tr[data-record-id="'.$id.'"] button[data-action="document-sheet#remove"]');
        $this->client->request('POST', $delete->attr('data-url'), ['_token' => $delete->attr('data-token')], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString('{"deleted":true,"archived":true}', $this->client->getResponse()->getContent());
        self::assertSame(1, $this->manager->getRepository(OfficeDocumentRecord::class)->count([]));
    }

    public function testInlineRowErrorsPreserveInputAndDoNotSaveInvalidOrUnprotectedRequests(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        $form = $crawler->filter('form[name="office_record_new"]')->form([
            'office_record_new[particular]' => 'Keep this entry',
            'office_record_new[receivedAt]' => '',
        ]);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Keep this entry', $response['html']);
        self::assertStringContainsString('This value should not be null.', $response['html']);
        self::assertSame(0, $this->manager->getRepository(OfficeDocumentRecord::class)->count([]));
        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        $form = $crawler->filter('form[name="office_record_new"]')->form([
            'office_record_new[particular]' => 'Invalid token entry',
            'office_record_new[_token]' => 'invalid',
        ]);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->manager->getRepository(OfficeDocumentRecord::class)->count([]));
    }

    public function testSharedAccountUsesTheActiveProfileAndPreservesReceiptAndReleaseNames(): void
    {
        $this->login('vpsas@norsu.edu.ph');
        $profiles = \App\Enum\OfficeProfile::cases();
        foreach ($profiles as $index => $receiver) {
            $releaser = $profiles[($index + 1) % count($profiles)];
            $editor = $profiles[($index + 2) % count($profiles)];
            $this->switchProfile($receiver->label());
            $crawler = $this->client->request('GET', '/staff/documents');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('input[name="office_record_new[receivedBy]"][readonly][value="'.$receiver->label().'"]');
            $form = $crawler->filter('form[name="office_record_new"]')->form([
                'office_record_new[particular]' => 'Received by '.$receiver->value,
                'office_record_new[receivedBy]' => 'Forged receiver',
                'office_record_new[receivedAt]' => '2026-10-20',
                'office_record_new[status]' => $this->statusId('pending'),
            ]);
            $form['office_record_new[campus]']->select($form['office_record_new[campus]']->availableOptionValues()[1]);
            $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            $record = $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy(['particular' => 'Received by '.$receiver->value]);
            $id = $record->getId();
            self::assertSame($receiver->label(), $record->getReceivedBy());
            self::assertNull($record->getReleasedBy());
            $this->switchProfile($releaser->label());
            $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
            $form = $crawler->filter('tr[data-record-id="'.$id.'"]')->filter('form')->form([
                'office_record_'.$id.'[status]' => $this->statusId('released'),
                'office_record_'.$id.'[releasedAt]' => '2026-10-24',
                'office_record_'.$id.'[receivedBy]' => 'Changed receiver',
                'office_record_'.$id.'[releasedBy]' => 'Forged releaser',
            ]);
            $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            $record = $this->manager->find(OfficeDocumentRecord::class, $id);
            self::assertSame($receiver->label(), $record->getReceivedBy());
            self::assertSame($releaser->label(), $record->getReleasedBy());
            $this->switchProfile($editor->label());
            $this->client->request('GET', '/staff/document-records/'.$id.'/edit');
            $this->client->submitForm('Save changes', ['office_document_record[amount]' => '20.00']);
            self::assertResponseStatusCodeSame(303);
            $record = $this->manager->find(OfficeDocumentRecord::class, $id);
            self::assertSame($receiver->label(), $record->getReceivedBy());
            self::assertSame($releaser->label(), $record->getReleasedBy());
            $this->client->request('GET', '/staff/document-records/'.$id.'/print');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('table', $receiver->label());
            self::assertSelectorTextContains('table', $releaser->label());
        }
    }

    public function testAutosaveUsesSessionTokensAfterTheStatelessDoubleSubmitStrategyWasUsed(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        $session = $this->client->getRequest()->getSession();
        $session->set('csrf-token', 3);
        $session->save();
        $token = $crawler->filter('input[name="office_record_new[_token]"]')->attr('value');
        self::assertNotSame('csrf-token', $token);
        $form = $crawler->filter('form[name="office_record_new"]')->form(['office_record_new[particular]' => 'Saved without a double-submit cookie', 'office_record_new[receivedAt]' => '2026-10-20', 'office_record_new[status]' => $this->statusId('pending')]);
        $form['office_record_new[campus]']->select($form['office_record_new[campus]']->availableOptionValues()[1]);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->manager->getRepository(OfficeDocumentRecord::class)->count([]));
        $crawler = $this->client->request('GET', '/staff/documents');
        $form = $crawler->filter('form[name="office_record_new"]')->form(['office_record_new[particular]' => 'Rejected token', 'office_record_new[receivedAt]' => '2026-10-20', 'office_record_new[status]' => $this->statusId('pending'), 'office_record_new[_token]' => 'invalid']);
        $form['office_record_new[campus]']->select($form['office_record_new[campus]']->availableOptionValues()[1]);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->manager->getRepository(OfficeDocumentRecord::class)->count([]));
    }

    public function testInsertRowReturnsIndependentRowsThatCanBothAutosave(): void
    {
        $names = [];
        foreach (['First inserted row', 'Second inserted row'] as $particular) {
            $this->client->request('GET', '/staff/document-records/row');
            self::assertResponseIsSuccessful();
            $data = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $crawler = new \Symfony\Component\DomCrawler\Crawler('<table><tbody>'.$data['html'].'</tbody></table>', 'http://localhost/staff/documents');
            $name = $crawler->filter('form')->attr('name');
            $names[] = $name;
            $form = $crawler->filter('form')->form([$name.'[particular]' => $particular, $name.'[receivedAt]' => '2026-10-20', $name.'[status]' => $this->statusId('pending')]);
            $form[$name.'[campus]']->select($form[$name.'[campus]']->availableOptionValues()[1]);
            $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
        }
        self::assertNotSame($names[0], $names[1]);
        self::assertSame(2, $this->manager->getRepository(OfficeDocumentRecord::class)->count([]));
    }

    public function testInsertedColumnsAndValuesPersistAndAppearInPrintAndPdf(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertSelectorExists('.sheet-add[data-action="document-sheet#addRow"]');
        $this->client->submit($crawler->selectButton('Insert column')->form(['office_document_column[label]' => 'Reference number']), [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(201);
        $column = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $id = $column['id'];
        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        self::assertSelectorTextContains('th[data-column-id="'.$id.'"]', 'Reference number');
        $form = $crawler->filter('form[name="office_record_new"]')->form(['office_record_new[particular]' => 'Custom column record', 'office_record_new[receivedAt]' => '2026-10-20', 'office_record_new[status]' => $this->statusId('pending'), 'office_record_new[column_'.$id.']' => 'REF-2026-001']);
        $form['office_record_new[campus]']->select($form['office_record_new[campus]']->availableOptionValues()[1]);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $record = $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy(['particular' => 'Custom column record']);
        self::assertSame('REF-2026-001', $record->getExtraData()[$id]);
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertSelectorExists('input[name="office_record_'.$record->getId().'[column_'.$id.']"][value="REF-2026-001"]');
        $form = $crawler->filter('form[name="office_record_'.$record->getId().'"]')->form(['office_record_'.$record->getId().'[column_'.$id.']' => 'REF-UPDATED']);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/staff/document-records/print');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Reference number');
        self::assertSelectorTextContains('table', 'REF-UPDATED');
        $this->client->request('GET', '/staff/document-records/pdf');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', $this->client->getResponse()->getContent());
    }

    public function testTypedColumnsAreInsertedBesideTheChosenHeaderAndKeepTheirTypes(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        $token = $crawler->filter('input[name="office_document_column[_token]"]')->attr('value');
        $create = function (string $label, string $type, string $after, array $options = []) use ($token): array {
            $this->client->request('POST', '/staff/document-records/columns/new', ['office_document_column' => ['label' => $label, 'type' => $type, 'after' => $after, 'options' => json_encode($options), 'count' => '1', '_token' => $token]], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(201);

            return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        };
        $dropdown = $create('Remarks', 'dropdown', 'campus', ['Urgent', 'Normal', 'Urgent', ' ']);
        $date = $create('Due date', 'date', 'status');
        $amount = $create('Fee', 'amount', $dropdown['key']);
        self::assertSame(['Urgent', 'Normal'], $dropdown['options'], 'Blank and repeated options are dropped.');

        // Order: Campus, Remarks (after Campus), Fee (after Remarks), Particular ... Status, Due date, Actions.
        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        $keys = $crawler->filter('.office-document-table thead th[data-column-key]')->each(static fn ($th) => $th->attr('data-column-key'));
        self::assertSame(['campus', 'column:'.$dropdown['id'], 'column:'.$amount['id'], 'particular', 'amount', 'receivedAt', 'receivedBy', 'releasedAt', 'releasedBy', 'status', 'column:'.$date['id']], $keys);
        $rowKeys = $crawler->filter('form[name="office_record_new"]')->ancestors()->filter('tr')->first()->filter('td[data-column-key]')->each(static fn ($td) => $td->attr('data-column-key'));
        self::assertSame($keys, $rowKeys, 'Every row follows the header order.');

        self::assertSelectorExists('select[name="office_record_new[column_'.$dropdown['id'].']"] option[value="Urgent"]');
        self::assertSelectorExists('input[type="date"][name="office_record_new[column_'.$date['id'].']"]');
        self::assertSelectorExists('.sheet-money input[name="office_record_new[column_'.$amount['id'].']"]');

        $form = $crawler->filter('form[name="office_record_new"]')->form([
            'office_record_new[particular]' => 'Typed columns record', 'office_record_new[receivedAt]' => '2026-10-20', 'office_record_new[status]' => $this->statusId('pending'),
            'office_record_new[column_'.$dropdown['id'].']' => 'Urgent', 'office_record_new[column_'.$date['id'].']' => '2026-11-05', 'office_record_new[column_'.$amount['id'].']' => '1250.5',
        ]);
        $form['office_record_new[campus]']->select($form['office_record_new[campus]']->availableOptionValues()[1]);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $record = $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy(['particular' => 'Typed columns record']);
        self::assertSame('Urgent', $record->getExtraData()[$dropdown['id']]);
        self::assertSame('2026-11-05', $record->getExtraData()[$date['id']]);
        self::assertSame('1250.50', $record->getExtraData()[$amount['id']]);

        // Types and values survive a refresh; a bad amount is rejected without touching the saved one.
        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        $name = 'office_record_'.$record->getId();
        self::assertSelectorExists('select[name="'.$name.'[column_'.$dropdown['id'].']"] option[value="Urgent"][selected]');
        self::assertSelectorExists('input[type="date"][name="'.$name.'[column_'.$date['id'].']"][value="2026-11-05"]');
        $form = $crawler->filter('form[name="'.$name.'"]')->form();
        $values = $form->getPhpValues();
        $values[$name]['column_'.$amount['id']] = 'twelve pesos';
        $this->client->request('POST', $form->getUri(), $values, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        $this->manager->clear();
        self::assertSame('1250.50', $this->manager->getRepository(OfficeDocumentRecord::class)->find($record->getId())->getExtraData()[$amount['id']]);
    }

    public function testColumnsCanBeRenamedAndDropdownOptionsEdited(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        $token = $crawler->filter('input[name="office_document_column[_token]"]')->attr('value');
        $this->client->request('POST', '/staff/document-records/columns/new', ['office_document_column' => ['label' => 'Priority', 'type' => 'dropdown', 'after' => 'status', 'options' => json_encode(['Low', 'High']), 'count' => '1', '_token' => $token]], [], ['HTTP_ACCEPT' => 'application/json']);
        $column = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $this->client->request('POST', '/staff/document-records/columns/'.$column['id'].'/edit', ['label' => 'Urgency', 'options' => json_encode(['Low', 'Medium', 'High']), '_token' => 'invalid'], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/staff/document-records/columns/'.$column['id'].'/edit', ['label' => 'Urgency', 'options' => json_encode([]), '_token' => $token], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/staff/document-records/columns/'.$column['id'].'/edit', ['label' => 'Urgency', 'options' => json_encode(['Low', 'Medium', 'High']), '_token' => $token], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        self::assertSelectorTextContains('th[data-column-id="'.$column['id'].'"]', 'Urgency');
        self::assertSelectorExists('select[name="office_record_new[column_'.$column['id'].']"] option[value="Medium"]');

        // Another office cannot edit this column.
        $this->login('studententerprise@norsu.edu.ph');
        $this->client->request('GET', '/staff/documents');
        $token = $this->client->getCrawler()->filter('input[name="office_document_column[_token]"]')->attr('value');
        $this->client->request('POST', '/staff/document-records/columns/'.$column['id'].'/edit', ['label' => 'Hijacked', 'options' => json_encode(['x']), '_token' => $token], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testCustomColumnsCanBeDeletedAndTheOrderStaysIntact(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        $token = $crawler->filter('input[name="office_document_column[_token]"]')->attr('value');
        $create = function (string $label, string $after) use ($token): array {
            $this->client->request('POST', '/staff/document-records/columns/new', ['office_document_column' => ['label' => $label, 'type' => 'text', 'after' => $after, 'options' => '[]', 'count' => '1', '_token' => $token]], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(201);

            return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        };
        $first = $create('Description', 'campus');
        $second = $create('Notes', $first['key']);

        $this->client->request('POST', '/staff/document-records/columns/'.$first['id'].'/delete', ['_token' => 'invalid'], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/staff/document-records/columns/'.$first['id'].'/delete', ['_token' => $token], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        $keys = $crawler->filter('.office-document-table thead th[data-column-key]')->each(static fn ($th) => $th->attr('data-column-key'));
        self::assertSame(['campus', 'column:'.$second['id'], 'particular', 'amount', 'receivedAt', 'receivedBy', 'releasedAt', 'releasedBy', 'status'], $keys);
        self::assertSelectorNotExists('th[data-column-id="'.$first['id'].'"]');

        // Another office cannot delete it.
        $this->login('studententerprise@norsu.edu.ph');
        $crawler = $this->client->request('GET', '/staff/documents');
        $other = $crawler->filter('input[name="office_document_column[_token]"]')->attr('value');
        $this->client->request('POST', '/staff/document-records/columns/'.$second['id'].'/delete', ['_token' => $other], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(404);
        self::assertNotNull($this->manager->getRepository(\App\Entity\OfficeDocumentColumn::class)->find($second['id']));
    }

    public function testDeletedColumnsKeepTheirValuesAndCanBeRestored(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        $token = $crawler->filter('input[name="office_document_column[_token]"]')->attr('value');
        $post = function (string $url, array $data) {
            $this->client->request('POST', $url, $data, [], ['HTTP_ACCEPT' => 'application/json']);

            return $this->client;
        };
        $post('/staff/document-records/columns/new', ['office_document_column' => ['label' => 'Description', 'type' => 'text', 'after' => 'campus', 'options' => '[]', 'count' => '1', '_token' => $token]]);
        $column = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $id = $column['id'];

        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        $form = $crawler->filter('form[name="office_record_new"]')->form(['office_record_new[particular]' => 'Undo record', 'office_record_new[receivedAt]' => '2026-10-20', 'office_record_new[status]' => $this->statusId('pending'), 'office_record_new[column_'.$id.']' => 'Kept value']);
        $form['office_record_new[campus]']->select($form['office_record_new[campus]']->availableOptionValues()[1]);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        $post('/staff/document-records/columns/'.$id.'/delete', ['_token' => $token]);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        self::assertSelectorNotExists('th[data-column-id="'.$id.'"]');
        // The column is soft-deleted, so its values are still stored on the record.
        $this->manager->clear();
        $record = $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy(['particular' => 'Undo record']);
        self::assertSame('Kept value', $record->getExtraData()[$id]);
        self::assertNotNull($this->manager->getRepository(\App\Entity\OfficeDocumentColumn::class)->find($id)->getDeletedAt());

        $post('/staff/document-records/columns/'.$id.'/restore', ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $post('/staff/document-records/columns/'.$id.'/restore', ['_token' => $token]);
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        self::assertSelectorExists('th[data-column-id="'.$id.'"]');
        self::assertSelectorExists('input[name="office_record_'.$record->getId().'[column_'.$id.']"][value="Kept value"]');

        // A name freed by deleting can be used again; the old deleted column is then dropped for good.
        $post('/staff/document-records/columns/'.$id.'/delete', ['_token' => $token]);
        self::assertResponseIsSuccessful();
        $post('/staff/document-records/columns/new', ['office_document_column' => ['label' => 'Description', 'type' => 'text', 'after' => 'status', 'options' => '[]', 'count' => '1', '_token' => $token]]);
        self::assertResponseStatusCodeSame(201);
        $post('/staff/document-records/columns/'.$id.'/restore', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/staff/documents');
        self::assertSelectorExists('button.sheet-undo[data-restore-url]');
    }

    public function testNewestRowIsListedFirstAfterTheBlankEntryRow(): void
    {
        foreach (['First entry', 'Second entry'] as $particular) {
            $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
            $form = $crawler->filter('form[name="office_record_new"]')->form(['office_record_new[particular]' => $particular, 'office_record_new[receivedAt]' => '2026-10-20', 'office_record_new[status]' => $this->statusId('pending')]);
            $form['office_record_new[campus]']->select($form['office_record_new[campus]']->availableOptionValues()[1]);
            $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
        }
        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        $rows = $crawler->filter('.office-document-table tbody tr[data-document-sheet-row]');
        self::assertSame('true', $rows->eq(0)->attr('data-new'), 'The blank entry row sits on top.');
        $order = $rows->reduce(static fn ($row) => 'false' === $row->attr('data-new'))->each(static fn ($row) => $row->filter('textarea')->text());
        self::assertSame(['Second entry', 'First entry'], $order);
    }

    public function testColumnNamesAreValidatedProtectedAndScopedToTheOffice(): void
    {
        foreach (['', str_repeat('x', 81)] as $label) {
            $crawler = $this->client->request('GET', '/staff/documents');
            $form = $crawler->selectButton('Insert column')->form(['office_document_column[label]' => $label]);
            $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(422);
        }
        $crawler = $this->client->request('GET', '/staff/documents');
        $form = $crawler->selectButton('Insert column')->form(['office_document_column[label]' => 'Secret office field', 'office_document_column[_token]' => 'invalid']);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        $crawler = $this->client->request('GET', '/staff/documents');
        $form = $crawler->selectButton('Insert column')->form(['office_document_column[label]' => 'Secret office field']);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(201);
        $crawler = $this->client->request('GET', '/staff/documents');
        $form = $crawler->selectButton('Insert column')->form(['office_document_column[label]' => 'Secret office field']);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->manager->getRepository(\App\Entity\OfficeDocumentColumn::class)->count([]));
        $this->login('studententerprise@norsu.edu.ph');
        $this->client->request('GET', '/staff/documents');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Secret office field', $this->client->getResponse()->getContent());
    }

    public function testOfficialsCanInsertMultipleRowsAndChooseColumnCount(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertCount(10, $crawler->filter('select[name="office_document_column[count]"] option'));
        $this->client->request('GET', '/staff/document-records/row?count=3');
        self::assertResponseIsSuccessful();
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(3, $response['rows']);
        $names = [];
        foreach ($response['rows'] as $html) {
            $row = new \Symfony\Component\DomCrawler\Crawler('<table><tbody>'.$html.'</tbody></table>');
            $names[] = $row->filter('form')->attr('name');
        }
        self::assertCount(3, array_unique($names));
        self::assertSame(0, $this->manager->getRepository(OfficeDocumentRecord::class)->count([]));
        foreach ([0, 21] as $count) {
            $this->client->request('GET', '/staff/document-records/row?count='.$count);
            self::assertResponseStatusCodeSame(422);
        }
        $crawler = $this->client->request('GET', '/staff/documents');
        $form = $crawler->selectButton('Insert column')->form(['office_document_column[label]' => 'Batch reference', 'office_document_column[count]' => '3']);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(201);
        $response = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['Batch reference 1', 'Batch reference 2', 'Batch reference 3'], array_column($response['columns'], 'label'));
        self::assertSame(3, $this->manager->getRepository(\App\Entity\OfficeDocumentColumn::class)->count([]));
        $this->client->request('GET', '/staff/documents');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.office-document-table thead', 'Batch reference 3');
    }

    public function testColumnBatchesRejectInvalidCountsAndConflictsWithoutPartiallyInserting(): void
    {
        foreach ([0, 11] as $count) {
            $crawler = $this->client->request('GET', '/staff/documents');
            $form = $crawler->selectButton('Insert column')->form(['office_document_column[label]' => 'Invalid count']);
            $values = $form->getPhpValues();
            $values['office_document_column']['count'] = (string) $count;
            $this->client->request('POST', $form->getUri(), $values, server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(422);
        }
        $crawler = $this->client->request('GET', '/staff/documents');
        $form = $crawler->selectButton('Insert column')->form(['office_document_column[label]' => 'Existing 2']);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(201);
        $crawler = $this->client->request('GET', '/staff/documents');
        $form = $crawler->selectButton('Insert column')->form(['office_document_column[label]' => 'Existing', 'office_document_column[count]' => '3']);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->manager->getRepository(\App\Entity\OfficeDocumentColumn::class)->count([]));
        self::assertNull($this->manager->getRepository(\App\Entity\OfficeDocumentColumn::class)->findOneBy(['label' => 'Existing 1']));
    }

    private function statusId(string $code): string
    {
        return (string) $this->manager->getRepository(OfficeDocumentStatus::class)->findOneBy(['code' => $code])->getId();
    }

    private function switchProfile(string $name): void
    {
        // Profiles are switched from the Profile page; switching to the active profile is a no-op.
        $this->client->request('GET', '/vpsas/profile', server: ['HTTP_ACCEPT' => 'text/html']);
        foreach (\App\Enum\OfficeProfile::cases() as $profile) {
            if ($profile->label() === $name && $this->client->getCrawler()->selectButton($profile->displayName())->count()) {
                $this->client->submitForm($profile->displayName());
                self::assertResponseRedirects('/vpsas/profile', 303);
            }
        }
    }

    private function login(string $email): User
    {
        $official = $this->manager->getRepository(User::class)->findOneBy(['email' => $email]);
        $this->client->loginUser($official);

        return $official;
    }

    private function submit(array $changes = [], bool $validate = true): void
    {
        $campus = $this->manager->getRepository(Campus::class)->findOneBy(['code' => 'BAIS1']);
        $values = array_replace(['campus' => (string) $campus->getId(), 'particular' => 'Office certification payment', 'amount' => '1234.50', 'receivedAt' => '2026-10-20', 'receivedBy' => 'Receiving Officer', 'releasedAt' => '', 'releasedBy' => '', 'status' => $this->statusId('pending')], $changes);
        $crawler = $this->client->request('GET', '/staff/document-records/new');
        self::assertResponseIsSuccessful();
        if (!$validate) {
            $values['_token'] = $crawler->filter('input[name="office_document_record[_token]"]')->attr('value');
            $this->client->request('POST', '/staff/document-records/new', ['office_document_record' => $values]);

            return;
        }
        $fields = [];
        foreach ($values as $key => $value) {
            $fields['office_document_record['.$key.']'] = $value;
        }
        $this->client->submitForm('Save record', $fields);
    }
}
