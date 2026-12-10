<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\DataFixtures\SampleSasAccounts;
use App\Entity\AccountAuditLog;
use App\Entity\Campus;
use App\Entity\OfficeActivity;
use App\Entity\OfficeDocumentRecord;
use App\Entity\OfficeDocumentSheet;
use App\Entity\OfficeDocumentStatus;
use App\Entity\SasUnit;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Activity Logs: system-level monitoring for administrators, document-level monitoring per office, and nobody
 * seeing another office's document activity because of their role alone.
 */
class ActivityLogTest extends WebTestCase
{
    private const TAB_KEY = 'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210';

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

    public function testDocumentChangesAreLoggedWithRoleOfficeRecordAndValuesBeforeAndAfter(): void
    {
        $this->client->loginUser($this->user('studentgovernment@norsu.edu.ph'));
        $record = $this->addRecord('Letter from the Supreme Student Council');
        $this->client->request('GET', '/staff/document-records/'.$record->getId().'/edit');
        $this->client->submitForm('Save changes', ['office_document_record[status]' => $this->statusId('released'), 'office_document_record[releasedAt]' => '2026-10-22']);
        self::assertResponseStatusCodeSame(303);
        $this->client->request('GET', '/staff/document-records/'.$record->getId().'/print');
        self::assertResponseIsSuccessful();

        $entries = $this->documentEntries();
        [$print, $edit, $add] = [$entries[0], $entries[1], $entries[2]];
        self::assertSame('Printed', $print->getActionLabel());
        self::assertSame('Document record', $print->getSubjectType());
        self::assertSame($record->getId(), $print->getSubjectId());

        self::assertSame('Status changed', $edit->getActionLabel());
        self::assertSame('Document record', $edit->getSubjectType());
        self::assertSame($record->getId(), $edit->getSubjectId());
        self::assertSame('Student Government', $edit->getOfficeName());
        self::assertSame('SDS', $edit->getDirectorate());
        self::assertSame('Unit Head, Student Government', $edit->getActorRole());
        self::assertSame(['Pending', 'Released'], array_map(static fn ($v) => explode(' ', (string) $v)[0], $edit->getChanges()['Status']));
        self::assertArrayHasKey('Date released', $edit->getChanges());

        self::assertSame('Created', $add->getActionLabel());
        self::assertStringContainsString('Added document record “Letter from the Supreme Student Council”', $add->getDescription());
        self::assertSame($record->getId(), $add->getSubjectId());

        // The unit head's single Activity logs list shows it.
        $crawler = $this->client->request('GET', '/staff/activity');
        self::assertResponseIsSuccessful();
        $table = $crawler->filter('main table')->text();
        foreach (['Letter from the Supreme Student Council', 'Status changed', 'Printed', 'Created'] as $expected) {
            self::assertStringContainsString($expected, $table);
        }
    }

    public function testOnlyActionsAreLoggedNotPageViews(): void
    {
        $head = $this->user('studentgovernment@norsu.edu.ph');
        $this->client->loginUser($head);
        $count = fn (): int => (int) $this->manager->getConnection()->fetchOne('SELECT COUNT(*) FROM office_activity');
        $before = $count();
        foreach (['/staff', '/staff/documents', '/staff/activity', '/staff/appointments'] as $page) {
            $this->client->request('GET', $page);
        }
        self::assertSame($before, $count(), 'Opening pages is not logged.');

        // A view kept from before is hidden; an action is shown.
        $this->manager->getConnection()->insert('office_activity', ['account_id' => $head->getId(), 'profile_key' => 'account', 'actor_name' => 'Roche Cabanlit', 'method' => 'GET', 'path' => '/staff/documents', 'route' => 'staff_documents', 'status_code' => 200, 'occurred_at' => '2026-11-30 01:00:00']);
        $this->addRecord('Request for venue');
        self::assertSame($before + 2, $count());
        $crawler = $this->client->request('GET', '/staff/activity');
        $table = $crawler->filter('table')->text();
        self::assertStringNotContainsString('Viewed', $table);
        self::assertStringContainsString('Added document record “Request for venue”', $table);

        // The office Activity log looks the same as the VPSAS one.
        self::assertSelectorTextSame('.page-header h1', 'Activity logs');
        self::assertSame(['User', 'Action', 'Description', 'Date & Time'], $crawler->filter('table thead th')->each(static fn ($th) => $th->text()));
        $this->client->loginUser($this->user('vpsas@norsu.edu.ph'));
        $vpsas = $this->client->request('GET', '/vpsas/profile/activity');
        self::assertSame($crawler->filter('table thead th')->each(static fn ($th) => $th->text()), $vpsas->filter('table thead th')->each(static fn ($th) => $th->text()));
        self::assertSame($crawler->filter('.page-description')->text(), $vpsas->filter('.page-description')->text());
        $this->client->loginUser($head);

        $this->client->request('GET', '/logout');
        self::assertSame(1, (int) $this->manager->getConnection()->fetchOne("SELECT COUNT(*) FROM office_activity WHERE route = 'app_logout'"), 'Signing out is an action.');
    }

    public function testActivityLogsIsOneUncategorizedList(): void
    {
        $this->client->loginUser($this->user('studentgovernment@norsu.edu.ph'));
        $crawler = $this->client->request('GET', '/staff/activity');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.page-header h1', 'Activity logs');
        self::assertSelectorNotExists('.account-categories');
        self::assertStringNotContainsString('My activity', $crawler->filter('body')->text());
        self::assertSelectorTextContains('a[href="/staff/activity"]', 'Activity logs');

        $this->client->loginUser($this->user('vpsas@norsu.edu.ph'));
        $crawler = $this->client->request('GET', '/vpsas/profile/activity');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.page-header h1', 'Activity logs');
        self::assertSelectorNotExists('.account-categories');
        self::assertStringNotContainsString('My activity', $crawler->filter('body')->text());
    }

    public function testOfficeActivityFollowsUnitsAndDirectorates(): void
    {
        $this->client->loginUser($this->user('studentgovernment@norsu.edu.ph'));
        $this->addRecord('Confidential council resolution');

        // Another unit's head (SWS) does not see it.
        $this->client->loginUser($this->user('care@norsu.edu.ph'));
        $crawler = $this->client->request('GET', '/staff/activity');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Confidential council resolution', $crawler->filter('main')->text());

        // The SDS Director oversees Student Government; the SWS Director does not.
        $this->client->loginUser($this->user('sds@norsu.edu.ph'));
        $crawler = $this->client->request('GET', '/staff/activity');
        self::assertStringContainsString('Confidential council resolution', $crawler->filter('main')->text());

        $this->client->loginUser($this->user('sws@norsu.edu.ph'));
        $crawler = $this->client->request('GET', '/staff/activity');
        self::assertStringNotContainsString('Confidential council resolution', $crawler->filter('main')->text());
    }

    public function testAdministratorsSeeSystemActivityAndOnlyTheVpsasOfficesDocuments(): void
    {
        $this->client->loginUser($this->user('studentgovernment@norsu.edu.ph'));
        $this->addRecord('Student Government budget');
        $vpsas = $this->unit('VPSAS');
        $this->manager->getConnection()->insert('office_activity', [
            'account_id' => $this->user('vpsas@norsu.edu.ph')->getId(), 'profile_key' => 'dianne', 'actor_name' => 'Dianne Futalan', 'method' => 'POST',
            'path' => '/staff/document-records/new', 'route' => 'office_document_new', 'status_code' => 200, 'occurred_at' => '2026-12-01 01:00:00',
            'category' => 'document', 'unit_id' => $vpsas->getId(), 'office_name' => $vpsas->getName(), 'directorate' => 'VPSAS', 'actor_role' => 'Secretary',
            'subject_type' => 'Document record', 'subject_id' => 99, 'summary' => 'Added document record “Memo to all directors”',
        ]);

        // A refused page is logged as a security event, but non-administrators never see security events.
        $this->client->request('GET', '/admin/users');
        self::assertResponseStatusCodeSame(403);
        $denied = $this->manager->getRepository(AccountAuditLog::class)->findOneBy(['action' => AccountAuditLog::ACCESS_DENIED]);
        self::assertNotNull($denied);
        self::assertSame('Unit Head, Student Government', $denied->getActorRole());
        self::assertSame('Student Government', $denied->getActorOffice());
        $crawler = $this->client->request('GET', '/staff/activity');
        self::assertStringNotContainsString('Access denied', $crawler->filter('main table')->text());

        // There is one Activity log module: no separate system activity page.
        $this->client->loginUser($this->user('vpsas@norsu.edu.ph'));
        $this->client->request('GET', '/admin/activity');
        self::assertResponseStatusCodeSame(404);
        $crawler = $this->client->request('GET', '/vpsas/profile/activity');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/admin/activity"]');
        $text = $crawler->filter('main table')->text();
        self::assertStringContainsString('Memo to all directors', $text);
        self::assertStringContainsString('Access denied', $text);
        self::assertStringNotContainsString('Student Government budget', $text, 'Another office’s documents are not shown to administrators.');
    }

    public function testAnAdministratorOutsideTheVpsasOfficeSeesSystemEventsButOnlyTheirOwnOfficesDocuments(): void
    {
        $this->signIn('care@norsu.edu.ph', 'wrong-password');
        $this->client->loginUser($this->user('studentgovernment@norsu.edu.ph'));
        $this->addRecord('Council minutes');
        $vpsas = $this->unit('VPSAS');
        $this->manager->getConnection()->insert('office_activity', [
            'account_id' => $this->user('vpsas@norsu.edu.ph')->getId(), 'profile_key' => 'dianne', 'actor_name' => 'Dianne Futalan', 'method' => 'POST',
            'path' => '/staff/document-records/new', 'route' => 'office_document_new', 'status_code' => 200, 'occurred_at' => '2026-12-01 01:00:00',
            'category' => 'document', 'unit_id' => $vpsas->getId(), 'summary' => 'Added document record “Memo to all directors”',
        ]);
        $head = $this->user('studentgovernment@norsu.edu.ph');
        $head->setRoles([...$head->getRoles(), 'ROLE_ADMIN']);
        $this->manager->flush();
        $this->client->loginUser($head);
        $crawler = $this->client->request('GET', '/staff/activity');
        $text = $crawler->filter('main table')->text();
        self::assertStringContainsString('Council minutes', $text);
        self::assertStringNotContainsString('Memo to all directors', $text);
        self::assertStringContainsString('Wrong password', $text);
    }

    public function testSecurityEventsAreRecordedForEveryAccount(): void
    {
        // Failed sign-in for an existing account, for an unknown email, then a sign-in and sign-out.
        $this->signIn('care@norsu.edu.ph', 'wrong-password');
        $this->signIn('nobody.here@norsu.edu.ph', 'whatever-password');
        $this->signIn('care@norsu.edu.ph', SampleSasAccounts::PASSWORD);
        $this->client->request('GET', '/logout');

        $logs = $this->manager->getRepository(AccountAuditLog::class);
        $care = $this->user('care@norsu.edu.ph');
        $failed = $logs->findBy(['action' => AccountAuditLog::LOGIN_FAILED], ['id' => 'ASC']);
        self::assertCount(2, $failed);
        self::assertSame($care->getId(), $failed[0]->getTargetId());
        self::assertSame('Wrong password.', $failed[0]->getSummary());
        self::assertNull($failed[1]->getTargetId());
        self::assertStringContainsString('nobody.here@norsu.edu.ph', $failed[1]->getTargetLabel());
        self::assertNotNull($logs->findOneBy(['action' => AccountAuditLog::LOGIN, 'targetId' => $care->getId()]));
        $logout = $logs->findOneBy(['action' => AccountAuditLog::LOGOUT, 'targetId' => $care->getId()]);
        self::assertNotNull($logout);
        self::assertSame('Security', $logout->getCategory());
        self::assertSame('CARE — Counselling, Assessment, Resources & Enhancement', $logout->getActorOffice());

        // An open session ended because the account was deactivated.
        $this->signIn('sportsdevelopment@norsu.edu.ph', SampleSasAccounts::PASSWORD);
        $sport = $this->user('sportsdevelopment@norsu.edu.ph');
        $sport->setAccountStatus(\App\Enum\AccountStatus::Inactive);
        $this->manager->flush();
        $this->client->request('GET', '/staff');
        self::assertNotNull($logs->findOneBy(['action' => AccountAuditLog::SESSION_REVOKED, 'targetId' => $sport->getId()]));

        // Account management entries carry the administrator's role and office.
        $this->client->loginUser($this->user('vpsas@norsu.edu.ph'));
        $crawler = $this->client->request('GET', '/admin/users/'.$care->getId());
        $token = $crawler->filter('form[action$="/reset-password"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/users/'.$care->getId().'/reset-password', ['_token' => $token]);
        $reset = $logs->findOneBy(['action' => AccountAuditLog::PASSWORD_RESET]);
        self::assertSame('Vice President', $reset->getActorRole());
        self::assertSame('Office of the VPSAS', $reset->getActorOffice());
        $crawler = $this->client->request('GET', '/vpsas/profile/activity');
        self::assertStringContainsString('Password reset', $crawler->filter('main table')->text());
    }

    private function addRecord(string $particular): OfficeDocumentRecord
    {
        $crawler = $this->client->request('GET', '/staff/documents', server: ['HTTP_ACCEPT' => 'text/html']);
        $form = $crawler->filter('form[name="office_record_new"]')->form([
            'office_record_new[campus]' => $this->manager->getRepository(Campus::class)->findOneBy(['code' => 'MAIN'])->getId(),
            'office_record_new[particular]' => $particular,
            'office_record_new[amount]' => '100.00',
            'office_record_new[receivedAt]' => '2026-10-20',
            'office_record_new[status]' => $this->statusId('pending'),
        ]);
        $this->client->submit($form, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return $this->manager->getRepository(OfficeDocumentRecord::class)->findOneBy(['particular' => $particular]);
    }

    /** @return list<OfficeActivity> newest first */
    private function documentEntries(): array
    {
        $this->manager->clear();

        return array_values(array_filter(
            $this->manager->getRepository(OfficeActivity::class)->findBy([], ['id' => 'DESC']),
            static fn (OfficeActivity $a) => 'document' === $a->getCategory() && ('GET' !== $a->getMethod() || \in_array($a->getRoute(), OfficeActivity::OUTPUT_ROUTES, true)) && $a->getStatusCode() < 400,
        ));
    }

    private function signIn(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $values = $crawler->selectButton('Log in')->form()->getPhpValues();
        $this->client->request('POST', '/login', array_replace($values, ['_username' => $email, '_password' => $password, '_browser_session' => self::TAB_KEY]));
        $this->client->setServerParameter('HTTP_X_BROWSER_SESSION', self::TAB_KEY);
    }

    private function statusId(string $code): int
    {
        return $this->manager->getRepository(OfficeDocumentStatus::class)->findOneBy(['code' => $code])->getId();
    }

    private function unit(string $code): SasUnit
    {
        return $this->manager->getRepository(SasUnit::class)->findOneBy(['code' => $code]);
    }

    private function user(string $email): User
    {
        return $this->manager->getRepository(User::class)->findOneBy(['email' => $email]);
    }
}
