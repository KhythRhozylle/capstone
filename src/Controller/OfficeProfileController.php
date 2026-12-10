<?php

namespace App\Controller;

use App\Dto\ActivityQuery;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use App\Entity\User;
use App\Enum\OfficeProfile;
use App\Form\OfficeProfileDetailsType;
use App\Form\OfficeProfilePhotoType;
use App\Twig\OfficeProfileExtension;
use App\Form\OfficeProfileSwitchType;
use App\Service\ActivityLogs;
use App\Service\OfficeProfileContext;
use App\Service\OfficeProfilePhotoStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/vpsas/profile')]
#[IsGranted('ROLE_VPSAS')]
class OfficeProfileController extends AbstractController
{
    public function __construct(private readonly OfficeProfileContext $profiles)
    {
    }

    #[Route('', name: 'vpsas_profile', methods: ['GET', 'POST'])]
    public function profile(Request $request, #[CurrentUser] User $user, OfficeProfilePhotoStorage $photos): Response
    {
        $this->denyAccessUnlessGrantedAccount($user);
        $profile = $this->profiles->current($user);
        $form = $this->createForm(OfficeProfilePhotoType::class, null, ['action' => $this->generateUrl('vpsas_profile'), 'csrf_token_id' => 'office_photo_'.$user->getId().'_'.$profile->value]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $photos->store($user, $profile, $form->get('photo')->getData());
                $this->addFlash('success', 'Profile photo updated for '.$profile->label().'.');

                return $this->redirectToRoute('vpsas_profile', status: Response::HTTP_SEE_OTHER);
            } catch (FileException) {
                $form->addError(new FormError('The photo could not be saved. Please try again.'));
            }
        }

        return $this->renderProfile($request, $user, $profile, $form, null, $form->isSubmitted() ? 422 : 200);
    }

    #[Route('/details', name: 'vpsas_profile_details', methods: ['POST'])]
    public function details(Request $request, #[CurrentUser] User $user, EntityManagerInterface $manager): Response
    {
        $this->denyAccessUnlessGrantedAccount($user);
        $profile = $this->profiles->current($user);
        $form = $this->detailsForm($user, $profile);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $user->setProfileDetails($profile->value, trim($data['name']), trim($data['email']), trim($data['phone']));
            $manager->flush();
            $this->addFlash('success', 'Profile details updated.');

            return $this->redirectToRoute('vpsas_profile', status: Response::HTTP_SEE_OTHER);
        }

        return $this->renderProfile($request, $user, $profile, null, $form, 422);
    }

    #[Route('/switch', name: 'vpsas_profile_switch', methods: ['POST'])]
    public function switch(Request $request, #[CurrentUser] User $user): Response
    {
        $this->denyAccessUnlessGrantedAccount($user);
        $form = $this->createForm(OfficeProfileSwitchType::class);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            throw $this->createAccessDeniedException('Invalid profile selection.');
        }
        $this->profiles->select($user, OfficeProfile::from($form->get('profile')->getData()));

        return $this->redirectToRoute('vpsas_profile', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/activity', name: 'vpsas_profile_activity', methods: ['GET'])]
    public function activity(Request $request, #[CurrentUser] User $user, ActivityLogs $logs, #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] ActivityQuery $query = new ActivityQuery()): Response
    {
        $this->denyAccessUnlessGrantedAccount($user);
        // One list of everything this account may see: its own actions, the VPSAS office's documents and, for
        // administrators, user management and security events.
        $result = $logs->combined($user, $query->page);
        $data = ['activities' => $result['items'], 'page' => $result['page'], 'pages' => $result['pages']];
        if ('office-profile-panel' === $request->headers->get('Turbo-Frame')) {
            return $this->render('vpsas/_profile_activity_frame.html.twig', $data);
        }

        return $this->render('vpsas/profile_activity.html.twig', $data, new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/menu', name: 'vpsas_profile_menu', methods: ['GET'])]
    public function menu(#[CurrentUser] User $user): Response
    {
        $this->denyAccessUnlessGrantedAccount($user);

        return $this->render('vpsas/_profile_menu_frame.html.twig');
    }

    private function detailsForm(User $user, OfficeProfile $profile): \Symfony\Component\Form\FormInterface
    {
        return $this->createForm(OfficeProfileDetailsType::class, OfficeProfileExtension::details($user, $profile), ['action' => $this->generateUrl('vpsas_profile_details'), 'csrf_token_id' => 'office_details_'.$user->getId().'_'.$profile->value]);
    }

    private function renderProfile(Request $request, User $user, OfficeProfile $profile, ?\Symfony\Component\Form\FormInterface $photoForm, ?\Symfony\Component\Form\FormInterface $detailsForm, int $status): Response
    {
        $photoForm ??= $this->createForm(OfficeProfilePhotoType::class, null, ['action' => $this->generateUrl('vpsas_profile'), 'csrf_token_id' => 'office_photo_'.$user->getId().'_'.$profile->value]);
        $detailsForm ??= $this->detailsForm($user, $profile);

        return $this->render('office-profile-panel' === $request->headers->get('Turbo-Frame') ? 'vpsas/_profile_frame.html.twig' : 'vpsas/profile.html.twig', ['form' => $photoForm, 'details_form' => $detailsForm, 'selected' => $profile], new Response(status: $status));
    }

    private function denyAccessUnlessGrantedAccount(User $user): void
    {
        if (!$this->profiles->supports($user)) {
            throw $this->createAccessDeniedException();
        }
    }
}
