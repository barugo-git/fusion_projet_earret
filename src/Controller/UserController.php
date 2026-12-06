<?php

namespace App\Controller;

use App\Entity\User;
use App\Form\AccountType;
use Infobip\Configuration;
use Infobip\Api\SendSmsApi;
use App\Entity\PasswordUpdate;
use App\Form\PasswordUpdateType;
use App\Form\UpdateUserFormType;
use Infobip\Model\SmsDestination;
use Symfony\Component\Mime\Email;
use App\Form\RegistrationFormType;
use App\Repository\UserRepository;
use Symfony\Component\Mime\Address;
use App\Form\PasswordUpdateUserType;
use Infobip\Model\SmsTextualMessage;
use App\Entity\PasswordUpdateProfile;
use Symfony\Component\Form\FormError;
use Doctrine\ORM\EntityManagerInterface;
use Infobip\Model\SmsAdvancedTextualRequest;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Encoder\UserPasswordEncoderInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;


#[Route(path: '/users')]
class UserController extends AbstractController
{
    /** Durée de validité du lien de définition du mot de passe envoyé à la création du compte (72 heures). */
    private const DUREE_LIEN_CREATION = 259200;

    #[Route(path: '/', name: 'app_admin_user', methods: ['POST', 'GET'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function index(UserRepository $userRepository): Response
    {

        return $this->render('user/index-user1.html.twig', [
            'users' => $userRepository->findAll(),
            'pagetitle' => 'Liste',
            'title' => 'Utilisateurs',

        ]);
    }

    #[Route(path: '/nouveau', name: 'app_admin_user_new', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function new(Request $request, MailerInterface $mailer, UserPasswordHasherInterface $userPasswordHasher, EntityManagerInterface $entityManager, ResetPasswordHelperInterface $resetPasswordHelper)
    {

        $user = new User();
        $form = $this->createForm(RegistrationFormType::class, $user, ['avec_mot_de_passe' => false]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Aucun mot de passe ne circule par courriel : le compte reçoit un mot de passe aléatoire que personne ne
            // connaît, et l'utilisateur définit le sien avec le lien à usage unique du courriel de bienvenue.
            $user->setPassword($userPasswordHasher->hashPassword($user, bin2hex(random_bytes(32))));

            $entityManager->persist($user);
            $entityManager->flush();

            $jeton = $resetPasswordHelper->generateResetToken($user, self::DUREE_LIEN_CREATION);

            $email = (new TemplatedEmail())
                ->from(new Address($this->getParameter('app.mail_expediteur'), 'Cour suprême — e-Arrêt'))
                ->to(new Address($user->getEmail()))
                ->subject('Création de votre compte e-Arrêt')
                ->priority(Email::PRIORITY_HIGH)
                ->htmlTemplate('mailer/index.html.twig')
                ->context([
                    'user' => $user,
                    'lien_mot_de_passe' => $this->generateUrl('app_reset_password', ['token' => $jeton->getToken()], UrlGeneratorInterface::ABSOLUTE_URL),
                    'expiration' => $jeton->getExpiresAt(),
                    'lien_login' => $this->generateUrl('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL),
                ]);

            $mailer->send($email);

            $this->addFlash(
                'success',
                "Le compte a été créé. L'utilisateur a reçu par courriel un lien pour définir son mot de passe."
            );

            return $this->redirectToRoute('app_admin_user');
        }

        return $this->render('user/new-user1.html.twig', [
            'pagetitle' => 'Liste',
            'title' => 'Utilisateurs',
            'registrationForm' => $form->createView(),
        ]);
    }

    #[Route(path: '/{id}/edit', name: 'app_user_edit', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function edit(Request $request, User $user, UserRepository $userRepository, UserPasswordHasherInterface $userPasswordHasher, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createForm(UpdateUserFormType::class, $user);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $user = $userRepository->findOneBy([
                'id' => $user->getId()
            ]);

            $entityManager->persist($user);
            $entityManager->flush();

            return $this->redirectToRoute('app_admin_user');
        }
        return $this->render('user/edit-user.html.twig', [
            'user' => $user,
            'pagetitle' => 'Liste',
            'title' => 'Utilisateurs',
            'registrationForm' => $form->createView(),
        ]);
    }

    #[Route(path: '/{id}/account/password-update', name: 'reset_password_by_admin')]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function updatePassword(Request $request, User $user, UserRepository $userRepository, UserPasswordHasherInterface $encoder, EntityManagerInterface $manager): Response
    {
        $passwordUpdate = new PasswordUpdate();
        $user = $userRepository->findOneBy([
            'id' => $user->getId()
        ]);

        $form = $this->createForm(PasswordUpdateType::class, $passwordUpdate);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $newPassword = $passwordUpdate->getNewPassword();
            $hash = $encoder->hashPassword($user, $newPassword);
            $user->setPassword($hash);

            $manager->persist($user);
            $manager->flush();

            $this->addFlash(
                'success',
                "Le mot de passe de " . $user->getFullName() . " a bien été réinitialisé !"
            );

            return $this->redirectToRoute('app_admin_user');
        }

        return $this->render('user/password.html.twig', [
            'form' => $form->createView(),
            'user' => $user
        ]);
    }

    #[Route(path: '/account/password-update/by-user', name: 'account_password_user')]
    #[IsGranted('ROLE_USER')]
    public function updatePasswordByUser(Request $request, UserPasswordHasherInterface $encoder, EntityManagerInterface $manager): Response
    {
        $passwordUpdate = new PasswordUpdateProfile();
        $user = $this->getUser();

        $form = $this->createForm(PasswordUpdateUserType::class, $passwordUpdate);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!password_verify($passwordUpdate->getOldPassword(), $user->getPassword())) {
                $form->get('oldPassword')->addError(new FormError("Le mot de passe que vous avez tapé n'est pas votre mot de passe actuel !"));
            } else {
                $newPassword = $passwordUpdate->getNewPassword();
                $hash = $encoder->hashPassword($user, $newPassword);
                $user->setPassword($hash);

                $manager->persist($user);
                $manager->flush();

                $this->addFlash(
                    'success',
                    "Votre mot de passe a bien été modifié !"
                );

                return $this->redirectToRoute('app_login');
            }
        }

        return $this->render('user/pages-profile-settings.html.twig', [
            'form' => $form->createView(),
            'user' => $user
        ]);
    }

    #[Route(path: '/account/profile-update', name: 'account_profile_update_by_user')]
    #[IsGranted('ROLE_USER')]
    public function profile(Request $request, EntityManagerInterface $manager): Response
    {
        $user = $this->getUser();

        $form = $this->createForm(AccountType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $manager->persist($user);
            $manager->flush();
            $this->addFlash(
                'success',
                "Les données du profil ont été enregistrées avec succès !"
            );

            return $this->redirectToRoute('app_login');
        }

        return $this->render('user/update-profile.html.twig', [
            'form' => $form->createView(),
            'user' => $user
        ]);
    }

    #[Route(path: '/u/mise-a-jour-password', name: 'account_profile_update_password')]
    #[IsGranted('ROLE_USER')]
    public function udpatePassword(Request $request, EntityManagerInterface $manager, UserPasswordHasherInterface $encoder): Response
    {
        $passwordUpdate = new PasswordUpdateProfile();
        $user = $this->getUser();

        $form = $this->createForm(PasswordUpdateUserType::class, $passwordUpdate);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!password_verify($passwordUpdate->getOldPassword(), $user->getPassword())) {
                $form->get('oldPassword')->addError(new FormError("Le mot de passe que vous avez tapé n'est pas votre mot de passe actuel !"));
            } else {
                $newPassword = $passwordUpdate->getNewPassword();
                $hash = $encoder->hashPassword($user, $newPassword);
                $user->setPassword($hash);
                $user->setPasswordChangeRequired(false);

                $manager->persist($user);
                $manager->flush();

                $this->addFlash(
                    'success',
                    "Votre mot de passe a bien été modifié !"
                );

                return $this->redirectToRoute('app_login');
            }
        }

        return $this->render('security/maj_pwd.html.twig', [
            'form' => $form->createView(),
            'user' => $user
        ]);
    }
}
