<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use App\DataFixtures\SampleSasAccounts;
use App\Entity\AccountAuditLog;
use App\Entity\Campus;
use App\Entity\SasUnit;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\SasPosition;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** User Management: the VPSAS administrators create and manage SAS staff accounts; nobody else can. */
class UserManagementTest extends WebTestCase
{
    private const TAB_KEY = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';
    private const ADMIN = 'vpsas@norsu.edu.ph';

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

    public function testOnlyAdministratorsCanOpenUserManagement(): void
    {
        $this->client->request('GET', '/admin/users');
        self::assertResponseRedirects();

        $this->client->loginUser($this->user('studentgovernment@norsu.edu.ph'));
        $this->client->request('GET', '/admin/users');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->user('sds@norsu.edu.ph'));
        $this->client->request('GET', '/admin/users/new');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->user(self::ADMIN));
        $this->client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/admin/users"]');
    }

    public function testTheListShowsSasStaffOnlyAndFilters(): void
    {
        $employee = $this->employee('outside.staff@norsu.edu.ph');
        $this->client->loginUser($this->user(self::ADMIN));

        $crawler = $this->client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('studentgovernment@norsu.edu.ph', $text);
        self::assertStringNotContainsString('outside.staff@norsu.edu.ph', $text);
        $this->client->request('GET', '/admin/users/999999');
        self::assertResponseStatusCodeSame(404);

        $crawler = $this->client->request('GET', '/admin/users?q=Cabanlit');
        self::assertStringContainsString('studentgovernment@norsu.edu.ph', $crawler->filter('main')->text());
        self::assertStringNotContainsString('care@norsu.edu.ph', $crawler->filter('main')->text());

        $crawler = $this->client->request('GET', '/admin/users?position=director');
        $text = $crawler->filter('main')->text();
        self::assertStringContainsString('sds@norsu.edu.ph', $text);
        self::assertStringNotContainsString('studentgovernment@norsu.edu.ph', $text);

        $this->client->request('GET', '/admin/users?status=nonsense');
        self::assertResponseStatusCodeSame(422);
    }

    public function testAccountsAreGroupedIntoSasStaffNonSasStaffAndStudents(): void
    {
        $this->employee('outside.staff@norsu.edu.ph');
        $student = $this->employee('juan.student@norsu.edu.ph', ['ROLE_STUDENT']);
        $this->client->loginUser($this->user(self::ADMIN));

        $crawler = $this->client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();
        self::assertSame(['SAS staff', 'Non-SAS staff', 'Students'], $crawler->filter('.account-categories a')->each(static fn ($a) => trim(preg_replace('/\s*\d+$/', '', $a->text()))));
        self::assertSelectorTextContains('.account-categories a[aria-current="page"]', 'SAS staff');
        $counts = $crawler->filter('.account-category-count')->each(static fn ($c) => (int) $c->text());
        self::assertSame(16, $counts[0]);
        self::assertSame(1, $counts[1]);
        self::assertSame(1, $counts[2]);

        $crawler = $this->client->request('GET', '/admin/users?category=employees');
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('.people-card')->first()->text();
        self::assertStringContainsString('outside.staff@norsu.edu.ph', $text);
        self::assertStringNotContainsString('juan.student@norsu.edu.ph', $text);
        self::assertStringNotContainsString('studentgovernment@norsu.edu.ph', $text);
        self::assertSelectorNotExists('select[name="position"]');
        self::assertSelectorExists('.account-table a[href="/admin/users/'.$this->user('outside.staff@norsu.edu.ph')->getId().'"]');
        self::assertSelectorExists('input[type="hidden"][name="category"][value="employees"]');

        $crawler = $this->client->request('GET', '/admin/users?category=students&q=juan');
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('.people-card')->first()->text();
        self::assertStringContainsString('juan.student@norsu.edu.ph', $text);
        self::assertStringNotContainsString('outside.staff@norsu.edu.ph', $text);
        self::assertSelectorTextContains('.account-table thead', 'Student no.');
        self::assertSelectorExists('.account-table a[href="/admin/users/'.$student->getId().'"]');

        $this->client->request('GET', '/admin/users?category=everyone');
        self::assertResponseStatusCodeSame(422);
    }

    public function testAdministratorsManageNonSasStaffAndStudentAccounts(): void
    {
        $employee = $this->employee('outside.staff@norsu.edu.ph');
        $student = $this->student('juan.student@norsu.edu.ph', '2026-00042');
        $this->client->loginUser($this->user(self::ADMIN));
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        // The account page has the same actions as for SAS staff.
        $crawler = $this->client->request('GET', '/admin/users/'.$student->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.account-detail', '2026-00042');
        self::assertSelectorTextContains('.people-actions', 'Students');
        foreach (['reset-password', 'status', 'delete'] as $action) {
            self::assertGreaterThan(0, $crawler->filter('form[action="/admin/users/'.$student->getId().'/'.$action.'"]')->count(), $action);
        }

        // Edit details: a student's profile too, never roles.
        $this->client->request('GET', '/admin/users/'.$student->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('select[name$="[position]"]');
        $this->client->submitForm('Save changes', [
            'registered_account[lastName]' => 'Dela Cruz',
            'registered_account[studentNumber]' => '2026-00043',
            'registered_account[yearLevel]' => '3rd Year',
        ]);
        self::assertResponseRedirects('/admin/users/'.$student->getId());
        $this->manager->clear();
        $student = $this->user('juan.student@norsu.edu.ph');
        self::assertSame('Dela Cruz', $student->getLastName());
        self::assertSame('2026-00043', $student->getStudentProfile()->getStudentNumber());
        self::assertSame(['ROLE_STUDENT'], array_values(array_diff($student->getRoles(), ['ROLE_USER'])));
        self::assertArrayHasKey('student number', $this->assertAudited(AccountAuditLog::UPDATED, $student)->getChanges());

        // An outside employee: email in use elsewhere is refused.
        $this->client->request('GET', '/admin/users/'.$employee->getId().'/edit');
        self::assertSelectorNotExists('input[name="registered_account[studentNumber]"]');
        $this->client->submitForm('Save changes', ['registered_account[email]' => 'care@norsu.edu.ph']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.account-form', 'Another account already uses this email address');

        // Reset password: the person must set their own at the next sign-in.
        $id = $employee->getId();
        $this->post("/admin/users/$id/reset-password", "account-reset-$id");
        $temporary = trim($this->client->followRedirect()->filter('.account-credentials code')->text());
        $this->manager->clear();
        $employee = $this->user('outside.staff@norsu.edu.ph');
        self::assertTrue($employee->mustChangePassword());
        self::assertTrue($hasher->isPasswordValid($employee, $temporary));

        // Deactivate and reactivate.
        $this->post("/admin/users/$id/status", "account-status-$id", ['status' => 'inactive', 'reason' => 'Left the university']);
        $this->manager->clear();
        self::assertSame(AccountStatus::Inactive, $this->user('outside.staff@norsu.edu.ph')->getAccountStatus());
        $this->post("/admin/users/$id/status", "account-status-$id", ['status' => 'active']);
        $this->manager->clear();
        self::assertTrue($this->user('outside.staff@norsu.edu.ph')->isActive());

        // A never-used student account is deleted together with its profile, and the list opens on Students.
        $student = $this->user('juan.student@norsu.edu.ph');
        $sid = $student->getId();
        $this->post("/admin/users/$sid/delete", "account-delete-$sid");
        self::assertResponseRedirects('/admin/users?category=students');
        $this->manager->clear();
        self::assertNull($this->manager->getRepository(User::class)->findOneBy(['email' => 'juan.student@norsu.edu.ph']));
        self::assertSame(0, $this->manager->getRepository(\App\Entity\StudentProfile::class)->count([]));

        // An employee who has signed in can only be deactivated.
        $employee = $this->user('outside.staff@norsu.edu.ph');
        $employee->recordLogin();
        $this->manager->flush();
        $this->post("/admin/users/$id/delete", "account-delete-$id");
        $this->manager->clear();
        self::assertNotNull($this->manager->getRepository(User::class)->findOneBy(['email' => 'outside.staff@norsu.edu.ph']));
    }

    public function testANewAccountOpensItsOfficeWorkspaceAfterChangingTheTemporaryPassword(): void
    {
        $this->client->loginUser($this->user(self::ADMIN));
        $this->createAccount('new.osas@norsu.edu.ph', 'OSAS', SasPosition::UnitHead, password: 'Temporary-pass-42');
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Temporary-pass-42', $crawler->filter('.account-credentials')->text());

        $created = $this->user('new.osas@norsu.edu.ph');
        self::assertContains('ROLE_UNIT_HEAD', $created->getRoles());
        self::assertSame('OSAS', $created->getStaffUnit()->getCode());
        self::assertTrue($created->mustChangePassword());
        self::assertNotEmpty($created->getCreatedBy());
        self::assertNotNull($created->getCreatedAt());
        $this->assertAudited(AccountAuditLog::CREATED, $created);

        // The temporary password is shown once only.
        $crawler = $this->client->request('GET', '/admin/users/'.$created->getId());
        self::assertCount(0, $crawler->filter('.account-credentials'));

        // First sign-in: every page leads to the password change until it is done.
        $this->client->request('GET', '/logout');
        $this->signIn('new.osas@norsu.edu.ph', 'Temporary-pass-42');
        $this->client->request('GET', '/staff');
        self::assertResponseRedirects('/account/password');
        $this->client->request('GET', '/account/password');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Save new password', [
            'change_password[currentPassword]' => 'Temporary-pass-42',
            'change_password[newPassword][first]' => 'My-own-osas-pass-77',
            'change_password[newPassword][second]' => 'My-own-osas-pass-77',
        ]);
        self::assertResponseRedirects('/');
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/staff');
        $this->client->request('GET', '/staff');
        self::assertResponseIsSuccessful();
        $this->manager->clear();
        self::assertFalse($this->user('new.osas@norsu.edu.ph')->mustChangePassword());
        $this->assertAudited(AccountAuditLog::PASSWORD_CHANGED, $this->user('new.osas@norsu.edu.ph'));
    }

    public function testFirstSignInWithATemporaryPasswordKeepsTheSessionThroughTheBrowserTabCheck(): void
    {
        $this->client->loginUser($this->user(self::ADMIN));
        $this->createAccount('first.signin@norsu.edu.ph', 'OSAS', SasPosition::UnitHead, password: 'Temporary-pass-43');
        $this->client->request('GET', '/logout');

        // Exactly what the browser does: sign in, then load pages without the tab header until the tab check passes.
        $crawler = $this->client->request('GET', '/login');
        $values = $crawler->selectButton('Log in')->form()->getPhpValues();
        $this->client->request('POST', '/login', array_replace($values, ['_username' => 'first.signin@norsu.edu.ph', '_password' => 'Temporary-pass-43', '_browser_session' => self::TAB_KEY]));
        $this->client->followRedirect();
        self::assertResponseRedirects('/account/password');
        $this->client->followRedirect();
        self::assertSelectorExists('[data-browser-session-bridge][data-target="/account/password"]');

        // The tab check must answer with JSON, not a redirect: a redirect here signs the person out.
        $this->client->jsonRequest('POST', '/session/continue', ['target' => '/account/password'], ['HTTP_X_BROWSER_SESSION' => self::TAB_KEY]);
        self::assertResponseIsSuccessful();
        $url = json_decode($this->client->getResponse()->getContent(), true)['url'];
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="change_password[newPassword][first]"]');
        self::assertSelectorExists('meta[name="browser-session-active"]');

        // Background calls are refused plainly while the password is still temporary.
        $this->client->request('POST', '/admin/users', [], [], ['HTTP_X_BROWSER_SESSION' => self::TAB_KEY]);
        self::assertNotSame(302, $this->client->getResponse()->getStatusCode());

        $this->client->setServerParameter('HTTP_X_BROWSER_SESSION', self::TAB_KEY);
        $this->client->request('GET', '/account/password');
        $this->client->submitForm('Save new password', [
            'change_password[currentPassword]' => 'Temporary-pass-43',
            'change_password[newPassword][first]' => 'My-own-first-pass-88',
            'change_password[newPassword][second]' => 'My-own-first-pass-88',
        ]);
        self::assertResponseRedirects('/');
        $this->client->request('GET', '/staff');
        self::assertResponseIsSuccessful();
    }

    public function testAPositionThatDoesNotFitTheOfficeOrIsAlreadyHeldIsRejected(): void
    {
        $this->client->loginUser($this->user(self::ADMIN));

        // Student Government already has an active unit head.
        $this->createAccount('second.gov@norsu.edu.ph', 'GOV', SasPosition::UnitHead);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.account-form', 'already the active Unit Head');

        // A Director belongs only in a director's office.
        $this->createAccount('wrong.place@norsu.edu.ph', 'GOV', SasPosition::Director);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->manager->getRepository(User::class)->findOneBy(['email' => 'wrong.place@norsu.edu.ph']));

        // An inactive account may be prepared ahead of time, and the new head can take over once the old one leaves.
        $this->createAccount('next.gov@norsu.edu.ph', 'GOV', SasPosition::UnitHead, status: AccountStatus::Inactive);
        self::assertResponseRedirects();
        $next = $this->user('next.gov@norsu.edu.ph');
        $this->post('/admin/users/'.$next->getId().'/status', 'account-status-'.$next->getId(), ['status' => 'active']);
        $this->manager->clear();
        self::assertFalse($this->user('next.gov@norsu.edu.ph')->isActive());

        $old = $this->user('studentgovernment@norsu.edu.ph');
        $this->post('/admin/users/'.$old->getId().'/status', 'account-status-'.$old->getId(), ['status' => 'inactive', 'reason' => 'Retired']);
        $this->post('/admin/users/'.$next->getId().'/status', 'account-status-'.$next->getId(), ['status' => 'active']);
        $this->manager->clear();
        self::assertTrue($this->user('next.gov@norsu.edu.ph')->isActive());
        self::assertSame('Retired', $this->user('studentgovernment@norsu.edu.ph')->getStatusReason());
    }

    public function testAnEmployeeAccountIsBroughtIntoSasOnlyWhenAsked(): void
    {
        $this->employee('employee.osas@norsu.edu.ph');
        $this->client->loginUser($this->user(self::ADMIN));

        $this->createAccount('employee.osas@norsu.edu.ph', 'OSAS', SasPosition::UnitHead);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="sas_account[adoptExisting]"]');
        self::assertFalse($this->user('employee.osas@norsu.edu.ph')->isSas());

        $this->createAccount('employee.osas@norsu.edu.ph', 'OSAS', SasPosition::UnitHead, adopt: true);
        self::assertResponseRedirects();
        $this->manager->clear();
        $adopted = $this->user('employee.osas@norsu.edu.ph');
        self::assertTrue($adopted->isSas());
        self::assertFalse($adopted->mustChangePassword());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($adopted, 'Employee-own-pass-1'));

        // Students can never become SAS staff here.
        $student = $this->employee('a.student@norsu.edu.ph', ['ROLE_STUDENT']);
        $this->createAccount($student->getEmail(), 'FAITH', SasPosition::Publication);
        self::assertResponseStatusCodeSame(422);
    }

    public function testDeactivatingAnAccountBlocksSignInAndEndsItsSession(): void
    {
        $this->signIn('care@norsu.edu.ph', SampleSasAccounts::PASSWORD);
        $this->client->request('GET', '/staff');
        self::assertResponseIsSuccessful();
        $care = $this->user('care@norsu.edu.ph');
        $care->setAccountStatus(AccountStatus::Inactive, 'On leave');
        $this->manager->flush();

        // The open session ends at the next request.
        $this->client->request('GET', '/staff');
        self::assertResponseRedirects('/login');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('This account has been deactivated', $crawler->filter('main, body')->first()->text());

        // And signing in again is refused.
        $this->signIn('care@norsu.edu.ph', SampleSasAccounts::PASSWORD);
        $this->client->request('GET', '/staff');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', $this->client->getResponse()->headers->get('Location'));
    }

    public function testSuspensionNeedsAReasonAndPasswordResetIssuesATemporaryPassword(): void
    {
        $this->client->loginUser($this->user(self::ADMIN));
        $target = $this->user('sportsdevelopment@norsu.edu.ph');
        $id = $target->getId();

        $this->post("/admin/users/$id/status", "account-status-$id", ['status' => 'suspended', 'reason' => '  ']);
        $this->manager->clear();
        self::assertTrue($this->user('sportsdevelopment@norsu.edu.ph')->isActive());

        $this->post("/admin/users/$id/status", "account-status-$id", ['status' => 'suspended', 'reason' => 'Under investigation']);
        $this->manager->clear();
        self::assertSame(AccountStatus::Suspended, $this->user('sportsdevelopment@norsu.edu.ph')->getAccountStatus());
        $this->assertAudited(AccountAuditLog::STATUS_CHANGED, $this->user('sportsdevelopment@norsu.edu.ph'));

        $this->post("/admin/users/$id/reset-password", "account-reset-$id");
        $crawler = $this->client->followRedirect();
        $temporary = trim($crawler->filter('.account-credentials code')->text());
        $this->manager->clear();
        $account = $this->user('sportsdevelopment@norsu.edu.ph');
        self::assertTrue($account->mustChangePassword());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($account, $temporary));
        self::assertFalse(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($account, SampleSasAccounts::PASSWORD));

        // A forged token changes nothing.
        $this->client->request('POST', "/admin/users/$id/status", ['_token' => 'forged', 'status' => 'active']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testOnlyUnusedAccountsCanBeDeleted(): void
    {
        $this->client->loginUser($this->user(self::ADMIN));
        $this->createAccount('typo.account@norsu.edu.ph', 'OSAS', SasPosition::UnitHead);
        $unused = $this->user('typo.account@norsu.edu.ph');
        $id = $unused->getId();
        $this->post("/admin/users/$id/delete", "account-delete-$id");
        self::assertResponseRedirects('/admin/users');
        $this->manager->clear();
        self::assertNull($this->manager->getRepository(User::class)->findOneBy(['email' => 'typo.account@norsu.edu.ph']));
        $log = $this->manager->getRepository(AccountAuditLog::class)->findOneBy(['action' => AccountAuditLog::DELETED]);
        self::assertNotNull($log);
        self::assertStringContainsString('typo.account@norsu.edu.ph', $log->getTargetLabel());

        // An account that has signed in keeps its history: it can only be deactivated.
        $used = $this->user('scholarships@norsu.edu.ph');
        $used->recordLogin(new \DateTimeImmutable('-1 day'));
        $this->manager->flush();
        $crawler = $this->client->request('GET', '/admin/users/'.$used->getId());
        self::assertCount(0, $crawler->filter('form[action$="/delete"]'));
        $this->post('/admin/users/'.$used->getId().'/delete', 'account-delete-'.$used->getId());
        $this->manager->clear();
        self::assertNotNull($this->manager->getRepository(User::class)->findOneBy(['email' => 'scholarships@norsu.edu.ph']));
    }

    public function testTheOfficeAccountIsReadOnlyAndTheLastAdministratorStays(): void
    {
        $admin = $this->user(self::ADMIN);
        $this->client->loginUser($admin);
        $id = $admin->getId();

        $this->client->request('GET', "/admin/users/$id/edit");
        self::assertResponseRedirects("/admin/users/$id");
        $crawler = $this->client->request('GET', "/admin/users/$id");
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[action^="/admin/users/'.$id.'/"]'));
        // Even a hand-made request with a valid token is refused by the service.
        foreach (["/admin/users/$id/status" => ["account-status-$id", ['status' => 'inactive']], "/admin/users/$id/reset-password" => ["account-reset-$id", []]] as $uri => [$tokenId, $fields]) {
            $this->client->request('POST', $uri, ['_token' => $this->token($tokenId), ...$fields]);
            self::assertResponseRedirects("/admin/users/$id");
        }
        $this->manager->clear();
        $admin = $this->user(self::ADMIN);
        self::assertTrue($admin->isActive());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($admin, SampleSasAccounts::PASSWORD));

        // A second administrator cannot remove the only other one's access by mistake...
        $this->createAccount('second.admin@norsu.edu.ph', 'VPSAS', SasPosition::Secretary, admin: true);
        $second = $this->user('second.admin@norsu.edu.ph');
        self::assertTrue($second->isAdmin());
        // ...and cannot take away their own administrator access.
        $second->setMustChangePassword(false);
        $this->manager->flush();
        $this->client->loginUser($second);
        $this->client->request('GET', '/admin/users/'.$second->getId().'/edit');
        $this->client->submitForm('Save changes', ['sas_account[admin]' => false]);
        $this->manager->clear();
        self::assertTrue($this->user('second.admin@norsu.edu.ph')->isAdmin());
    }

    public function testEditingAnAccountMovesItsWorkspaceAndIsAudited(): void
    {
        $this->client->loginUser($this->user(self::ADMIN));
        $account = $this->user('multifaith@norsu.edu.ph');
        $osas = $this->unit('OSAS');
        $this->client->request('GET', '/admin/users/'.$account->getId().'/edit');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Save changes', [
            'sas_account[lastName]' => 'Eliaga-Santos',
            'sas_account[unit]' => (string) $osas->getId(),
            'sas_account[position]' => SasPosition::UnitHead->value,
        ]);
        self::assertResponseRedirects('/admin/users/'.$account->getId());
        $this->manager->clear();
        $moved = $this->user('multifaith@norsu.edu.ph');
        self::assertSame('OSAS', $moved->getStaffUnit()->getCode());
        self::assertSame('Eliaga-Santos', $moved->getLastName());
        $log = $this->assertAudited(AccountAuditLog::UPDATED, $moved);
        self::assertArrayHasKey('office', $log->getChanges());
    }

    public function testSignInsAreAuditedForSasAccounts(): void
    {
        $this->signIn('isps@norsu.edu.ph', 'wrong-password');
        $this->signIn('isps@norsu.edu.ph', SampleSasAccounts::PASSWORD);
        $isps = $this->user('isps@norsu.edu.ph');
        $this->assertAudited(AccountAuditLog::LOGIN_FAILED, $isps);
        $this->assertAudited(AccountAuditLog::LOGIN, $isps);
    }

    private function createAccount(string $email, string $unitCode, SasPosition $position, ?string $password = null, AccountStatus $status = AccountStatus::Active, bool $admin = false, bool $adopt = false): void
    {
        $crawler = $this->client->request('GET', '/admin/users/new');
        $form = $crawler->selectButton('Create account')->form();
        $values = $form->getPhpValues();
        $values['sas_account'] = array_replace($values['sas_account'] ?? [], [
            'firstName' => 'Test',
            'lastName' => 'Person',
            'email' => $email,
            'campus' => (string) $this->manager->getRepository(Campus::class)->findOneBy(['code' => 'MAIN'])->getId(),
            'unit' => (string) $this->unit($unitCode)->getId(),
            'position' => $position->value,
            'status' => $status->value,
            'temporaryPassword' => $password ?? '',
        ]);
        if ($admin) {
            $values['sas_account']['admin'] = '1';
        }
        if ($adopt) {
            $values['sas_account']['adoptExisting'] = '1';
        }
        $this->client->request('POST', '/admin/users/new', $values);
    }

    private function post(string $uri, string $tokenId, array $fields = []): void
    {
        // Read the token from the page, as a browser would.
        $id = (int) explode('/', $uri)[3];
        $crawler = $this->client->request('GET', '/admin/users/'.$id);
        $token = $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $uri))->first();
        $value = $token->count() > 0 ? $token->attr('value') : $this->token($tokenId);
        $this->client->request('POST', $uri, ['_token' => $value, ...$fields]);
    }

    /** A valid token for the client's current session, for requests no page offers a form for. */
    private function token(string $id): string
    {
        $session = $this->client->getRequest()->getSession();
        $request = new Request();
        $request->setSession($session);
        $stack = self::getContainer()->get('request_stack');
        $stack->push($request);
        try {
            $value = self::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $stack->pop();
        }
        $session->save();

        return $value;
    }

    private function signIn(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $values = $crawler->selectButton('Log in')->form()->getPhpValues();
        $this->client->request('POST', '/login', array_replace($values, ['_username' => $email, '_password' => $password, '_browser_session' => self::TAB_KEY]));
        $this->client->setServerParameter('HTTP_X_BROWSER_SESSION', self::TAB_KEY);
    }

    private function assertAudited(string $action, User $target): AccountAuditLog
    {
        $log = $this->manager->getRepository(AccountAuditLog::class)->findOneBy(['action' => $action, 'targetId' => $target->getId()], ['id' => 'DESC']);
        self::assertNotNull($log, $action.' was not recorded for '.$target->getEmail());

        return $log;
    }

    private function employee(string $email, array $roles = ['ROLE_EMPLOYEE']): User
    {
        $user = (new User())->setFirstName('Outside')->setLastName('Staff');
        $user->setEmail($email);
        $user->setRoles($roles);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'Employee-own-pass-1'));
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    private function student(string $email, string $number): User
    {
        $user = $this->employee($email, ['ROLE_STUDENT']);
        $profile = (new \App\Entity\StudentProfile())->setUser($user)->setStudentNumber($number)->setProgram('BS Information Technology')->setCollege('College of Arts and Sciences')->setYearLevel('2nd Year')->setContactNumber('09170000000');
        $user->setStudentProfile($profile);
        $this->manager->persist($profile);
        $this->manager->flush();

        return $user;
    }

    private function user(string $email): User
    {
        return $this->manager->getRepository(User::class)->findOneBy(['email' => $email]) ?? throw new \RuntimeException('No user '.$email);
    }

    private function unit(string $code): SasUnit
    {
        return $this->manager->getRepository(SasUnit::class)->findOneBy(['code' => $code]);
    }
}
