<?php

namespace App\Tests\Controller;

use App\Entity\Announcement;
use App\Entity\Campus;
use App\Entity\Notification;
use App\Entity\User;
use App\Enum\AnnouncementScope;
use App\Repository\AnnouncementRepository;
use App\Service\AnnouncementPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class AnnouncementPermissionsTest extends WebTestCase
{
    private array $environment;
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private Campus $main;
    private Campus $otherCampus;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['DATABASE_URL', 'MAILER_DSN'] as $name) {
            $this->environment[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        }
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        $_ENV['MAILER_DSN'] = $_SERVER['MAILER_DSN'] = 'null://null';
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($this->manager))->createSchema($this->manager->getMetadataFactory()->getAllMetadata());
        $this->main = new Campus('MAIN', 'Main Campus');
        $this->otherCampus = new Campus('OTHER', 'Other Campus');
        $this->manager->persist($this->main);
        $this->manager->persist($this->otherCampus);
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

    public static function officePublishers(): iterable
    {
        yield 'SDS director' => ['sds@norsu.edu.ph', ['ROLE_SDS_DIRECTOR', 'ROLE_DIRECTOR']];
        yield 'SWS director' => ['sws@norsu.edu.ph', ['ROLE_SWS_DIRECTOR', 'ROLE_DIRECTOR']];
        yield 'ISPS director' => ['isps@norsu.edu.ph', ['ROLE_ISPS_DIRECTOR', 'ROLE_DIRECTOR']];
        yield 'Cesar vice president' => ['vpsas@norsu.edu.ph', ['ROLE_VPSAS']];
    }

    #[DataProvider('officePublishers')]
    public function testOnlyDesignatedOfficePublishersCanUseAllThreeScopes(string $email, array $roles): void
    {
        $publisher = $this->person($email, $roles);
        $this->client->loginUser($publisher);
        foreach (AnnouncementScope::cases() as $scope) {
            $this->client->request('GET', '/staff/announcements/new');
            self::assertResponseIsSuccessful();
            self::assertSame(['university', 'campus', 'offices'], $this->scopeValues());
            $title = $scope->label().' from '.$email;
            $this->client->submitForm('Publish', [
                'announcement[title]' => $title,
                'announcement[body]' => 'An official update.',
                'announcement[scope]' => $scope->value,
                'announcement[campus]' => (string) $this->main->getId(),
            ]);
            self::assertResponseRedirects('/staff/announcements');
            $announcement = $this->manager->getRepository(Announcement::class)->findOneBy(['title' => $title]);
            self::assertNotNull($announcement);
            self::assertSame($publisher->getId(), $announcement->getPublishedBy()->getId());
            self::assertSame($scope, $announcement->getScope());
            self::assertSame(AnnouncementScope::Campus === $scope ? $this->main->getId() : null, $announcement->getCampus()?->getId());
            $this->client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('.flash-toasts > .flash-toast.flash-success[role="alert"][data-controller="flash-message"]', 'Announcement published.');
            self::assertSelectorExists('.flash-toast[data-action="turbo:before-cache@document->flash-message#dismiss"]');
            self::assertSelectorNotExists('div.flash[role="alert"]');
            $this->assertAnnouncementActions(true);
        }
        $this->client->request('GET', '/staff/announcements/archive');
        self::assertResponseIsSuccessful();
        $this->assertAnnouncementActions(true, true);
    }

    public static function publications(): iterable
    {
        foreach (['tn', 'sidlakom', 'handurawan'] as $publication) {
            yield $publication => [$publication.'@norsu.edu.ph'];
        }
    }

    #[DataProvider('publications')]
    public function testPublicationCanPublishStudentUpdatesButCannotChooseOrForgeOffices(string $email): void
    {
        $publication = $this->person($email, ['ROLE_PUBLICATION']);
        $mainStudent = $this->person('main-student@example.test', ['ROLE_STUDENT'], $this->main);
        $otherStudent = $this->person('other-student@example.test', ['ROLE_STUDENT'], $this->otherCampus);
        $office = $this->person('office@example.test', ['ROLE_STAFF']);
        $this->client->loginUser($publication);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/staff/announcements');
        $this->client->followRedirect();
        self::assertSelectorExists('.side-nav a[href="/staff/announcements"]');
        self::assertSelectorExists('a[href="/staff/announcements/new"]');
        $this->assertAnnouncementActions(true);
        $this->client->request('GET', '/staff/announcements/archive');
        self::assertResponseIsSuccessful();
        $this->assertAnnouncementActions(true, true);
        foreach (['/staff', '/staff/appointments', '/care', '/vpsas'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }

        foreach ([AnnouncementScope::University, AnnouncementScope::Campus] as $scope) {
            $this->client->request('GET', '/staff/announcements/new');
            self::assertResponseIsSuccessful();
            self::assertSame(['university', 'campus'], $this->scopeValues());
            self::assertSelectorNotExists('select[name="announcement[scope]"] option[value="offices"]');
            $title = 'Publication '.$scope->value;
            $this->client->submitForm('Publish', [
                'announcement[title]' => $title,
                'announcement[body]' => 'News from the publication.',
                'announcement[scope]' => $scope->value,
                'announcement[campus]' => (string) $this->main->getId(),
            ]);
            self::assertResponseRedirects('/staff/announcements');
            $announcement = $this->manager->getRepository(Announcement::class)->findOneBy(['title' => $title]);
            self::assertNotNull($announcement);
            self::assertSame($publication->getId(), $announcement->getPublishedBy()->getId());
            $notices = $this->manager->getRepository(Notification::class)->findBy(['title' => $title]);
            $ids = array_map(static fn (Notification $notice): int => $notice->getRecipient()->getId(), $notices);
            sort($ids);
            $expected = [$mainStudent->getId()];
            if (AnnouncementScope::University === $scope) {
                $expected[] = $otherStudent->getId();
            }
            sort($expected);
            self::assertSame($expected, $ids);
            foreach ($notices as $notice) {
                self::assertSame('/portal/announcements', $notice->getLink());
            }
        }

        $this->client->request('GET', '/staff/announcements/new');
        $values = $this->client->getCrawler()->selectButton('Publish')->form()->getPhpValues();
        $values['announcement']['title'] = 'Forged private offices update';
        $values['announcement']['body'] = 'This must never be stored.';
        $values['announcement']['scope'] = 'offices';
        $before = $this->manager->getRepository(Notification::class)->count([]);
        $this->client->request('POST', '/staff/announcements/new', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(2, $this->manager->getRepository(Announcement::class)->count([]));
        self::assertSame($before, $this->manager->getRepository(Notification::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count(['recipient' => $office]));
    }

    public static function deniedPublishers(): iterable
    {
        yield 'ordinary staff' => [['ROLE_STAFF'], 'staff@example.test'];
        yield 'guidance' => [['ROLE_GUIDANCE'], 'guidance@example.test'];
        yield 'unit head' => [['ROLE_UNIT_HEAD', 'ROLE_STAFF'], 'head@example.test'];
        yield 'generic director' => [['ROLE_DIRECTOR'], 'director@example.test'];
        yield 'secretariat' => [['ROLE_VPSAS_SECRETARIAT'], 'secretary@example.test'];
        yield 'student' => [['ROLE_STUDENT'], 'student@example.test'];
        yield 'administrator' => [['ROLE_ADMIN'], 'admin@example.test'];
        yield 'other vice president account' => [['ROLE_VPSAS'], 'other-vpsas@example.test'];
        yield 'publication with stale staff role' => [['ROLE_PUBLICATION', 'ROLE_STAFF'], 'publication-staff@example.test'];
    }

    #[DataProvider('deniedPublishers')]
    public function testOtherAccountsCannotPublishOfficeAnnouncements(array $roles, string $email): void
    {
        $account = $this->person($email, $roles);
        $this->client->loginUser($account);
        if (in_array('ROLE_PUBLICATION', $roles, true)) {
            $this->client->request('GET', '/staff/announcements/new');
            self::assertResponseIsSuccessful();
            self::assertSame(['university', 'campus'], $this->scopeValues());
        } else {
            foreach (['GET', 'POST'] as $method) {
                $this->client->request($method, '/staff/announcements/new', [
                    'announcement' => ['title' => 'Unauthorized', 'body' => 'No access', 'scope' => 'offices'],
                ]);
                self::assertResponseStatusCodeSame(403);
            }
            if ($account->isStaff()) {
                $this->client->request('GET', '/staff/announcements');
                self::assertResponseIsSuccessful();
                self::assertSelectorNotExists('a[href="/staff/announcements/new"]');
            }
        }
        self::assertSame(0, $this->manager->getRepository(Announcement::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
    }

    public static function nonPublishingProfiles(): iterable
    {
        yield 'Dianne' => ['dianne'];
        yield 'Mark' => ['mark'];
    }

    #[DataProvider('nonPublishingProfiles')]
    public function testOtherProfilesCannotPublishEvenUsingPreviouslyOpenedCesarForm(string $profile): void
    {
        $vicePresident = $this->person('vpsas@norsu.edu.ph', ['ROLE_VPSAS']);
        $this->client->loginUser($vicePresident);
        $this->client->request('GET', '/staff/announcements/new');
        self::assertResponseIsSuccessful();
        $staleForm = $this->client->getCrawler()->selectButton('Publish')->form([
            'announcement[title]' => 'Opened by Cesar',
            'announcement[body]' => 'Submitted after switching profiles.',
            'announcement[scope]' => 'offices',
        ]);
        $this->client->request('GET', '/vpsas/profile');
        $button = $this->client->getCrawler()->filter('button[name="office_profile_switch[profile]"][value="'.$profile.'"]');
        $this->client->submit($button->form());
        self::assertResponseStatusCodeSame(303);
        $this->client->request('POST', $staleForm->getUri(), $staleForm->getPhpValues());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/staff/announcements');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/staff/announcements/new"]');
        $this->assertAnnouncementActions(false);
        $this->client->request('GET', '/staff/announcements/archive');
        self::assertResponseIsSuccessful();
        $this->assertAnnouncementActions(false, true);
        $this->client->request('GET', '/staff/announcements/new');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->manager->getRepository(Announcement::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
    }

    public function testOfficesAudienceNotifiesOnlyOfficeAccountsAndKeepsPrivateUpdatesOutOfStudentAndPublicationPages(): void
    {
        $director = $this->person('sds@norsu.edu.ph', ['ROLE_SDS_DIRECTOR', 'ROLE_DIRECTOR']);
        $staff = $this->person('office@example.test', ['ROLE_STAFF']);
        $guidance = $this->person('guidance@example.test', ['ROLE_GUIDANCE']);
        $head = $this->person('head@example.test', ['ROLE_UNIT_HEAD', 'ROLE_STAFF']);
        $student = $this->person('student@example.test', ['ROLE_STUDENT'], $this->main);
        $noCampusStudent = $this->person('no-campus@example.test', ['ROLE_STUDENT']);
        $publication = $this->person('tn@norsu.edu.ph', ['ROLE_PUBLICATION']);
        $mixedPublication = $this->person('pub-staff@example.test', ['ROLE_PUBLICATION', 'ROLE_STAFF']);
        $this->person('student-staff@example.test', ['ROLE_STUDENT', 'ROLE_STAFF']);
        $this->person('admin@example.test', ['ROLE_ADMIN']);
        $this->client->loginUser($director);
        $this->client->request('GET', '/staff/announcements/new');
        $this->client->submitForm('Publish', [
            'announcement[title]' => 'Private current office instructions',
            'announcement[body]' => 'This is confidential to the offices.',
            'announcement[scope]' => 'offices',
            'announcement[campus]' => (string) $this->main->getId(),
        ]);
        self::assertResponseRedirects('/staff/announcements');
        $notices = $this->manager->getRepository(Notification::class)->findAll();
        $recipients = array_map(static fn (Notification $notice): int => $notice->getRecipient()->getId(), $notices);
        sort($recipients);
        $expected = array_map(static fn (User $user): int => $user->getId(), [$director, $staff, $guidance, $head]);
        sort($expected);
        self::assertSame($expected, $recipients);
        foreach ($notices as $notice) {
            self::assertSame('/staff/announcements', $notice->getLink());
        }

        $this->storedAnnouncement($director, 'Private archived office instructions', AnnouncementScope::Offices, '-8 days');
        $this->storedAnnouncement($director, 'Public university update', AnnouncementScope::University);
        $this->storedAnnouncement($director, 'Public archived university update', AnnouncementScope::University, '-8 days');
        $this->client->request('GET', '/staff/announcements');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.announcement-grid', 'Private current office instructions');
        self::assertSelectorTextNotContains('.announcement-grid', 'Private archived office instructions');
        $this->client->request('GET', '/staff/announcements/archive');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.announcement-grid', 'Private archived office instructions');

        foreach ([$student, $noCampusStudent] as $reader) {
            $this->client->loginUser($reader);
            foreach (['/portal', '/portal/announcements', '/notifications'] as $path) {
                $this->client->request('GET', $path);
                self::assertResponseIsSuccessful();
                self::assertStringNotContainsString('Private current office instructions', $this->client->getResponse()->getContent());
                self::assertStringNotContainsString('Private archived office instructions', $this->client->getResponse()->getContent());
            }
        }
        foreach ([$publication, $mixedPublication] as $reader) {
            $this->client->loginUser($reader);
            foreach (['/staff/announcements', '/staff/announcements/archive', '/notifications'] as $path) {
                $this->client->request('GET', $path);
                self::assertResponseIsSuccessful();
                self::assertStringNotContainsString('Private current office instructions', $this->client->getResponse()->getContent());
                self::assertStringNotContainsString('Private archived office instructions', $this->client->getResponse()->getContent());
                if ('/staff/announcements/archive' === $path) {
                    self::assertSelectorTextContains('.announcement-grid', 'Public archived university update');
                }
            }
        }
        $repository = self::getContainer()->get(AnnouncementRepository::class);
        foreach ([$repository->visibleFor(null), $repository->visibleFor($this->main), $repository->forArchiveView(self::getContainer()->get(ClockInterface::class)->now()->modify('-7 days'), true)] as $rows) {
            foreach ($rows as $row) {
                self::assertNotSame(AnnouncementScope::Offices, $row->getScope());
            }
        }
        $this->client->restart();
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Private current office instructions', $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Private archived office instructions', $this->client->getResponse()->getContent());
        self::assertContains('Public university update', array_map(static fn (Announcement $row): string => $row->getTitle(), $repository->latestUniversityWide()));
    }

    public function testCampusAnnouncementsStillUseCampusFilteringAndRequireACampus(): void
    {
        $director = $this->person('sds@norsu.edu.ph', ['ROLE_SDS_DIRECTOR', 'ROLE_DIRECTOR']);
        $mainStudent = $this->person('main@example.test', ['ROLE_STUDENT'], $this->main);
        $otherStudent = $this->person('other@example.test', ['ROLE_STUDENT'], $this->otherCampus);
        $this->storedAnnouncement($director, 'Main campus notice', AnnouncementScope::Campus, 'now', $this->main);
        $this->storedAnnouncement($director, 'Other campus notice', AnnouncementScope::Campus, 'now', $this->otherCampus);
        foreach ([[$mainStudent, 'Main campus notice', 'Other campus notice'], [$otherStudent, 'Other campus notice', 'Main campus notice']] as [$student, $visible, $hidden]) {
            $this->client->loginUser($student);
            $this->client->request('GET', '/portal/announcements');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($visible, $this->client->getResponse()->getContent());
            self::assertStringNotContainsString($hidden, $this->client->getResponse()->getContent());
        }
        $this->client->loginUser($director);
        $this->client->request('GET', '/staff/announcements/new');
        $this->client->submitForm('Publish', [
            'announcement[title]' => 'Missing campus',
            'announcement[body]' => 'A campus selection is required.',
            'announcement[scope]' => 'campus',
            'announcement[campus]' => '',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Choose a campus for a campus announcement.');
        self::assertSame(2, $this->manager->getRepository(Announcement::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
    }

    public function testPublisherServiceEnforcesAudienceAndDerivesPublisherFromActor(): void
    {
        $publication = $this->person('tn@norsu.edu.ph', ['ROLE_PUBLICATION']);
        $staff = $this->person('staff@example.test', ['ROLE_STAFF']);
        $director = $this->person('sds@norsu.edu.ph', ['ROLE_SDS_DIRECTOR', 'ROLE_DIRECTOR']);
        $publisher = self::getContainer()->get(AnnouncementPublisher::class);
        foreach ([[$publication, AnnouncementScope::Offices], [$staff, AnnouncementScope::University]] as [$actor, $scope]) {
            $announcement = (new Announcement())->setTitle('Forbidden')->setBody('Must not persist')->setScope($scope)->setPublishedBy($director);
            try {
                $publisher->publish($announcement, $actor);
                self::fail('The service accepted an unauthorized audience.');
            } catch (AccessDeniedException) {
                self::assertNull($announcement->getId());
            }
        }
        self::assertSame(0, $this->manager->getRepository(Announcement::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
        $announcement = (new Announcement())->setTitle('Actual publication author')->setBody('An authorized update')->setPublishedBy($director);
        $publisher->publish($announcement, $publication);
        self::assertNotNull($announcement->getId());
        self::assertSame($publication->getId(), $announcement->getPublishedBy()->getId());
        $this->manager->clear();
        self::assertSame($publication->getId(), $this->manager->find(Announcement::class, $announcement->getId())->getPublishedBy()->getId());
    }

    public function testOnlyTheAuthorCanEditOrDeleteTheirAnnouncement(): void
    {
        $author = $this->person('sds@norsu.edu.ph', ['ROLE_SDS_DIRECTOR', 'ROLE_DIRECTOR']);
        $other = $this->person('sws@norsu.edu.ph', ['ROLE_SWS_DIRECTOR', 'ROLE_DIRECTOR']);
        $mine = $this->storedAnnouncement($author, 'Orientation schedule', AnnouncementScope::University);
        $theirs = $this->storedAnnouncement($other, 'Wellness week', AnnouncementScope::University);
        $old = $this->storedAnnouncement($author, 'Last semester notice', AnnouncementScope::University, '-30 days');

        $this->client->loginUser($author);
        $crawler = $this->client->request('GET', '/staff/announcements');
        $cards = $crawler->filter('.announcement-card');
        $byTitle = [];
        foreach ($cards as $card) {
            $card = new \Symfony\Component\DomCrawler\Crawler($card);
            $byTitle[$card->filter('.panel-title')->text()] = $card;
        }
        self::assertCount(1, $byTitle['Orientation schedule']->filter('a[href="/staff/announcements/'.$mine->getId().'/edit"]'));
        self::assertCount(1, $byTitle['Orientation schedule']->filter('form[action="/staff/announcements/'.$mine->getId().'/delete"]'));
        self::assertCount(0, $byTitle['Wellness week']->filter('.announcement-card-actions'), 'No buttons on someone else’s announcement.');

        // Edit: saved, marked as edited, and nobody is notified again.
        $notifications = $this->manager->getRepository(Notification::class)->count([]);
        $this->client->request('GET', '/staff/announcements/'.$mine->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Edit announcement');
        $this->client->submitForm('Save changes', ['announcement[title]' => 'Orientation schedule (moved to Friday)']);
        self::assertResponseRedirects('/staff/announcements');
        $this->manager->clear();
        $saved = $this->manager->find(Announcement::class, $mine->getId());
        self::assertSame('Orientation schedule (moved to Friday)', $saved->getTitle());
        self::assertNotNull($saved->getUpdatedAt());
        self::assertSame($notifications, $this->manager->getRepository(Notification::class)->count([]));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.announcement-card', 'Edited');

        // Someone else's announcement can be neither edited nor deleted, even by hand-made requests.
        $this->client->request('GET', '/staff/announcements/'.$theirs->getId().'/edit');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/staff/announcements/'.$theirs->getId().'/delete', ['_token' => 'anything']);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->manager->find(Announcement::class, $theirs->getId()));

        // Delete from the archive returns to the archive; a forged token deletes nothing.
        $crawler = $this->client->request('GET', '/staff/announcements/archive');
        self::assertSelectorExists('a[aria-label="Back to announcements"][href="/staff/announcements"]');
        $this->client->request('POST', '/staff/announcements/'.$old->getId().'/delete', ['_token' => 'forged', 'from' => 'archive']);
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', '/staff/announcements/archive');
        $this->client->submit($crawler->filter('form[action="/staff/announcements/'.$old->getId().'/delete"]')->form());
        self::assertResponseRedirects('/staff/announcements/archive');
        self::assertNull($this->manager->getRepository(Announcement::class)->find($old->getId()));
    }

    public function testOnTheSharedVpsasAccountOnlyTheProfileThatPostedCanManageIt(): void
    {
        $vicePresident = $this->person('vpsas@norsu.edu.ph', ['ROLE_VPSAS']);
        $this->client->loginUser($vicePresident);
        $this->client->request('GET', '/staff/announcements/new');
        $this->client->submitForm('Publish', ['announcement[title]' => 'From Cesar', 'announcement[body]' => 'Posted by the Vice President.', 'announcement[scope]' => 'offices']);
        $posted = $this->manager->getRepository(Announcement::class)->findOneBy(['title' => 'From Cesar']);
        self::assertSame('cesar', $posted->getAuthorProfile());
        $this->client->request('GET', '/staff/announcements');
        self::assertSelectorExists('a[href="/staff/announcements/'.$posted->getId().'/edit"]');

        // Dianne, on the same account, did not post it.
        $this->client->request('GET', '/vpsas/profile');
        $this->client->submit($this->client->getCrawler()->filter('button[name="office_profile_switch[profile]"][value="dianne"]')->form());
        $this->client->request('GET', '/staff/announcements');
        self::assertSelectorNotExists('a[href="/staff/announcements/'.$posted->getId().'/edit"]');
        $this->client->request('GET', '/staff/announcements/'.$posted->getId().'/edit');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnnouncementPagesRequireLogin(): void
    {
        foreach (['/staff/announcements', '/staff/announcements/archive', '/staff/announcements/new'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/login');
        }
        self::assertSame(0, $this->manager->getRepository(Announcement::class)->count([]));
    }

    private function person(string $email, array $roles, ?Campus $campus = null): User
    {
        $user = (new User())->setEmail($email)->setFirstName('Test')->setLastName('Account')->setPassword('unused')->setRoles($roles)->setCampus($campus);
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    private function storedAnnouncement(User $publisher, string $title, AnnouncementScope $scope, string $age = 'now', ?Campus $campus = null): Announcement
    {
        $announcement = (new Announcement())->setTitle($title)->setBody('Announcement content')->setScope($scope)->setCampus($campus ? $this->manager->find(Campus::class, $campus->getId()) : null)->setPublishedBy($this->manager->find(User::class, $publisher->getId()));
        (new \ReflectionProperty(Announcement::class, 'publishedAt'))->setValue($announcement, self::getContainer()->get(ClockInterface::class)->now()->modify($age));
        $this->manager->persist($announcement);
        $this->manager->flush();

        return $announcement;
    }

    private function assertAnnouncementActions(bool $canPublish, bool $archived = false): void
    {
        self::assertSelectorCount(1, '.page-header .announcement-actions');
        $actions = $this->client->getCrawler()->filter('.page-header .announcement-actions > a');
        // The archive is opened with the archive icon and left with the Back button.
        $expected = $archived ? [] : ['/staff/announcements/archive'];
        self::assertSame($canPublish ? ['/staff/announcements/new', ...$expected] : $expected, $actions->each(static fn ($action): string => $action->attr('href')));
        if ($canPublish) {
            self::assertSelectorTextSame('.page-header .announcement-actions > a.btn[href="/staff/announcements/new"]', 'Publish announcement');
        } else {
            self::assertSelectorNotExists('.page-header a[href="/staff/announcements/new"]');
        }
        if ($archived) {
            self::assertSelectorExists('.page-header .announcement-heading > a.btn-icon-only[aria-label="Back to announcements"][href="/staff/announcements"] svg.app-icon');
        } else {
            self::assertSelectorExists('.page-header .announcement-actions > a.topbar-icon[aria-label="Announcement archive"][href="/staff/announcements/archive"] svg.app-icon');
            self::assertSelectorNotExists('.page-header a[aria-label="Back to announcements"]');
        }
    }

    private function scopeValues(): array
    {
        return $this->client->getCrawler()->filter('select[name="announcement[scope]"] option')->each(static fn ($option): string => $option->attr('value'));
    }
}


