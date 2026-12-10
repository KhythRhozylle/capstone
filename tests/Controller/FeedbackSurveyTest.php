<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\Entity\Feedback;
use App\Entity\Notification;
use App\Entity\SasUnit;
use App\Entity\User;
use App\Enum\FeedbackKind;
use App\Enum\FeedbackQuestion;
use App\Service\FeedbackStatistics;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Client satisfaction feedback: students and university staff outside SAS rate SAS offices on the satisfaction
 * questions (1 to 5); the offices receive it and see the ratings calculated per office and per question.
 */
class FeedbackSurveyTest extends WebTestCase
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

    public function testAStudentRatesAnOfficeOnEveryQuestionAndTheScoreIsCalculated(): void
    {
        $student = $this->respondent('juan@norsu.edu.ph', ['ROLE_STUDENT']);
        $this->client->loginUser($student);

        $crawler = $this->client->request('GET', '/portal/feedback/new');
        self::assertResponseIsSuccessful();
        self::assertCount(\count(FeedbackQuestion::cases()), $crawler->filter('.satisfaction-question'));
        self::assertGreaterThanOrEqual(5, \count(FeedbackQuestion::cases()));
        self::assertCount(5, $crawler->filter('.satisfaction-question')->first()->filter('input[type="radio"]'));
        self::assertSelectorTextContains('.satisfaction-legend', '3 Moderate');
        self::assertSelectorExists('nav a[href="/portal/feedback"]');

        // A missing answer is refused and nothing is saved.
        $this->send('GOV', ['courtesy' => 5, 'timeliness' => 4, 'clarity' => 3, 'competence' => 5, 'accessibility' => 4]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.satisfaction-question.has-error', 'Overall');
        self::assertSame(0, $this->manager->getRepository(Feedback::class)->count([]));

        $this->send('GOV', ['courtesy' => 5, 'timeliness' => 4, 'clarity' => 3, 'competence' => 5, 'accessibility' => 4, 'overall' => 4], 'Very accommodating staff.');
        self::assertResponseRedirects('/portal/feedback');
        $feedback = $this->manager->getRepository(Feedback::class)->findOneBy([]);
        self::assertSame(FeedbackKind::General, $feedback->getKind());
        self::assertSame('GOV', $feedback->getUnit()->getCode());
        self::assertSame(4.17, $feedback->getScore());
        self::assertSame(4, $feedback->getRating());
        self::assertSame('Student', $feedback->getRespondentLabel());

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Student Government', $crawler->filter('.sent-feedback')->text());
        self::assertStringContainsString('4.17 / 5 · Good', $crawler->filter('.sent-feedback')->text());

        // The office's unit head is notified.
        $head = $this->user('studentgovernment@norsu.edu.ph');
        self::assertNotNull($this->manager->getRepository(Notification::class)->findOneBy(['recipient' => $head]));

        // Once a day per office.
        $this->send('GOV', array_fill_keys(array_map(static fn ($q) => $q->value, FeedbackQuestion::cases()), 1));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->manager->getRepository(Feedback::class)->count([]));
    }

    public function testUniversityStaffOutsideSasCanRateButSasPersonnelCannot(): void
    {
        $employee = $this->respondent('registrar.staff@norsu.edu.ph', ['ROLE_EMPLOYEE']);
        $this->client->loginUser($employee);
        $this->send('CARE', array_fill_keys(array_map(static fn ($q) => $q->value, FeedbackQuestion::cases()), 5));
        self::assertResponseRedirects('/portal/feedback');
        self::assertSame('University staff', $this->manager->getRepository(Feedback::class)->findOneBy([])->getRespondentLabel());

        $this->client->loginUser($this->user('care@norsu.edu.ph'));
        $this->client->request('GET', '/portal/feedback/new');
        self::assertResponseStatusCodeSame(403);
    }

    public function testOfficesSeeTheirRatingsCalculatedPerOfficeAndPerQuestion(): void
    {
        $student = $this->respondent('maria@norsu.edu.ph', ['ROLE_STUDENT']);
        $employee = $this->respondent('cashier@norsu.edu.ph', ['ROLE_EMPLOYEE']);
        // GOV: (5,5,5,5,5,5)=5.00 and (3,3,3,3,3,3)=3.00 → 4.00; CARE: (2,2,2,2,2,2)=2.00.
        $this->store($student, 'GOV', 5);
        $this->store($employee, 'GOV', 3);
        $this->store($student, 'CARE', 2);

        // VPSAS sees every office, per office and overall.
        $this->client->loginUser($this->user('vpsas@norsu.edu.ph'));
        $crawler = $this->client->request('GET', '/vpsas/feedback');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.satisfaction-summary', '3.33');
        self::assertSelectorTextContains('.satisfaction-summary', 'Moderate');
        $offices = $crawler->filter('.satisfaction-office')->each(static fn ($o) => $o->filter('header')->text());
        self::assertStringContainsString('Student Government', $offices[0]);
        self::assertStringContainsString('4.00 / 5 · Good', $offices[0]);
        self::assertStringContainsString('2 responses', $offices[0]);
        self::assertStringContainsString('2.00 / 5 · Poor', $offices[1]);
        self::assertStringContainsString('Courtesy', $crawler->filter('#question-stats')->ancestors()->first()->text());
        self::assertSelectorTextContains('table', 'University staff');

        // Filtering one office recalculates for that office only.
        $crawler = $this->client->request('GET', '/vpsas/feedback?office='.$this->unit('CARE')->getId());
        self::assertSelectorTextContains('.satisfaction-summary', '2.00');
        self::assertCount(1, $crawler->filter('.satisfaction-office'));

        // A unit head sees only their unit, and cannot choose another.
        $this->client->loginUser($this->user('studentgovernment@norsu.edu.ph'));
        $crawler = $this->client->request('GET', '/staff/feedback');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.satisfaction-summary', '4.00');
        self::assertCount(1, $crawler->filter('.satisfaction-office'));
        $this->client->request('GET', '/staff/feedback?office='.$this->unit('CARE')->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testSendersChooseWhetherTheOfficeSeesTheirName(): void
    {
        $every5 = array_fill_keys(array_map(static fn ($q) => $q->value, FeedbackQuestion::cases()), 5);
        $named = $this->respondent('named.student@norsu.edu.ph', ['ROLE_STUDENT'])->setFirstName('Named')->setLastName('Sender');
        $hidden = $this->respondent('hidden.student@norsu.edu.ph', ['ROLE_STUDENT'])->setFirstName('Hidden')->setLastName('Sender');
        $this->manager->flush();

        // The choice is on the form, and showing the name is the default.
        $this->client->loginUser($named);
        $crawler = $this->client->request('GET', '/portal/feedback/new');
        self::assertSelectorTextContains('.feedback-identity', 'Hide my name (send anonymously)');
        self::assertSame('0', $crawler->filter('input[name="office_feedback[anonymous]"]:checked')->attr('value'));
        $this->send('GOV', $every5, 'Named comment');
        self::assertResponseRedirects('/portal/feedback');

        $this->client->loginUser($hidden);
        $this->send('GOV', $every5, 'Hidden comment', anonymous: true);
        self::assertResponseRedirects('/portal/feedback');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Sent anonymously', $crawler->filter('.sent-feedback')->text());

        $saved = $this->manager->getRepository(Feedback::class)->findBy([], ['id' => 'ASC']);
        self::assertFalse($saved[0]->isAnonymous());
        self::assertTrue($saved[1]->isAnonymous());

        // The office sees the name only when the sender allowed it; anonymous feedback still counts.
        $this->client->loginUser($this->user('studentgovernment@norsu.edu.ph'));
        $crawler = $this->client->request('GET', '/staff/feedback');
        $rows = $crawler->filter('table tbody tr')->each(static fn ($row) => $row->text());
        $hiddenRow = current(array_filter($rows, static fn ($row) => str_contains($row, 'Hidden comment')));
        $namedRow = current(array_filter($rows, static fn ($row) => str_contains($row, 'Named comment')));
        self::assertStringContainsString('Anonymous', $hiddenRow);
        self::assertStringNotContainsString('Hidden Sender', $crawler->filter('main')->text());
        self::assertStringContainsString('Named Sender', $namedRow);
        self::assertSelectorTextContains('.satisfaction-summary', '2');
        self::assertStringNotContainsString('Hidden', $this->manager->getRepository(Notification::class)->findOneBy([], ['id' => 'DESC'])->getBody());
    }

    public function testFeedbackIsTheLastSidebarLinkAboveCommunity(): void
    {
        $student = $this->respondent('sidebar.student@norsu.edu.ph', ['ROLE_STUDENT']);
        foreach ([[$student, '/portal'], [$this->user('studentgovernment@norsu.edu.ph'), '/staff'], [$this->user('vpsas@norsu.edu.ph'), '/vpsas']] as [$user, $page]) {
            $this->client->loginUser($user);
            $crawler = $this->client->request('GET', $page);
            self::assertResponseIsSuccessful();
            $links = $crawler->filter('.side-nav > a.side-nav-link:not(.marketplace-link), .side-nav > .side-nav-group > button')->each(static fn ($link) => trim($link->filter('.nav-label')->text()));
            self::assertSame('Feedback', end($links), $page.': '.implode(', ', $links));
            self::assertSame(1, \count(array_keys($links, 'Feedback', true)));
            // Right after it comes the Community section.
            self::assertSame('Community', trim($crawler->filter('.side-nav .sidebar-community-heading')->text()));
        }
    }

    public function testStatisticsAverageEachQuestionAndCountOlderSingleRatings(): void
    {
        $student = $this->respondent('pedro@norsu.edu.ph', ['ROLE_STUDENT']);
        $gov = $this->unit('GOV');
        $a = Feedback::general($student, $gov)->setAnswers(['courtesy' => 5, 'timeliness' => 3, 'clarity' => 4, 'competence' => 4, 'accessibility' => 5, 'overall' => 5]);
        $b = Feedback::general($student, $gov)->setAnswers(['courtesy' => 3, 'timeliness' => 1, 'clarity' => 4, 'competence' => 2, 'accessibility' => 3, 'overall' => 3]);
        $old = (new Feedback($student, $gov, FeedbackKind::Appointment))->setRating(2);
        $stats = (new FeedbackStatistics())->calculate([$a, $b, $old]);

        self::assertSame(3, $stats['responses']);
        // Scores 4.33, 2.67 and 2 → 3.00.
        self::assertSame(3.0, $stats['average']);
        self::assertSame('Moderate', $stats['rating']);
        $byQuestion = array_column(array_map(static fn ($r) => [$r['question']->value, $r['average']], $stats['questions']), 1, 0);
        self::assertSame(4.0, $byQuestion['courtesy']);
        self::assertSame(2.0, $byQuestion['timeliness']);
        self::assertSame(4.0, $byQuestion['clarity']);
        self::assertSame([5 => 0, 4 => 1, 3 => 1, 2 => 1, 1 => 0], $stats['distribution']);
        self::assertSame(2, $stats['questions'][0]['answers'], 'Older single ratings have no per-question answers.');
    }

    /** @param array<string, int> $answers */
    private function send(string $unitCode, array $answers, ?string $comment = null, bool $anonymous = false): void
    {
        $crawler = $this->client->request('GET', '/portal/feedback/new');
        $form = $crawler->selectButton('Send feedback')->form();
        $values = $form->getPhpValues();
        $values['office_feedback']['unit'] = (string) $this->unit($unitCode)->getId();
        $values['office_feedback']['answers'] = array_map('strval', $answers);
        $values['office_feedback']['comment'] = $comment ?? '';
        $values['office_feedback']['anonymous'] = $anonymous ? '1' : '0';
        $this->client->request('POST', '/portal/feedback/new', $values);
    }

    private function store(User $respondent, string $unitCode, int $everyAnswer): void
    {
        $this->manager->persist(Feedback::general($respondent, $this->unit($unitCode))->setAnswers(array_fill_keys(array_map(static fn ($q) => $q->value, FeedbackQuestion::cases()), $everyAnswer)));
        $this->manager->flush();
    }

    private function respondent(string $email, array $roles): User
    {
        $user = (new User())->setFirstName('Test')->setLastName('Respondent');
        $user->setEmail($email)->setRoles($roles)->setPassword('unused');
        // Offices outside the VPSAS see feedback from their own campus.
        $user->setCampus($this->manager->getRepository(\App\Entity\Campus::class)->findOneBy(['code' => 'MAIN']));
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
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
