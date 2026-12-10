<?php

namespace App\Controller;

use App\Entity\AccountAuditLog;
use App\Entity\User;
use App\Form\ChangePasswordType;
use App\Service\AccountAudit;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Lets a signed-in user set a new password; accounts on a temporary password are sent here first. */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class AccountPasswordController extends AbstractController
{
    #[Route('/account/password', name: 'account_password', methods: ['GET', 'POST'])]
    public function change(Request $request, #[CurrentUser] User $user, UserPasswordHasherInterface $hasher, EntityManagerInterface $manager, AccountAudit $audit): Response
    {
        $temporary = $user->mustChangePassword();
        $form = $this->createForm(ChangePasswordType::class, null, ['temporary' => $temporary]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $new = (string) $form->get('newPassword')->getData();
            if ($hasher->isPasswordValid($user, $new)) {
                $form->get('newPassword')->get('first')->addError(new \Symfony\Component\Form\FormError('Choose a password different from the current one.'));
            } else {
                $manager->wrapInTransaction(function () use ($user, $hasher, $new, $temporary, $audit, $manager): void {
                    $user->setPassword($hasher->hashPassword($user, $new));
                    $user->setMustChangePassword(false);
                    // SAS accounts always; others when replacing a temporary password an administrator issued.
                    if ($user->isSas() || $temporary) {
                        $audit->record(AccountAuditLog::PASSWORD_CHANGED, $user, $temporary ? 'Temporary password replaced at sign-in.' : 'Password changed by the account holder.', [], $user);
                    }
                    $manager->flush();
                });
                $this->addFlash('success', 'Your password has been changed.');

                return $this->redirectToRoute('app_home', status: Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('security/change_password.html.twig', ['form' => $form, 'temporary' => $temporary], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
