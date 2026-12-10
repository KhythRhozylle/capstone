<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\Entity\Campus;
use App\Entity\OfficeDocumentColumn;
use App\Entity\OfficeDocumentRecord;
use App\Entity\OfficeDocumentSheet;
use App\Entity\OfficeDocumentStatus;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/** Register pages (tabs) of Document Monitoring: each tab is its own register with its own records and columns. */
class OfficeDocumentSheetTest extends WebTestCase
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

    public function testAnOfficeStartsWithTheStarterTabsShownAboveTheTable(): void
    {
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertResponseIsSuccessful();
        self::assertSame(OfficeDocumentSheet::DEFAULT_NAMES, $crawler->filter('.sheet-tab-name')->each(static fn (Crawler $tab) => $tab->text()));
        self::assertSelectorTextSame('.sheet-tab.is-active .sheet-tab-name', 'CORRESPONDENCE');
        self::assertSelectorExists('.sheet-tab.is-active a[aria-current="page"]');
        self::assertSelectorCount(1, 'a[aria-current="page"][data-turbo-frame="document-register"]');
        self::assertSelectorExists('.sheet-tab-add');
        // Title and toolbar first, then the tabs, then the table, all inside the frame that tab switches replace.
        $panel = $crawler->filter('turbo-frame#document-register > .sheet-panel');
        self::assertCount(1, $panel);
        $order = $panel->children()->each(static fn (Crawler $node) => $node->attr('class') ?? $node->nodeName());
        $header = array_search('panel-header', $order, true);
        $tabs = array_search('sheet-tabs', $order, true);
        $table = array_search('table-wrap document-sheet', $order, true);
        self::assertTrue(false !== $header && false !== $tabs && false !== $table && $header < $tabs && $tabs < $table, 'Tabs sit between the title bar and the table: '.implode(', ', $order));
        // Opening the page twice does not create the starter tabs twice.
        $this->client->request('GET', '/staff/documents');
        self::assertSame(count(OfficeDocumentSheet::DEFAULT_NAMES), $this->manager->getRepository(OfficeDocumentSheet::class)->count([]));
    }

    public function testEachTabKeepsItsOwnRecordsPrintsAndExports(): void
    {
        [$correspondence, $purchase] = [$this->sheet('CORRESPONDENCE'), $this->sheet('PURCHASE REQUEST')];
        $this->addRecord($correspondence, 'Letter from the registrar');
        $this->addRecord($purchase, 'PR for office supplies');
        self::assertSame($correspondence->getId(), $this->record('Letter from the registrar')->getSheet()->getId());
        self::assertSame($purchase->getId(), $this->record('PR for office supplies')->getSheet()->getId());

        $this->client->request('GET', '/staff/documents?sheet='.$correspondence->getId());
        self::assertSelectorTextContains('.office-document-table', 'Letter from the registrar');
        self::assertStringNotContainsString('PR for office supplies', $this->tableHtml());
        self::assertSelectorExists('a[href="/staff/document-records/print?sheet='.$correspondence->getId().'"]');
        self::assertSelectorExists('a[href="/staff/document-records/pdf?sheet='.$correspondence->getId().'"]');

        $this->client->request('GET', '/staff/documents?sheet='.$purchase->getId());
        self::assertSelectorTextSame('.sheet-tab.is-active .sheet-tab-name', 'PURCHASE REQUEST');
        self::assertSelectorTextContains('.office-document-table', 'PR for office supplies');
        self::assertStringNotContainsString('Letter from the registrar', $this->tableHtml());

        // Editing a record leaves it in its own tab.
        $id = $this->record('PR for office supplies')->getId();
        $form = $this->client->getCrawler()->filter('form[name="office_record_'.$id.'"]')->form(['office_record_'.$id.'[particular]' => 'PR for office supplies (revised)']);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame($purchase->getId(), $this->manager->find(OfficeDocumentRecord::class, $id)->getSheet()->getId());

        $this->client->request('GET', '/staff/document-records/print?sheet='.$purchase->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'PURCHASE REQUEST');
        self::assertSelectorTextContains('table', 'PR for office supplies (revised)');
        self::assertStringNotContainsString('Letter from the registrar', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/staff/document-records/pdf?sheet='.$purchase->getId());
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF-', $this->client->getResponse()->getContent());
        self::assertStringContainsString('office-document-register-purchase-request.pdf', $this->client->getResponse()->headers->get('Content-Disposition'));

        // Without a tab named, every register is exported, each under its own heading.
        $this->client->request('GET', '/staff/document-records/print');
        self::assertSelectorTextSame('h1', 'All document registers');
        self::assertSame(['CORRESPONDENCE', 'PURCHASE REQUEST'], $this->client->getCrawler()->filter('h2')->each(static fn (Crawler $h) => $h->text()));

        // The archive lists only the open tab's deleted records.
        $this->archive($this->record('Letter from the registrar'));
        $this->client->request('GET', '/staff/document-records/archive?sheet='.$purchase->getId());
        self::assertStringNotContainsString('Letter from the registrar', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/staff/document-records/archive?sheet='.$correspondence->getId());
        self::assertStringContainsString('Letter from the registrar', $this->client->getResponse()->getContent());
    }

    public function testTheLastOpenedTabIsReopened(): void
    {
        $orders = $this->sheet('PURCHASE ORDER');
        $this->client->request('GET', '/staff/documents?sheet='.$orders->getId());
        $this->client->request('GET', '/staff/documents');
        self::assertSelectorTextSame('.sheet-tab.is-active .sheet-tab-name', 'PURCHASE ORDER');
        // An unknown or foreign tab id falls back instead of failing.
        $this->client->request('GET', '/staff/documents?sheet=999999');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.sheet-tab.is-active .sheet-tab-name', 'PURCHASE ORDER');
    }

    public function testPagesCanBeAddedAndRenamedWithoutTouchingTheirRecords(): void
    {
        $token = $this->token();
        $this->client->request('POST', '/staff/document-records/sheets/new', ['_token' => $token, 'name' => '  Travel   orders ']);
        self::assertResponseStatusCodeSame(201);
        $created = $this->json();
        self::assertSame('Travel orders', $created['name']);
        self::assertSame('/staff/documents?sheet='.$created['id'], $created['url']);
        $this->client->request('GET', $created['url']);
        self::assertSelectorTextSame('.sheet-tab.is-active .sheet-tab-name', 'Travel orders');
        self::assertSame('Travel orders', $this->client->getCrawler()->filter('.sheet-tab-name')->last()->text());

        foreach (['TRAVEL ORDERS' => 'already has a register page named', '   ' => 'Enter a page name.', str_repeat('x', 81) => 'up to 80 characters'] as $name => $message) {
            $this->client->request('POST', '/staff/document-records/sheets/new', ['_token' => $token, 'name' => $name]);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString($message, $this->client->getResponse()->getContent());
        }
        $this->client->request('POST', '/staff/document-records/sheets/new', ['_token' => 'invalid', 'name' => 'Sneaky']);
        self::assertResponseStatusCodeSame(403);

        $sheet = $this->manager->find(OfficeDocumentSheet::class, $created['id']);
        $this->addRecord($sheet, 'Travel order for the summit');
        $this->client->request('POST', '/staff/document-records/sheets/'.$sheet->getId().'/rename', ['_token' => $token, 'name' => 'TRAVEL ORDERS 2026']);
        self::assertResponseIsSuccessful();
        self::assertSame('TRAVEL ORDERS 2026', $this->json()['name']);
        $this->manager->clear();
        self::assertSame($sheet->getId(), $this->record('Travel order for the summit')->getSheet()->getId());
        $this->client->request('POST', '/staff/document-records/sheets/'.$sheet->getId().'/rename', ['_token' => $token, 'name' => 'correspondence']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testPagesCanBeColouredFromTheFixedPalette(): void
    {
        $token = $this->token();
        $sheet = $this->sheet('PURCHASE ORDER');
        $url = '/staff/document-records/sheets/'.$sheet->getId().'/color';
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertSame(['', ...OfficeDocumentSheet::COLOR_VALUES], $crawler->filter('.sheet-tab-swatch')->each(static fn (Crawler $swatch) => $swatch->attr('data-color')));

        $this->client->request('POST', $url, ['_token' => $token, 'color' => '#FEF9C3']);
        self::assertResponseIsSuccessful();
        self::assertSame('#FEF9C3', $this->json()['color']);
        $this->client->request('GET', '/staff/documents');
        self::assertSelectorExists('.sheet-tab[data-sheet-id="'.$sheet->getId().'"][data-color="#FEF9C3"][style*="--tab-color: #FEF9C3"]');

        foreach (['#123456', 'red', 'javascript:alert(1)'] as $bad) {
            $this->client->request('POST', $url, ['_token' => $token, 'color' => $bad]);
            self::assertResponseStatusCodeSame(422);
        }
        $this->client->request('POST', $url, ['_token' => 'invalid', 'color' => '#DBEAFE']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', $url, ['_token' => $token, 'color' => '']);
        self::assertResponseIsSuccessful();
        $this->manager->clear();
        self::assertNull($this->manager->find(OfficeDocumentSheet::class, $sheet->getId())->getColor());

        $this->login('studententerprise@norsu.edu.ph');
        $this->client->request('POST', $url, ['_token' => $this->token(), 'color' => '#DBEAFE']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testPagesWithRecordsCannotBeDeletedAndNothingIsDeletedSilently(): void
    {
        $token = $this->token();
        $correspondence = $this->sheet('CORRESPONDENCE');
        $this->addRecord($correspondence, 'Keep me safe');
        $url = '/staff/document-records/sheets/'.$correspondence->getId().'/delete';

        $this->client->request('POST', $url, ['_token' => $token]);
        self::assertResponseStatusCodeSame(422, 'Deletion needs explicit confirmation.');
        $this->client->request('POST', $url, ['_token' => $token, 'confirm' => 'DELETE']);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('still has 1 record', $this->client->getResponse()->getContent());
        self::assertNotNull($this->manager->find(OfficeDocumentSheet::class, $correspondence->getId()));

        // Once its only record is archived the page may go, and the archived record moves to another page's archive.
        $record = $this->record('Keep me safe');
        $this->archive($record);
        $this->client->request('GET', '/staff/documents?sheet='.$correspondence->getId());
        self::assertSelectorExists('.sheet-tab[data-sheet-id="'.$correspondence->getId().'"][data-active-count="0"][data-archived-count="1"]');
        $this->client->request('POST', $url, ['_token' => $token, 'confirm' => 'DELETE']);
        self::assertResponseIsSuccessful();
        $result = $this->json();
        self::assertSame(1, $result['movedArchived']);
        self::assertSame('OIC TRANSACTIONS', $result['next']['name']);
        $this->manager->clear();
        self::assertNull($this->manager->find(OfficeDocumentSheet::class, $correspondence->getId()));
        $kept = $this->manager->find(OfficeDocumentRecord::class, $record->getId());
        self::assertNotNull($kept);
        self::assertSame('OIC TRANSACTIONS', $kept->getSheet()->getName());
        self::assertNotNull($kept->getArchivedAt());
    }

    public function testEmptyPagesAndTheirColumnsAreDeletedButTheLastPageStays(): void
    {
        $token = $this->token();
        $sheets = $this->manager->getRepository(OfficeDocumentSheet::class)->findBy([], ['position' => 'ASC']);
        $column = new OfficeDocumentColumn($sheets[0]);
        $column->setLabel('Reference');
        $this->manager->persist($column);
        $this->manager->flush();
        $columnId = $column->getId();
        foreach ($sheets as $index => $sheet) {
            $this->client->request('POST', '/staff/document-records/sheets/'.$sheet->getId().'/delete', ['_token' => $token, 'confirm' => 'DELETE']);
            if ($index < count($sheets) - 1) {
                self::assertResponseIsSuccessful();
            } else {
                self::assertResponseStatusCodeSame(409);
                self::assertStringContainsString('at least one register page', $this->client->getResponse()->getContent());
            }
        }
        $this->manager->clear();
        self::assertSame(1, $this->manager->getRepository(OfficeDocumentSheet::class)->count([]));
        self::assertNull($this->manager->find(OfficeDocumentColumn::class, $columnId));
    }

    public function testColumnsBelongToTheTabTheyWereAddedTo(): void
    {
        [$first, $second] = [$this->sheet('CORRESPONDENCE'), $this->sheet('DV / ORS')];
        $crawler = $this->client->request('GET', '/staff/documents?sheet='.$second->getId());
        $form = $crawler->selectButton('Insert column')->form(['office_document_column[label]' => 'ORS number']);
        self::assertStringEndsWith('?sheet='.$second->getId(), $form->getUri());
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(201);
        $column = $this->json();
        self::assertSame($second->getId(), $column['sheetId']);
        $this->client->request('GET', '/staff/documents?sheet='.$second->getId());
        self::assertSelectorTextContains('th[data-column-id="'.$column['id'].'"]', 'ORS number');
        $this->client->request('GET', '/staff/documents?sheet='.$first->getId());
        self::assertSelectorNotExists('th[data-column-id="'.$column['id'].'"]');
        // The same column name may be reused on another tab.
        $crawler = $this->client->getCrawler();
        $this->client->submit($crawler->selectButton('Insert column')->form(['office_document_column[label]' => 'ORS number']), [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($first->getId(), $this->json()['sheetId']);
    }

    public function testOtherOfficesCannotUseOrManageThisOfficesPages(): void
    {
        $sheet = $this->sheet('CORRESPONDENCE');
        $this->addRecord($sheet, 'Government office letter');
        $token = $this->token();
        $this->login('studententerprise@norsu.edu.ph');
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Government office letter', $this->client->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('.sheet-tab[data-sheet-id="'.$sheet->getId().'"]'));
        $otherToken = $this->token();
        foreach (['/rename' => ['name' => 'Hijacked'], '/delete' => ['confirm' => 'DELETE']] as $action => $fields) {
            $this->client->request('POST', '/staff/document-records/sheets/'.$sheet->getId().$action, ['_token' => $otherToken] + $fields);
            self::assertResponseStatusCodeSame(403);
        }
        foreach (['/staff/document-records/row?sheet=', '/staff/document-records/print?sheet=', '/staff/document-records/archive?sheet='] as $path) {
            $this->client->request('GET', $path.$sheet->getId());
            self::assertResponseStatusCodeSame(403);
        }
        // A new record cannot be filed into another office's page by editing the form action.
        $crawler = $this->client->request('GET', '/staff/documents');
        $form = $crawler->filter('form[name="office_record_new"]')->form(['office_record_new[campus]' => $this->campus()->getId(), 'office_record_new[particular]' => 'Misfiled', 'office_record_new[receivedAt]' => '2026-10-20', 'office_record_new[status]' => $this->statusId('pending')]);
        $this->client->request('POST', '/staff/document-records/new?inline=1&sheet='.$sheet->getId(), $form->getPhpValues(), server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy(['particular' => 'Misfiled']));
        $this->manager->clear();
        self::assertSame('CORRESPONDENCE', $this->manager->find(OfficeDocumentSheet::class, $sheet->getId())->getName());

        $campus = $this->campus();
        $student = (new User())->setEmail('sheet-student@example.test')->setFirstName('Student')->setLastName('Test')->setPassword('unused')->setCampus($campus)->setRoles(['ROLE_STUDENT']);
        $this->manager->persist($student);
        $this->manager->flush();
        $this->client->loginUser($student);
        $this->client->request('POST', '/staff/document-records/sheets/new', ['_token' => $token, 'name' => 'Student page']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testDirectorsSeeTheirUnitsTabsThatHoldRecordsAlongsideTheirOwn(): void
    {
        $this->addRecord($this->sheet('PURCHASE ORDER'), 'Unit purchase order');
        // Student Government is one of the SDS director's units.
        $this->login('sds@norsu.edu.ph');
        $crawler = $this->client->request('GET', '/staff/documents');
        self::assertResponseIsSuccessful();
        $foreign = $crawler->filter('.sheet-tab.is-foreign');
        self::assertSame(['PURCHASE ORDER'], $foreign->filter('.sheet-tab-name')->each(static fn (Crawler $tab) => $tab->text()));
        self::assertCount(0, $foreign->filter('.sheet-tab-menu-btn'), 'Other offices\' tabs cannot be renamed or deleted here.');
        $this->client->click($foreign->filter('a')->link());
        self::assertSelectorTextContains('.office-document-table', 'Unit purchase order');
        self::assertSelectorNotExists('form[name="office_record_new"]');
    }

    private function addRecord(OfficeDocumentSheet $sheet, string $particular): void
    {
        $crawler = $this->client->request('GET', '/staff/documents?sheet='.$sheet->getId(), server: ['HTTP_ACCEPT' => 'text/html']);
        $form = $crawler->filter('form[name="office_record_new"]')->form([
            'office_record_new[campus]' => $this->campus()->getId(),
            'office_record_new[particular]' => $particular,
            'office_record_new[amount]' => '100.00',
            'office_record_new[receivedAt]' => '2026-10-20',
            'office_record_new[status]' => $this->statusId('pending'),
        ]);
        self::assertStringContainsString('sheet='.$sheet->getId(), $form->getUri());
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
    }

    private function archive(OfficeDocumentRecord $record): void
    {
        $crawler = $this->client->request('GET', '/staff/documents?sheet='.$record->getSheet()->getId(), server: ['HTTP_ACCEPT' => 'text/html']);
        $delete = $crawler->filter('tr[data-record-id="'.$record->getId().'"] button[data-action="document-sheet#remove"]');
        $this->client->request('POST', $delete->attr('data-url'), ['_token' => $delete->attr('data-token')], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
    }

    private function sheet(string $name): OfficeDocumentSheet
    {
        $this->client->request('GET', '/staff/documents');

        return $this->manager->getRepository(OfficeDocumentSheet::class)->findOneBy(['name' => $name, 'unit' => $this->currentUnit()]);
    }

    private function currentUnit(): \App\Entity\SasUnit
    {
        return $this->manager->getRepository(User::class)->findOneBy(['email' => 'studentgovernment@norsu.edu.ph'])->getStaffUnit();
    }

    private function record(string $particular): OfficeDocumentRecord
    {
        return $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy(['particular' => $particular]);
    }

    private function token(): string
    {
        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);

        return $crawler->filter('nav.sheet-tabs')->attr('data-document-tabs-token-value');
    }

    private function tableHtml(): string
    {
        return $this->client->getCrawler()->filter('.office-document-table')->html();
    }

    private function json(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function campus(): Campus
    {
        return $this->manager->getRepository(Campus::class)->findOneBy(['code' => 'BAIS1']);
    }

    private function statusId(string $code): int
    {
        return $this->manager->getRepository(OfficeDocumentStatus::class)->findOneBy(['code' => $code])->getId();
    }

    private function login(string $email): User
    {
        $official = $this->manager->getRepository(User::class)->findOneBy(['email' => $email]);
        $this->client->loginUser($official);

        return $official;
    }
}
