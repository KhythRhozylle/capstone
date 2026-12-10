<?php

namespace App\Controller;

use App\Dto\RegisteredAccountData;
use App\Dto\SasAccountData;
use App\Dto\SasAccountQuery;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\SasPosition;
use App\Form\RegisteredAccountType;
use App\Form\SasAccountType;
use App\Repository\AccountAuditLogRepository;
use App\Repository\SasDirectorateRepository;
use App\Repository\SasUnitRepository;
use App\Repository\UserRepository;
use App\Service\AccountChangeRejected;
use App\Service\SasAccountDirectory;
use App\Service\SasAccounts;
use App\Service\SasPositions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * User Management for the VPSAS administrators. SAS staff accounts are created and assigned here; staff outside
 * SAS and students register themselves, and are managed here (details, password, status, unused deletion).
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/users')]
class UserManagementController extends AbstractController
{
    /** The temporary password is handed to the next page once through the session, never stored elsewhere. */
    private const CREDENTIALS_FLASH = 'account_credentials';

    public function __construct(private readonly SasAccounts $accounts, private readonly SasPositions $positions, private readonly UserRepository $users)
    {
    }

    #[Route('', name: 'admin_users', methods: ['GET'])]
    public function index(SasAccountDirectory $directory, SasDirectorateRepository $directorates, SasUnitRepository $units, AccountAuditLogRepository $audit, #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] SasAccountQuery $query = new SasAccountQuery()): Response
    {
        return $this->render('admin/users/index.html.twig', [
            ...$directory->search($query),
            'query' => $query,
            'directorates' => $directorates->findBy([], ['id' => 'ASC']),
            'units' => $units->createQueryBuilder('u')->join('u.directorate', 'd')->orderBy('d.id', \SortDirection::Ascending)->addOrderBy('u.name', \SortDirection::Ascending)->getQuery()->getResult(),
            'positions' => SasPosition::cases(),
            'recent' => $audit->latest(8),
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/new', name: 'admin_user_new', methods: ['GET', 'POST'])]
    public function create(Request $request, #[CurrentUser] User $actor): Response
    {
        $data = new SasAccountData();
        $adoptable = $request->request->has('sas_account') && isset($request->request->all('sas_account')['adoptExisting']);
        $form = $this->createForm(SasAccountType::class, $data, ['adoptable' => $adoptable]);
        $form->handleRequest($request);
        $submitted = $form->isSubmitted();
        if ($submitted && $form->isValid()) {
            try {
                $result = $this->accounts->create($data, $actor);
                if (null !== $result['password']) {
                    $this->addFlash(self::CREDENTIALS_FLASH, $result['password']);
                }
                $this->addFlash('success', 'Account created. It opens the '.$data->unit->getName().' workspace.');

                return $this->redirectToRoute('admin_user_show', ['id' => $result['user']->getId()], Response::HTTP_SEE_OTHER);
            } catch (AccountChangeRejected $rejected) {
                if ($rejected->adoptable && !$adoptable) {
                    // Show the "bring this account into SAS" option, keeping what was typed.
                    $form = $this->createForm(SasAccountType::class, $data, ['adoptable' => true]);
                }
                $form->addError(new FormError($rejected->getMessage()));
            }
        }

        return $this->render('admin/users/form.html.twig', ['form' => $form, 'account' => null], new Response(status: $submitted ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{id}', name: 'admin_user_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id, Request $request, AccountAuditLogRepository $audit): Response
    {
        $account = $this->load($id);
        $held = $this->positions->describe($account);

        return $this->render('admin/users/show.html.twig', [
            'account' => $account,
            'position' => $held['position'],
            'unit' => $held['unit'],
            'category' => SasAccountDirectory::categoryOf($account),
            'officeAccount' => $this->accounts->isOfficeAccount($account),
            'canDelete' => $this->accounts->canDelete($account),
            'history' => $audit->forTarget($account->getId()),
            'credentials' => $request->getSession()->getFlashBag()->get(self::CREDENTIALS_FLASH)[0] ?? null,
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/{id}/edit', name: 'admin_user_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request, #[CurrentUser] User $actor): Response
    {
        $account = $this->load($id);
        if ($this->accounts->isOfficeAccount($account)) {
            $this->addFlash('error', 'The shared VPSAS office account is managed from its own profile page.');

            return $this->redirectToRoute('admin_user_show', ['id' => $id]);
        }
        if (!$account->isSas()) {
            return $this->editRegistered($account, $request, $actor);
        }
        $held = $this->positions->describe($account);
        $data = SasAccountData::fromUser($account, $held['position'], $held['unit']);
        $form = $this->createForm(SasAccountType::class, $data, ['editing' => true]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->accounts->update($account, $data, $actor);
                $this->addFlash('success', 'Account updated.');

                return $this->redirectToRoute('admin_user_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            } catch (AccountChangeRejected $rejected) {
                $form->addError(new FormError($rejected->getMessage()));
            }
        }

        return $this->render('admin/users/form.html.twig', ['form' => $form, 'account' => $account], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{id}/status', name: 'admin_user_status', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function status(int $id, Request $request, #[CurrentUser] User $actor): Response
    {
        $account = $this->load($id);
        $this->assertToken($request, 'account-status-'.$id);
        $status = AccountStatus::tryFrom((string) $request->request->get('status'));
        if (null === $status) {
            throw $this->createNotFoundException();
        }

        return $this->attempt(fn () => $this->accounts->changeStatus($account, $status, (string) $request->request->get('reason', ''), $actor), 'Account is now '.strtolower($status->label()).'.', $id);
    }

    #[Route('/{id}/reset-password', name: 'admin_user_reset_password', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function resetPassword(int $id, Request $request, #[CurrentUser] User $actor): Response
    {
        $account = $this->load($id);
        $this->assertToken($request, 'account-reset-'.$id);

        return $this->attempt(function () use ($account, $actor): void {
            $this->addFlash(self::CREDENTIALS_FLASH, $this->accounts->resetPassword($account, $actor));
        }, 'Password reset. Give the person the temporary password below.', $id);
    }

    #[Route('/{id}/delete', name: 'admin_user_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(int $id, Request $request, #[CurrentUser] User $actor): Response
    {
        $account = $this->load($id);
        $this->assertToken($request, 'account-delete-'.$id);
        $category = SasAccountDirectory::categoryOf($account);
        try {
            $this->accounts->delete($account, $actor);
        } catch (AccountChangeRejected $rejected) {
            $this->addFlash('error', $rejected->getMessage());

            return $this->redirectToRoute('admin_user_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        }
        $this->addFlash('success', 'The unused account was deleted.');

        return $this->redirectToRoute('admin_users', 'sas' === $category ? [] : ['category' => $category], Response::HTTP_SEE_OTHER);
    }

    /** Staff outside SAS and students: only their details are corrected here, never their roles. */
    private function editRegistered(User $account, Request $request, User $actor): Response
    {
        if ($account->getId() === $actor->getId()) {
            return $this->redirectToRoute('admin_user_show', ['id' => $account->getId()]);
        }
        $data = RegisteredAccountData::fromUser($account);
        $form = $this->createForm(RegisteredAccountType::class, $data, ['student' => null !== $account->getStudentProfile()]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->accounts->updateRegistered($account, $data, $actor);
                $this->addFlash('success', 'Account updated.');

                return $this->redirectToRoute('admin_user_show', ['id' => $account->getId()], Response::HTTP_SEE_OTHER);
            } catch (AccountChangeRejected $rejected) {
                $form->addError(new FormError($rejected->getMessage()));
            }
        }

        return $this->render('admin/users/registered_form.html.twig', ['form' => $form, 'account' => $account], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function attempt(callable $change, string $success, int $id): Response
    {
        try {
            $change();
            $this->addFlash('success', $success);
        } catch (AccountChangeRejected $rejected) {
            $this->addFlash('error', $rejected->getMessage());
        }

        return $this->redirectToRoute('admin_user_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** Any account except a missing one: SAS staff, staff outside SAS and students. */
    private function load(int $id): User
    {
        $account = $this->users->find($id);
        if (!$account instanceof User) {
            throw $this->createNotFoundException();
        }

        return $account;
    }

    private function assertToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid form token.');
        }
    }
}
