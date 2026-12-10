<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\Entity\Campus;
use App\Entity\CareCase;
use App\Entity\CareFollowUp;
use App\Entity\Concern;
use App\Entity\SasUnit;
use App\Entity\ServiceRequest;
use App\Entity\StatusHistory;
use App\Entity\User;
use App\Enum\CareCaseStatus;
use App\Enum\OfficeProfile;
use App\Enum\RequestStatus;
use App\DataFixtures\SampleSasAccounts;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class RetiredWorkspacePagesTest extends WebTestCase
{
    private array $environment = [];
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $student;
    private ServiceRequest $service;
    private Concern $concern;
    private CareCase $care;
    private CareFollowUp $followUp;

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
        self::getContainer()->get(AppFixtures::class)->load($this->manager);
        $this->student = $this->person('retirement-student@example.test', ['ROLE_STUDENT']);
        $campus = $this->student->getCampus();
        $unit = $this->manager->getRepository(SasUnit::class)->findOneBy(['code' => 'CARE']);
        $this->service = (new ServiceRequest())->setReferenceCode('SVC-PRESERVED')->setStudent($this->student)
            ->setCampus($campus)->setUnit($unit)->setSubject('Preserved service')->setDescription('Original service details');
        $this->concern = (new Concern())->setReferenceCode('CON-PRESERVED')->setStudent($this->student)
            ->setCampus($campus)->setAssignedUnit($unit)->setSubject('Preserved concern')->setDescription('Original concern details');
        $this->care = (new CareCase())->setReferenceCode('CARE-PRESERVED')->setStudent($this->student)
            ->setCampus($campus)->setCounselor($this->account('care@norsu.edu.ph'))->setSourceConcern($this->concern)
            ->setReason('Original reason')->setStudentVisibleSummary('Original summary')->setClinicalNotes('Private original notes');
        $this->followUp = (new CareFollowUp())->setDueAt(new \DateTimeImmutable('+7 days'))->setNotes('Original follow-up');
        $this->care->addFollowUp($this->followUp);
        foreach ([$this->service, $this->concern, $this->care] as $record) {
            $this->manager->persist($record);
        }
        $this->manager->flush();
        foreach ([$this->service, $this->concern, $this->care] as $record) {
            $this->manager->persist(new StatusHistory($record::class, $record->getId(), null, $record->getStatus()->value, $this->student, 'Original history'));
        }
        $this->manager->flush();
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

    public function testEveryAccountHasTheRetiredFeaturesRemovedFromItsSidebarAndDashboard(): void
    {
        $accounts = [$this->student];
        foreach (SampleSasAccounts::ACCOUNTS as [$email]) {
            $accounts[] = $this->account($email);
        }
        foreach (['tn', 'sidlakom', 'handurawan'] as $publication) {
            $accounts[] = $this->person($publication.'@norsu.edu.ph', ['ROLE_PUBLICATION']);
        }
        $accounts[] = $this->person('registered@example.test', []);
        $accounts[] = $this->person('staff@example.test', ['ROLE_STAFF']);
        $this->manager->flush();

        foreach ($accounts as $account) {
            $this->client->loginUser($account);
            $this->client->request('GET', '/marketplace');
            self::assertResponseIsSuccessful($account->getEmail());
            self::assertSelectorExists('.side-nav a.marketplace-link.is-active[aria-current="page"][href="/marketplace"]');
            self::assertSelectorTextSame('.side-nav a.marketplace-link', 'Enterprise Marketplace');
            $this->assertNoRetiredLinks();
            if ($account->isStudent() || $account->isStaff() || in_array('ROLE_PUBLICATION', $account->getRoles(), true)) {
                $this->client->request('GET', '/');
                self::assertResponseRedirects();
                $this->client->followRedirect();
                self::assertResponseIsSuccessful($account->getEmail());
                $this->assertNoRetiredLinks();
                $metrics = $this->client->getCrawler()->filter('.metric-grid');
                self::assertStringNotContainsString('Service requests', $metrics->count() ? $metrics->text() : '');
                self::assertStringNotContainsString('Concerns', $metrics->count() ? $metrics->text() : '');
                self::assertSelectorTextNotContains('main', 'SVC-PRESERVED');
                self::assertSelectorTextNotContains('main', 'CON-PRESERVED');
                self::assertSelectorTextNotContains('main', 'CARE-PRESERVED');
            }
        }
    }

    public function testAllThreeVicePresidentProfilesKeepTheirSidebarsAndDashboardsWorking(): void
    {
        $this->client->loginUser($this->account('vpsas@norsu.edu.ph'));
        foreach (OfficeProfile::cases() as $profile) {
            $this->client->request('GET', '/vpsas/profile');
            self::assertResponseIsSuccessful();
            // Other profiles are switched from the profile page; the profile already in use has no button.
            if ($this->client->getCrawler()->selectButton($profile->displayName())->count() > 0) {
                $this->client->submitForm($profile->displayName());
                self::assertResponseRedirects('/vpsas/profile', 303);
                $this->client->followRedirect();
                self::assertResponseIsSuccessful();
            }
            self::assertSelectorTextContains('h1', $profile->displayName());
            $this->assertNoRetiredLinks();
            $this->client->request('GET', '/vpsas');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextNotContains('.metric-grid', 'Service requests');
            self::assertSelectorTextNotContains('.metric-grid', 'Concerns');
            self::assertSelectorTextNotContains('.metric-grid', 'CARE');
            $this->assertNoRetiredLinks();
        }
    }

    public function testStudentBookmarksAndOldCreateFormsReturnToTheWorkspaceWithoutWriting(): void
    {
        $this->client->loginUser($this->student);
        $before = $this->retiredRecords();
        foreach (['services', 'concerns', 'care'] as $section) {
            foreach (['', '/new', '/1'] as $suffix) {
                $this->client->request('GET', '/portal/'.$section.$suffix);
                self::assertResponseRedirects('/', 303);
            }
            $this->client->request('POST', '/portal/'.$section.'/new', [
                'service_request' => ['subject' => 'Should not exist', 'description' => 'Disabled submission', 'unit' => $this->service->getUnit()->getId()],
                'concern' => ['subject' => 'Should not exist', 'description' => 'Disabled submission'],
                'care_request' => ['reason' => 'Should not exist'],
            ]);
            self::assertResponseRedirects('/', 303);
        }
        $this->client->followRedirect();
        self::assertResponseRedirects('/portal');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertNoRetiredLinks();
        self::assertSame($before, $this->retiredRecords());
    }

    public function testOldStaffStatusAndReferralFormsCannotChangePreservedRecords(): void
    {
        $this->client->loginUser($this->account('vpsas@norsu.edu.ph'));
        $before = $this->retiredRecords();
        foreach (['/staff/services', '/staff/concerns', '/staff/services/'.$this->service->getId(), '/staff/concerns/'.$this->concern->getId()] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/', 303);
        }
        foreach ([
            '/staff/services/'.$this->service->getId().'/status',
            '/staff/concerns/'.$this->concern->getId().'/status',
            '/staff/concerns/'.$this->concern->getId(),
        ] as $path) {
            $this->client->request('POST', $path, [
                'status' => 'resolved', 'note' => 'Unexpected status change',
                'referral' => ['referredToUnit' => $this->service->getUnit()->getId(), 'resolutionNotes' => 'Unexpected referral', 'referToCare' => '1'],
            ]);
            self::assertResponseRedirects('/', 303);
        }
        self::assertSame($before, $this->retiredRecords());
        $this->service = $this->manager->find(ServiceRequest::class, $this->service->getId());
        $this->concern = $this->manager->find(Concern::class, $this->concern->getId());
        self::assertSame(RequestStatus::Submitted, $this->service->getStatus());
        self::assertSame(RequestStatus::Submitted, $this->concern->getStatus());
        self::assertNull($this->concern->getReferredToUnit());
        self::assertNull($this->concern->getResolutionNotes());
    }

    public function testOldCareCaseFormsCannotChangeNotesStatusesOrFollowups(): void
    {
        $this->client->loginUser($this->account('care@norsu.edu.ph'));
        $before = $this->retiredRecords();
        foreach (['/care', '/care/cases', '/care/cases/'.$this->care->getId()] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/', 303);
        }
        foreach ([
            '/care/cases/'.$this->care->getId(),
            '/care/cases/'.$this->care->getId().'/status',
            '/care/follow-ups/'.$this->followUp->getId().'/complete',
        ] as $path) {
            $this->client->request('POST', $path, [
                'status' => 'closed', 'clinicalNotes' => 'Overwritten private notes', 'studentVisibleSummary' => 'Overwritten summary',
                'care_follow_up' => ['dueAt' => '2030-12-01T12:00', 'notes' => 'Unexpected follow-up'],
            ]);
            self::assertResponseRedirects('/', 303);
        }
        self::assertSame($before, $this->retiredRecords());
        $this->care = $this->manager->find(CareCase::class, $this->care->getId());
        $this->followUp = $this->manager->find(CareFollowUp::class, $this->followUp->getId());
        self::assertSame(CareCaseStatus::Requested, $this->care->getStatus());
        self::assertSame('Private original notes', $this->care->getClinicalNotes());
        self::assertNull($this->followUp->getCompletedAt());
    }

    public function testRetiredEndpointsHandleOtherMethodsAndPreserveAuthenticationAndRoleBoundaries(): void
    {
        $this->client->request('GET', '/portal/services');
        self::assertResponseRedirects('/login');
        $this->client->request('POST', '/staff/concerns/1/status');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/care');
        self::assertResponseRedirects('/login');
        $this->client->loginUser($this->student);
        foreach (['PUT', 'PATCH', 'DELETE', 'HEAD'] as $method) {
            $this->client->request($method, '/portal/services/1');
            self::assertResponseRedirects('/', 303);
        }
        foreach (['/staff/concerns', '/care'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->loginUser($this->account('care@norsu.edu.ph'));
        $this->client->request('DELETE', '/care/cases/'.$this->care->getId());
        self::assertResponseRedirects('/', 303);
        $this->client->request('PATCH', '/staff/concerns/'.$this->concern->getId().'/status');
        self::assertResponseRedirects('/', 303);
        $this->client->loginUser($this->person('tn@norsu.edu.ph', ['ROLE_PUBLICATION']));
        foreach (['/portal/services', '/staff/services', '/care'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testGuidanceUsesTheStaffDashboardAndRetainsTheOtherWorkspacePages(): void
    {
        $this->client->loginUser($this->account('care@norsu.edu.ph'));
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/staff');
        foreach (['/staff', '/staff/appointments', '/staff/appointments/calendar', '/staff/documents', '/staff/announcements', '/documentation', '/messages', '/marketplace'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            self::assertSelectorExists('body.staff');
            self::assertSelectorExists('.side-nav a[href="/staff/appointments"]');
            self::assertSelectorExists('.side-nav a[href="/staff/documents"]');
            $this->assertNoRetiredLinks();
        }
    }

    public function testStudentsRetainAppointmentsDocumentsAnnouncementsAndTheCareOffice(): void
    {
        $this->client->loginUser($this->student);
        foreach (['/portal', '/portal/appointments', '/portal/appointments/officials', '/portal/documents', '/portal/documents/new', '/portal/announcements', '/documentation', '/messages', '/marketplace'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            $headings = $this->client->getCrawler()->filter('.side-nav-heading')->each(static fn ($heading): string => $heading->text());
            self::assertNotContains('Student services', $headings);
            self::assertNotContains('Updates', $headings);
            $this->assertNoRetiredLinks();
        }
        $this->client->request('GET', '/portal/appointments/officials');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/portal/appointments/new?unit=CARE"]');
        $this->client->request('GET', '/portal/appointments/new?unit=CARE');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="appointment"]');
        $this->client->request('GET', '/portal/documents/new');
        self::assertResponseIsSuccessful();
        $careId = $this->service->getUnit()->getId();
        self::assertSelectorExists('select[name="document_request[unit]"] option[value="'.$careId.'"]');
        self::assertTrue($this->service->getUnit()->handlesAppointments());
        self::assertTrue($this->service->getUnit()->handlesCare());
        $this->client->request('POST', '/portal/feedback/service/'.$this->service->getId(), ['feedback' => ['rating' => 5, 'comment' => 'Disabled service survey']]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->manager->getConnection()->fetchOne('SELECT COUNT(*) FROM feedback'));
    }

    public function testRetiredNamedRoutesAreRemovedAndOtherFeatureRoutesRemain(): void
    {
        $routes = self::getContainer()->get('router')->getRouteCollection();
        foreach ($routes as $name => $route) {
            self::assertDoesNotMatchRegularExpression('/^(?:portal_service|portal_concern|portal_care|staff_service|staff_concern|care_)/', $name);
        }
        foreach (['retired_portal_pages', 'retired_staff_pages', 'retired_care_pages', 'portal_appointments', 'portal_documents', 'staff_appointments', 'staff_documents', 'marketplace_index', 'vpsas_chat_thread', 'staff_announcements', 'portal_feedback_submit'] as $name) {
            self::assertNotNull($routes->get($name), $name);
        }
    }

    private function assertNoRetiredLinks(): void
    {
        self::assertSelectorCount(1, '.side-nav .side-nav-heading');
        self::assertSelectorTextSame('.side-nav .side-nav-heading.sidebar-community-heading', 'Community');
        // Only the Documents dropdown (Monitoring / Tracking) may exist; the retired grouped sections must not.
        self::assertLessThanOrEqual(1, $this->client->getCrawler()->filter('.side-nav .side-nav-group')->count());
        self::assertSelectorNotExists('.side-nav .side-nav-group a:not([href="/staff/documents"]):not([href="/staff/document-tracking"])');
        self::assertSelectorExists('.side-nav .sidebar-community-heading + a.side-nav-link.marketplace-link[href="/marketplace"] svg.nav-icon');
        self::assertSelectorNotExists('a[href^="/portal/services"], a[href^="/portal/concerns"], a[href^="/portal/care"], a[href^="/staff/services"], a[href^="/staff/concerns"], a[href="/care"], a[href^="/care/"]');
        foreach (['Service requests', 'Concerns & complaints', 'CARE & counselling', 'CARE desk', 'CARE counseling', 'CARE counselling'] as $label) {
            self::assertSelectorTextNotContains('.side-nav', $label);
        }
    }

    private function retiredRecords(): array
    {
        $snapshot = [];
        foreach (['service_request', 'concern', 'care_case', 'care_follow_up', 'status_history', 'feedback', 'notification'] as $table) {
            $snapshot[$table] = $this->manager->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        }

        return $snapshot;
    }

    private function account(string $email): User
    {
        return $this->manager->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    private function person(string $email, array $roles): User
    {
        $user = (new User())->setEmail($email)->setFirstName('Retirement')->setLastName('Tester')->setPassword('unused')
            ->setRoles($roles)->setCampus($this->manager->getRepository(Campus::class)->findOneBy(['code' => 'MAIN']));
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }
}


