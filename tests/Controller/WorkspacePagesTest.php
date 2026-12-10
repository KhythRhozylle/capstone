<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\Entity\Appointment;
use App\Entity\Campus;
use App\Entity\SasUnit;
use App\Entity\User;
use App\Enum\AppointmentStatus;
use App\Repository\AppointmentRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Read-only HTTP coverage of the workspace pages. Each test runs against its own in-memory database holding the
 * standard fixtures plus the two demo accounts below, so it does not depend on a shared MySQL test database.
 */
class WorkspacePagesTest extends WebTestCase
{
    private ?string $databaseUrl = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->databaseUrl = $_ENV['DATABASE_URL'] ?? null;
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (null === $this->databaseUrl) {
            unset($_ENV['DATABASE_URL'], $_SERVER['DATABASE_URL']);
        } else {
            $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = $this->databaseUrl;
        }
    }

    private function bootClient(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($manager))->createSchema($manager->getMetadataFactory()->getAllMetadata());
        static::getContainer()->get(AppFixtures::class)->load($manager);
        $campus = $manager->getRepository(Campus::class)->findOneBy(['code' => 'MAIN']);
        $manager->persist((new User())->setEmail('osas@norsu.edu.ph')->setFirstName('Osas')->setLastName('Staff')->setRoles(['ROLE_STAFF'])->setPassword('unused')->setCampus($campus)->setStaffUnit($manager->getRepository(SasUnit::class)->findOneBy(['code' => 'OSAS'])));
        $manager->persist((new User())->setEmail('student@norsu.edu.ph')->setFirstName('Demo')->setLastName('Student')->setRoles(['ROLE_STUDENT'])->setPassword('unused')->setCampus($campus));
        $manager->flush();

        return $client;
    }

    #[DataProvider('sidebarPages')]
    public function testSidebarPagesRenderTheirSharedWorkspace(string $email, string $path, ?string $expectedElement): void
    {
        $client = $this->authenticatedClient($email);
        $crawler = $client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.app-shell[data-controller~="app-shell"]');
        self::assertSelectorExists('.topbar');
        self::assertSelectorExists('.sidebar .side-nav');
        self::assertCount(1, $crawler->filter('main.content h1'));
        self::assertNotSame('', trim($crawler->filter('main.content h1')->text()));
        self::assertCount(1, $crawler->filter('.side-nav a[aria-current="page"]'));
        self::assertSame($path, $crawler->filter('.side-nav a[aria-current="page"]')->attr('href'));
        foreach (['/portal/services', '/portal/concerns', '/portal/care', '/staff/services', '/staff/concerns', '/care'] as $retiredPath) {
            self::assertSelectorNotExists('.side-nav a[href="'.$retiredPath.'"]');
        }

        if (null !== $expectedElement) {
            self::assertSelectorExists('main.content '.$expectedElement);
        }
    }

    public static function sidebarPages(): iterable
    {
        yield 'staff dashboard' => ['osas@norsu.edu.ph', '/staff', '.metric-card'];
        yield 'staff appointments' => ['osas@norsu.edu.ph', '/staff/appointments', 'table.people-table'];
        yield 'staff calendar' => ['osas@norsu.edu.ph', '/staff/appointments/calendar', 'a[href="/staff/appointments"]'];
        yield 'staff documents' => ['osas@norsu.edu.ph', '/staff/documents', 'table.data-table'];
        yield 'staff announcements' => ['sds@norsu.edu.ph', '/staff/announcements', 'a[href="/staff/announcements/new"]'];
        yield 'student dashboard' => ['student@norsu.edu.ph', '/portal', '.metric-card'];
        yield 'student appointments' => ['student@norsu.edu.ph', '/portal/appointments', 'table.people-table'];
        yield 'student documents' => ['student@norsu.edu.ph', '/portal/documents', 'table.data-table'];
        yield 'student announcements' => ['student@norsu.edu.ph', '/portal/announcements', null];
        yield 'guidance dashboard' => ['care@norsu.edu.ph', '/staff', '.metric-card'];
        yield 'guidance documents' => ['care@norsu.edu.ph', '/staff/documents', 'table.data-table'];
        yield 'VPSAS dashboard' => ['vpsas@norsu.edu.ph', '/vpsas', 'table.data-table'];
    }

    public function testStaffCanNavigateToEverySidebarDestination(): void
    {
        $client = $this->authenticatedClient('osas@norsu.edu.ph');
        $crawler = $client->request('GET', '/staff');
        $paths = $crawler->filter('.side-nav a')->each(static fn ($link): string => $link->attr('href'));

        self::assertSame([
            '/staff',
            '/staff/appointments',
            '/staff/appointments/calendar',
            '/staff/documents',
            '/staff/document-tracking',
            '/staff/office-hours',
            '/staff/announcements',
            '/documentation',
            '/marketplace',
        ], $paths);

        foreach ($paths as $path) {
            $client->click($crawler->filter('.side-nav a[href="'.$path.'"]')->link());
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.side-nav a[href="'.$path.'"][aria-current="page"]');
            $crawler = $client->getCrawler();
        }
    }

    public function testDashboardCountsAllAppointmentsWhileShowingOnlyRecentRows(): void
    {
        $client = $this->authenticatedClient('osas@norsu.edu.ph');
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'osas@norsu.edu.ph']);
        $appointments = [];
        $idProperty = new \ReflectionProperty(Appointment::class, 'id');
        for ($i = 1; $i <= 12; ++$i) {
            $appointment = (new Appointment())
                ->setStudent($user)
                ->setCampus($user->getCampus())
                ->setUnit($user->getStaffUnit())
                ->setStatus(AppointmentStatus::Approved)
                ->setReferenceCode('APT-TEST-'.$i);
            $idProperty->setValue($appointment, $i);
            $appointments[] = $appointment;
        }
        $repository = $this->createMock(AppointmentRepository::class);
        $repository->expects(self::once())->method('findForStaff')->willReturn($appointments);
        static::getContainer()->set(AppointmentRepository::class, $repository);

        $crawler = $client->request('GET', '/staff');

        self::assertResponseIsSuccessful();
        self::assertSame('12', $crawler->filter('.metric-card[href="/staff/appointments"] .metric-value')->text());
        self::assertCount(5, $crawler->filter('.dashboard-bottom table.data-table tbody tr'));
        self::assertSelectorTextContains('.metric-card[href="/staff/appointments"] .metric-caption', '12 open');
    }

    #[DataProvider('requestForms')]
    public function testRequestFormsRetainTheirControlsAndActiveSidebar(string $email, string $path, string $section, string $fieldName): void
    {
        $client = $this->authenticatedClient($email);
        $client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.side-nav a[href="'.$section.'"][aria-current="page"]');
        self::assertSelectorExists('main.content form[method="post"] [name="'.$fieldName.'"]');
        self::assertSelectorExists('main.content form[method="post"] input[type="hidden"]');
        self::assertSelectorExists('main.content form[method="post"] button[type="submit"]');
    }

    public static function requestForms(): iterable
    {
        yield 'book appointment' => ['student@norsu.edu.ph', '/portal/appointments/new', '/portal/appointments', 'appointment[purpose]'];
        yield 'request document' => ['student@norsu.edu.ph', '/portal/documents/new', '/portal/documents', 'document_request[purpose]'];
        yield 'publish announcement' => ['sds@norsu.edu.ph', '/staff/announcements/new', '/staff/announcements', 'announcement[title]'];
    }

    #[DataProvider('protectedWorkspaces')]
    public function testAnonymousVisitorsMustSignIn(string $path): void
    {
        $client = $this->bootClient();
        $client->request('GET', $path);

        self::assertResponseRedirects('http://localhost/login');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/login"] input[name="_password"]');
    }

    public static function protectedWorkspaces(): iterable
    {
        yield 'staff' => ['/staff'];
        yield 'student' => ['/portal'];
        yield 'guidance' => ['/care'];
        yield 'executive' => ['/vpsas'];
    }

    #[DataProvider('dashboardGreetings')]
    public function testDashboardGreetsTheLoggedInUser(string $email, string $path): void
    {
        $client = $this->authenticatedClient($email);
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => $email]);

        $crawler = $client->request('GET', $path);

        self::assertResponseIsSuccessful();
        // Everyone is greeted by first name; the shared VPSAS account uses its active office profile's.
        $profiles = static::getContainer()->get(\App\Service\OfficeProfileContext::class);
        $first = $profiles->supports($user) ? $profiles->current($user)->firstName() : $user->getFirstName();
        self::assertNotSame('', $first);
        self::assertSame('Welcome back, '.$first.'!', trim(str_replace('👋', '', $crawler->filter('main.content h1')->text())));
        self::assertStringNotContainsString('Admin', $crawler->filter('main.content h1')->text());
    }

    public function testVpsasStaffWorkspaceLeadsBackToTheExecutiveDashboard(): void
    {
        $client = $this->authenticatedClient('vpsas@norsu.edu.ph');
        $crawler = $client->request('GET', '/vpsas');
        $client->click($crawler->selectLink('Open staff workspace')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.page-header a[href="/staff/appointments/calendar"]');
        $back = $client->getCrawler()->filter('.page-header a[aria-label="Back to executive dashboard"]');
        self::assertCount(1, $back);
        self::assertSame('', trim($back->text()), 'The back button shows only its icon.');
        $client->click($back->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'VPSAS executive dashboard');
    }

    public function testOtherStaffKeepTheCalendarShortcutOnTheirDashboard(): void
    {
        // Other staff have no executive dashboard, so they keep the calendar shortcut.
        $client = $this->authenticatedClient('osas@norsu.edu.ph');
        $crawler = $client->request('GET', '/staff');
        self::assertCount(0, $crawler->filter('a[aria-label="Back to executive dashboard"]'));
        self::assertSame(1, $crawler->selectLink('View calendar')->count());
    }

    public static function dashboardGreetings(): iterable
    {
        yield 'staff name' => ['osas@norsu.edu.ph', '/staff'];
        yield 'student name' => ['student@norsu.edu.ph', '/portal'];
        yield 'VPSAS office profile' => ['vpsas@norsu.edu.ph', '/staff'];
    }
    public function testStudentDashboardShowsOnlyAppointmentsAndDocuments(): void
    {
        $client = $this->authenticatedClient('student@norsu.edu.ph');
        $crawler = $client->request('GET', '/portal');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('main.content .metric-card'));
        self::assertSelectorNotExists('main.content a[href="/portal/services"]');
        foreach (['Service requests', 'Concerns', 'CARE counseling'] as $retiredFeature) {
            self::assertStringNotContainsString($retiredFeature, $crawler->filter('main.content')->text());
        }
        self::assertSelectorExists('main.content a[href="/marketplace"]');
        self::assertSelectorExists('main.content .metric-card[href="/portal/documents"]');
        self::assertCount(2, $crawler->filter('.chart-category'));
        self::assertSelectorNotExists('.request-mix-panel');
        self::assertSelectorNotExists('.donut-chart');
        self::assertCount(2, $crawler->filter('.dashboard-grid-metrics > .activity-panel + .activity-metrics > .metric-card'));
        self::assertSame(['Appointments', 'Documents'], $crawler->filter('.activity-metrics .metric-label')->each(static fn ($label): string => $label->text()));
        self::assertSame(['/portal/appointments', '/portal/documents'], $crawler->filter('.activity-metrics .metric-card')->each(static fn ($card): string => $card->attr('href')));
    }
    private function authenticatedClient(string $email): KernelBrowser
    {
        $client = $this->bootClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user, 'The test database must contain the demo account '.$email.'.');
        $client->loginUser($user);

        return $client;
    }
}
