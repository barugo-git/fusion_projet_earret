<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Dossier;
use App\Entity\Pieces;
use App\Form\ContactType;
use App\Form\DossierDefendeurFromType;
use App\Form\DossierFrontType;
use App\Form\DossierRequerantType;
use App\Repository\ArrondissementRepository;
use App\Repository\DossierRepository;
use App\Repository\PartieRepository;
use App\Security\AccesPartie;
use App\Repository\RepresentantRepository;
use App\Service\CodeGenerator;
use App\Service\EnvoiCodeSuivi;
use App\Service\FileUploader;
use App\Service\MailService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class FrontController extends AbstractController
{
    #[Route(path: '/', name: 'app_index_front', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('front/index.html.twig');
    }

    #[Route(path: 'depot-recours/mes-informations', name: 'front_requerant')]
    public function etapeRequerant(
        SessionInterface $session,
        Request $request,
        DossierRepository $dossierRepository,
        ArrondissementRepository $arrondissementRepository,
        RepresentantRepository $representantRepository,
        PartieRepository $requerantRepository
    ): Response {
        $dossier = new Dossier();
        $form = $this->createForm(DossierRequerantType::class, $dossier, [
            'action' => $this->generateUrl('front_requerant'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $localite_requerant_id = $request->request->get('localite_requerent');
            $localite_requerant = $arrondissementRepository->find($localite_requerant_id);
            $dossier->getRequerant()->setLocalite($localite_requerant);
            $dossier->getRequerant()->setStatus('REQUERANT');

            $type = $form->get('requerant')->get('type')->getData();
            if ($type == 'moral') {
                if ($form->get('requerant')->get('representants1')) {
                    $data_represantant = $form->get('requerant')->get('representants1')->getData();
                    if ($data_represantant) {
                        $data_represantant->setPartie($dossier->getRequerant());
                        $representantRepository->add($data_represantant, true);
                    }
                }
            }
            $dossierRepository->add($dossier, true);
            $session->set('_dossier', $dossier->getId());
            return $this->redirectToRoute('defendeur', [], Response::HTTP_SEE_OTHER);
        }

        if ($request->isXmlHttpRequest()) {
            return $this->render('meetup/_subform.html.twig', [
                'form' => $form->createView(),
            ]);
        }

        return $this->render('front/recours/requerant.html.twig', [
            'dossier' => $dossier,
            'form' => $form,
        ]);
    }

    #[Route(path: 'depot-recours/infos-defendeur', name: 'defendeur')]
    public function etapeDefendeur(SessionInterface $session, Request $request, DossierRepository $dossierRepository): Response
    {
        $dossier_id = $session->get('_dossier');

        if (!$dossier_id) {
            return $this->redirectToRoute('front_requerant');
        }

        $dossier = $dossierRepository->find($dossier_id);
        if (!$dossier) {
            return $this->redirectToRoute('front_requerant');
        }

        $form = $this->createForm(DossierDefendeurFromType::class, $dossier, [
            'action' => $this->generateUrl('defendeur'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $dossier->getDefendeur()->setStatus('DEFENDEUR');
            $dossierRepository->add($dossier, true);
            return $this->redirectToRoute('front_recours', [], Response::HTTP_SEE_OTHER);
        }

        if ($request->isXmlHttpRequest()) {
            return $this->render('meetup/_subform.html.twig', [
                'form' => $form->createView(),
            ]);
        }

        return $this->render('front/recours/defendeur.html.twig', [
            'dossier' => $dossier,
            'form' => $form,
        ]);
    }

    #[Route(path: 'depot-recours/details-du-recours', name: 'front_recours')]
    public function etapeDossier(
        SessionInterface $session,
        Request $request,
        DossierRepository $dossierRepository,
        FileUploader $fileUploader,
        CodeGenerator $codeGenerator,
        MailService $mailService,
        EnvoiCodeSuivi $envoiCodeSuivi
    ): Response {
        $dossier_id = $session->get('_dossier');

        if (!$dossier_id) {
            return $this->redirectToRoute('defendeur');
        }

        $dossier = $dossierRepository->find($dossier_id);
        if (!$dossier) {
            return $this->redirectToRoute('defendeur');
        }

        $form = $this->createForm(DossierFrontType::class, $dossier);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($form->get('pieces')) {
                foreach ($form->get('pieces')->all() as $pieceitem) {
                    $piece = $pieceitem->getData();
                    $image = $pieceitem->get('document')->getData();
                    $fichier = $fileUploader->upload($image, null, 'piecesJointes');
                    $piece->setUrl($fichier);
                    $piece->setDossier($dossier);
                }
            }

            // Code facile à dicter, unique parmi les codes des requérants et des défendeurs.
            $codeSuivi = $dossierRepository->genererCodeSuivi($codeGenerator);

            $dossier->setCodeSuivi($codeSuivi);
            $dossier->setCreatedBy(null);
            $dossier->setEtatDossier('NOUVEAU');
            $dossier->setExterne(true);
            $dossier->setDateEnregistrement(new \DateTime());
            $dossierRepository->add($dossier, true);

            // Code de suivi : au requérant et à ses avocats choisis dans l'annuaire du barreau.
            $envoiCodeSuivi->envoyerAuRequerant($dossier);

            $sujet = 'Recours déposé sur la plateforme';
            $mail = 'juridiction@coursupreme.bj';
            $context = [
                'requerent' => $dossier->getRequerant()->getPrenoms() . ' ' . $dossier->getRequerant()->getNom(),
                'lien' => $this->generateUrl('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ];
            $mailService->sendEmail($mail, $sujet, 'notifications.html.twig', $context);

            return $this->redirectToRoute('front_recapt', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('front/recours/dossier.html.twig', [
            'dossier' => $dossier,
            'form' => $form,
        ]);
    }

    #[Route(path: 'depot-recours/recap', name: 'front_recapt')]
    public function recaputilatif(SessionInterface $session, DossierRepository $dossierRepository): Response
    {
        $dossier_id = $session->get('_dossier');

        if (!$dossier_id) {
            return $this->redirectToRoute('app_index_front');
        }

        $dossier = $dossierRepository->find($dossier_id);
        if ($dossier) {
            $session->remove('_dossier');
        }

        return $this->render('front/recours/resume.html.twig', [
            'dossier' => $dossier,
        ]);
    }

    #[Route(path: 'depot-recours/status', name: 'front_recours_status')]
    public function verifierStatus(Request $request, DossierRepository $dossierRepository, AccesPartie $accesPartie): Response
    {
        $form = $this->createFormBuilder()
            ->add('identifiant', TextType::class, [
                'label' => 'Saisissez votre code de suivi',
                'attr' => [
                    'placeholder' => 'Entrez votre code de suivi (requérant ou défendeur)',
                ],
            ])
            ->getForm();

        $form->handleRequest($request);
        $dossier = null;
        $statut = '';
        $qualite = null;

        // Retour depuis une page de dépôt : le dossier déjà ouvert par code dans cette session est réaffiché.
        if (!$form->isSubmitted() && $request->query->get('dossier')) {
            $dossier = $dossierRepository->find($request->query->get('dossier'));
            $qualite = $dossier ? $accesPartie->qualite($dossier) : null;
            if (!$qualite) {
                $dossier = null;
            } else {
                $statut = $dossier->getStatut();
            }
        }

        if ($form->isSubmitted() && $form->isValid()) {
            // Le code de suivi seul ouvre le dossier : la référence est publique (rôle d'audience, arrêts).
            $identifiant = trim((string) $form->get('identifiant')->getData());

            if ($accesPartie->tropDEssais()) {
                $statut = 'Trop de codes erronés. Réessayez dans un quart d\'heure.';
            } else {
                // Code du requérant ou du défendeur : la qualité détermine les actions proposées.
                [$dossier, $qualite] = $dossierRepository->trouverParCodeSuivi($identifiant) ?? [null, null];

                if ($dossier) {
                    $accesPartie->ouvrir($dossier, $qualite);
                    $statut = $dossier->getStatut();
                } else {
                    $accesPartie->noterEchec();
                    $statut = 'Aucun dossier trouvé avec ce code de suivi.';
                }
            }
        }

        return $this->render('front/status/verification_status.html.twig', [
            'form' => $form->createView(),
            'status' => $statut,
            'dossier' => $dossier,
            'qualite' => $qualite,
        ]);
    }

    /**
     * Dépôt en ligne, par le requérant ou le défendeur (ou son avocat), des observations sur les
     * conclusions du Parquet général, dans les 30 jours de leur communication (manuel 4.3).
     */
    #[Route(path: 'depot-recours/observations/{id}', name: 'front_observations', methods: ['GET', 'POST'])]
    public function deposerObservations(
        Request $request,
        Dossier $dossier,
        AccesPartie $accesPartie,
        FileUploader $fileUploader,
        EntityManagerInterface $em,
        MailService $mailService,
        LoggerInterface $logger,
    ): Response {
        $qualite = $accesPartie->qualite($dossier);
        if (!$qualite) {
            $this->addFlash('error', 'Saisissez votre code de suivi pour accéder à votre dossier.');
            return $this->redirectToRoute('front_recours_status');
        }

        $refus = match (true) {
            !$dossier->getCommunicationConclusions() => 'Les conclusions du Parquet général ne vous ont pas encore été communiquées.',
            $dossier->getObservations($qualite) !== null => 'Vos observations ont déjà été déposées.',
            $dossier->isDelaiObservationsEcoule() => 'Le délai de dépôt des observations a expiré le ' . $dossier->getDateLimiteObservations()->format('d/m/Y') . '.',
            default => null,
        };
        if ($refus) {
            $this->addFlash('error', $refus);
            return $this->redirectToRoute('front_recours_status', ['dossier' => $dossier->getId()]);
        }

        $form = $this->createFormBuilder()
            ->add('document', FileType::class, [
                'label' => 'Vos observations (fichier PDF, 10 Mo au plus)',
                'constraints' => [
                    new NotNull(message: 'Joignez vos observations.'),
                    new File(maxSize: '10M', mimeTypes: ['application/pdf'], mimeTypesMessage: 'Le fichier doit être au format PDF.'),
                ],
            ])
            ->add('commentaire', TextareaType::class, [
                'label' => 'Message au greffe (facultatif)',
                'required' => false,
                'attr' => ['rows' => 3],
            ])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $piece = (new Pieces())
                ->setDossier($dossier)
                ->setNaturePiece(Dossier::NATURE_OBSERVATIONS[$qualite])
                ->setDescriptionPiece($form->get('commentaire')->getData())
                ->setCreatedAt(new \DateTimeImmutable())
                ->setUrl($fileUploader->upload($form->get('document')->getData(), $dossier->getReferenceDossier(), 'piecesJointes'));
            $dossier->addPiecesDoc($piece);
            $em->persist($piece);
            $em->flush();

            // Le rapporteur et le greffier du dossier sont prévenus ; un échec d'envoi ne bloque pas le dépôt.
            $partie = $qualite === AccesPartie::REQUERANT ? 'du requérant' : 'du défendeur';
            foreach ($dossier->getUserDossiers() as $membre) {
                if (!in_array($membre->getProfil(), ['CONSEILLER RAPPORTEUR', 'GREFFIER'], true) || !$membre->getUser()) {
                    continue;
                }
                try {
                    $mailService->sendEmail($membre->getUser()->getUserIdentifier(), 'Observations déposées — dossier ' . $dossier->getReferenceDossier(), 'notification_simple.html.twig', [
                        'titre' => 'Observations ' . $partie . ' déposées',
                        'destinataire' => $membre->getUser()->getUserInformations(),
                        'lignes' => [
                            'Les observations ' . $partie . ' sur les conclusions du Parquet général ont été déposées en ligne dans le dossier ' . $dossier->getReferenceDossier() . '.',
                            'Elles figurent parmi les pièces du dossier.',
                        ],
                        'lien' => $this->generateUrl('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL),
                    ]);
                } catch (\Throwable $e) {
                    $logger->error('Avis de dépôt des observations non envoyé', ['dossier' => (string) $dossier->getId(), 'exception' => $e]);
                }
            }

            $this->addFlash('success', 'Vos observations ont bien été déposées.');
            return $this->redirectToRoute('front_recours_status', ['dossier' => $dossier->getId()]);
        }

        return $this->render('front/status/observations.html.twig', [
            'dossier' => $dossier,
            'qualite' => $qualite,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/nous-contacter', name: 'app_contacter')]
    public function contact(Request $request, MailerInterface $mailer): Response
    {
        // Le résultat du calcul reste côté serveur : l'ancien champ caché le donnait au navigateur.
        $session = $request->getSession();
        $form = $this->createForm(ContactType::class, null, [
            'captcha_question' => $session->get('contact_captcha_question', 'Résultat du calcul'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $attendu = $session->get('contact_captcha');
            $session->remove('contact_captcha');

            if (null === $attendu || trim((string) $form->get('captcha')->getData()) !== (string) $attendu) {
                $this->addFlash('danger', 'Le résultat du calcul est incorrect. Veuillez réessayer.');

                return $this->redirectToRoute('app_contacter');
            }

            $contactData = $form->getData();
            $e = static fn (string $valeur): string => htmlspecialchars($valeur, ENT_QUOTES, 'UTF-8');
            // Expéditeur fixe (adresse de la Cour) : l'adresse du visiteur sert seulement de réponse.
            $email = (new Email())
                ->from(new Address('juridiction@coursupreme.bj', 'Plateforme e-Arrêt'))
                ->replyTo(new Address($contactData['email'], $contactData['name']))
                ->to('juridiction@coursupreme.bj')
                ->subject('[e-Arrêt] ' . $contactData['subject'])
                ->text(sprintf("Message envoyé depuis la plateforme e-Arrêt.\n\nNom : %s\nEmail : %s\n\n%s", $contactData['name'], $contactData['email'], $contactData['message']))
                ->html('
                    <p>Message envoyé depuis la plateforme e-Arrêt.</p>
                    <ul>
                        <li><strong>Nom :</strong> ' . $e($contactData['name']) . '</li>
                        <li><strong>Email :</strong> ' . $e($contactData['email']) . '</li>
                    </ul>
                    <p><strong>Message :</strong></p>
                    <p>' . nl2br($e($contactData['message'])) . '</p>
                ');

            $mailer->send($email);

            $this->addFlash('success', 'Votre message a été envoyé au greffe de la Cour suprême.');

            return $this->redirectToRoute('app_contacter');
        }

        // Nouveau calcul à chaque affichage ; la question est reprise à l'envoi pour libeller le champ.
        $a = random_int(1, 10);
        $b = random_int(1, 10);
        $session->set('contact_captcha', $a + $b);
        $session->set('contact_captcha_question', sprintf('Combien font %d + %d ?', $a, $b));
        if (!$form->isSubmitted()) {
            $form = $this->createForm(ContactType::class, null, ['captcha_question' => sprintf('Combien font %d + %d ?', $a, $b)]);
        } else {
            // Formulaire invalide : on garde les saisies et on pose la nouvelle question.
            $vue = $form->createView();
            $vue['captcha']->vars['label'] = sprintf('Combien font %d + %d ?', $a, $b);
            $vue['captcha']->vars['value'] = '';

            return $this->render('front/contact.html.twig', ['contactForm' => $vue]);
        }

        return $this->render('front/contact.html.twig', [
            'contactForm' => $form->createView(),
        ]);
    }
}
