<?php

namespace App\Controller;

use App\Entity\Arrets;
use App\Entity\Audience;
use App\Entity\DeliberationDossiers;
use App\Entity\Dossier;
use App\Entity\DossierPiecesJointes;
use App\Entity\MesuresInstructions;
use App\Entity\Mouvement;
use App\Entity\ReponseMesuresInstructions;
use App\Entity\User;
use App\Form\ArretResumeType;
use App\Form\AudienceType;
use App\Form\CalendrierType;
use App\Form\ClotureDossierType;
use App\Form\ConsignationDossierType;
use App\Form\DeliberationDossiersType;
use App\Form\DossierEditType;
use App\Form\DossierFrontType;
use App\Form\DossierRequerantType;
use App\Form\DossierType;
use App\Form\MemoireAmpliatifDossierType;
use App\Form\MemoireEnDefenseDossierType;
use App\Form\MesuresInstructionsType;
use App\Form\MouvementType;
use App\Form\MouvementUpdateType;
use App\Form\OuvertureDossierType;
use App\Form\ReponseMesureType;
use App\Repository\ArrondissementRepository;
use App\Repository\AudienceRepository;
use App\Repository\DeliberationDossiersRepository;
use App\Repository\DossierRepository;
use App\Repository\MesuresInstructionsRepository;
use App\Repository\PartieRepository;
use App\Repository\ReponseMesuresInstructionsRepository;
use App\Repository\RepresentantRepository;
use App\Repository\StatutRepository;
use App\Repository\ArretsRepository;
use App\Service\CodeGenerator;
use App\Security\AccesPartie;
use App\Service\FileUploader;
use App\Service\MailService;
use App\Service\MesuresDesParties;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\FormInterface;
use Infobip\Api\SendSmsApi;
use Infobip\Configuration;
use Infobip\Model\SmsAdvancedTextualRequest;
use Infobip\Model\SmsDestination;
use Infobip\Model\SmsTextualMessage;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use function Symfony\Component\Mime\from;

// Chaque action est réservée au greffe (greffier ou greffier en chef), sauf le dépôt des mémoires, fait aussi
// par les parties depuis la page de suivi : mémoire ampliatif (requérant), mémoire en défense (défendeur).
// Ces deux routes sont publiques dans security.yaml et contrôlées par AccesPartie.
#[Route(path: '/greffier/dossiers')]
class GreffierController extends AbstractController
{
    #[Route(path: '/list-recours', name: 'greffier_recours_list')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function index(DossierRepository $dossierRepository): Response
    {
        return $this->render('greffe/liste-recours-by-greffier.html.twig', [
            'dossiers' => $dossierRepository->recoursAutoriseParGreffierChef($this->getUser())
        ]);
    }

    #[Route(path: '/recours-en-d-ouverture', name: 'greffier_en_d_ouverture')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function recoursEnOuverture(DossierRepository $dossierRepository): Response
    {
        $listRecours = $dossierRepository->recourstransfererParGreffierChef($this->getUser());
        return $this->render('greffe/liste-autorisation-greffe-chef.html.twig', [
            'dossiers' => $listRecours,
        ]);
    }

    #[Route(path: '/dossier-ouverture/{id}', name: 'greffier_dossier_open')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function ouvertureDossier(Request $request, Dossier $dossier, DossierRepository $dossierRepository): Response
    {
        $form = $this->createForm(OuvertureDossierType::class, $dossier);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $dossier->setEtatDossier('OUVERT');
            $dossier->setDateOuverture(new \DateTime());
            $dossierRepository->add($dossier, true);
            $this->addFlash('success', 'Le dossier à été ouvert avec sucés');
            return $this->redirectToRoute('greffier_dossier_open_list');
        }

        return $this->render('greffe/greffe_ouverture_dossier.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/liste-dossier-ouvert/', name: 'greffier_dossier_open_list')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function ListeDossierOuvert(DossierRepository $dossierRepository): Response
    {
        return $this->render('greffe/liste-autorisation-greffe.html.twig', [
            'dossiers' => $dossierRepository->listeDossierOuvertParGreffier($this->getUser()),
        ]);
    }

    #[Route(path: '/conclusion-parquet-pour-avis-parties/', name: 'greffier_dossier_conclusion_parquet')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function dossierConclusionParquet(DossierRepository $dossierRepository): Response
    {
        return $this->render('greffe/avis_parties.html.twig', [
            'dossiers' => $dossierRepository->listeDossierPourAvisParties($this->getUser()),
        ]);
    }

    #[Route(path: '/consignation/{id}', name: 'greffier_dossier_consignation')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function paiementConsigne(Request $request, Dossier $dossier, FileUploader $fileUploader, DossierRepository $dossierRepository): Response
    {
        $form = $this->createForm(ConsignationDossierType::class, $dossier);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($form->get('document')->getData()) {
                $image = $form->get('document')->getData();
                $fmane = $dossier->getReferenceDossier();
                $fichier = $fileUploader->upload($image, $fmane, 'piecesJointes');
                $dossier->setPreuveConsignationRequerant($fichier);
                $dossier->setDatePreuveConsignationRequerant(new DateTimeImmutable());
                $dossier->setRecuConsignation(true);
            }
            $dossierRepository->add($dossier, true);
            $user = $this->getUser();

            if ($user && in_array('ROLE_GREFFIER', $user->getRoles())) {
                return $this->redirectToRoute('greffier_dossier_open_list');
            } else {
                return $this->redirectToRoute('app_index_front');
            }
        }

        $templateParent = $this->getUser() ? 'base.html.twig' : 'front/status_base.html.twig';

        return $this->render('greffe/paiementConsignation.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
            'template_parent' => $templateParent,
        ]);
    }

    #[Route(path: '/memoire-ampliatif/{id}', name: 'greffier_dossier_memoire_ampliatif')]
    public function memoireAmpliatif(Request $request, Dossier $dossier, FileUploader $fileUploader, DossierRepository $dossierRepository, AccesPartie $accesPartie, MesuresDesParties $mesuresDesParties, LoggerInterface $logger): Response
    {
        // Page publique : réservée au greffe connecté ou au requérant qui a saisi son code de suivi.
        $greffe = $this->isGranted('ROLE_GREFFIER') || $this->isGranted('ROLE_GREFFIER_EN_CHEF');
        if (!$greffe && $accesPartie->qualite($dossier) !== AccesPartie::REQUERANT) {
            $this->addFlash('error', 'Saisissez votre code de suivi pour accéder à votre dossier.');
            return $this->redirectToRoute('front_recours_status');
        }

        $form = $this->createForm(MemoireAmpliatifDossierType::class, $dossier);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $uploadedFile = $form->get('document')->getData();
            if ($uploadedFile) {
                $fmane = $dossier->getReferenceEnregistrement();
                $fichier = $fileUploader->upload($uploadedFile, $fmane, 'piecesJointes');
                $dossier->setUrlMemoireAmpliatif($fichier);
            }

            $dossier->setMemoireAmpliatif(true);
            $dossier->setDateMemoireAmpliatif(new DateTimeImmutable());
            // La pièce demandée est déposée : la mesure est terminée, et le greffier averti si la partie l'a déposée en ligne.
            // Le mémoire est ensuite communiqué au défendeur, qui doit produire son mémoire en défense.
            $terminees = $mesuresDesParties->memoireDepose($dossier, !$greffe);
            $defense = $mesuresDesParties->prescrireLaDefense($dossier);
            $dossierRepository->add($dossier, true);
            $this->avertir($logger, $dossier, function () use ($mesuresDesParties, $dossier, $greffe, $terminees, $defense) {
                if (!$greffe && $terminees) {
                    $mesuresDesParties->avertirDuDepot($dossier, 'Mémoire ampliatif déposé', $dossier->getDateMemoireAmpliatif());
                }
                if ($defense) {
                    $mesuresDesParties->avertirDeLaMesure($defense);
                }
            });

            if ($greffe) {
                if ($defense) {
                    $this->addFlash('success', 'Mémoire ampliatif enregistré. La mesure « mémoire en défense » est prescrite au défendeur jusqu\'au ' . $defense->getTermineAt()->format('d/m/Y') . ' : communiquez-lui le mémoire et remettez-lui son code de suivi.');
                }
                return $this->redirectToRoute('greffier_dossier_open_list');
            }
            $this->addFlash('success', 'Votre document a bien été déposé.');
            return $this->redirectToRoute('front_recours_status', ['dossier' => $dossier->getId()]);
        }

        $templateParent = $this->getUser() ? 'base.html.twig' : 'front/status_base.html.twig';

        return $this->render('greffe/memoireAmpliatif.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
            'template_parent' => $templateParent,
        ]);
    }

    #[Route(path: '/memoire-en-defense/{id}', name: 'greffier_dossier_memoire_en_defense')]
    public function memoireEnDefense(Request $request, Dossier $dossier, FileUploader $fileUploader, DossierRepository $dossierRepository, AccesPartie $accesPartie, MesuresDesParties $mesuresDesParties, LoggerInterface $logger): Response
    {
        // Page publique : réservée au greffe connecté ou au défendeur qui a saisi son code de suivi.
        $greffe = $this->isGranted('ROLE_GREFFIER') || $this->isGranted('ROLE_GREFFIER_EN_CHEF');
        if (!$greffe && $accesPartie->qualite($dossier) !== AccesPartie::DEFENDEUR) {
            $this->addFlash('error', 'Saisissez votre code de suivi pour accéder à votre dossier.');
            return $this->redirectToRoute('front_recours_status');
        }
        if ($dossier->isMemoireEnDefense()) {
            $this->addFlash('error', 'Le mémoire en défense de ce dossier est déjà déposé.');
            return $greffe ? $this->redirectToRoute('greffier_dossier_open_list') : $this->redirectToRoute('front_recours_status', ['dossier' => $dossier->getId()]);
        }

        $form = $this->createForm(MemoireEnDefenseDossierType::class, $dossier, ['greffe' => $greffe]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $fichier = $fileUploader->upload($form->get('document')->getData(), $dossier->getReferenceEnregistrement(), 'piecesJointes');
            $dossier->setUrlMemoireEnDefense($fichier);
            $dossier->setMemoireEnDefense(true);
            // Le greffe saisit la date de dépôt ; en ligne, c'est le jour même.
            if (!$greffe || !$dossier->getDateMemoireEnDefense()) {
                $dossier->setDateMemoireEnDefense(new \DateTime());
            }
            $terminees = $mesuresDesParties->defenseDeposee($dossier, !$greffe);
            $dossierRepository->add($dossier, true);
            // Le greffier est averti du dépôt en ligne ; le mémoire est communiqué au requérant, sans réplique.
            $this->avertir($logger, $dossier, function () use ($mesuresDesParties, $dossier, $greffe, $terminees) {
                if (!$greffe && $terminees) {
                    $mesuresDesParties->avertirDuDepot($dossier, 'Mémoire en défense déposé', $dossier->getDateMemoireEnDefense(), 'le défendeur');
                }
                $mesuresDesParties->communiquerLaDefense($dossier);
            });

            if ($greffe) {
                $this->addFlash('success', 'Le mémoire en défense est enregistré et communiqué au requérant.');
                return $this->redirectToRoute('greffier_dossier_open_list');
            }
            $this->addFlash('success', 'Votre mémoire en défense a bien été déposé. Il est communiqué au requérant.');
            return $this->redirectToRoute('front_recours_status', ['dossier' => $dossier->getId()]);
        }

        return $this->render('greffe/memoire_en_defense.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
            'template_parent' => $this->getUser() ? 'base.html.twig' : 'front/status_base.html.twig',
        ]);
    }

    /** Envoie les avis par courriel après l'enregistrement : un échec d'envoi ne doit pas annuler le dépôt. */
    private function avertir(LoggerInterface $logger, Dossier $dossier, callable $envois): void
    {
        try {
            $envois();
        } catch (\Throwable $e) {
            $logger->error('Avis par courriel non envoyé après un dépôt de mémoire', ['dossier' => (string) $dossier->getId(), 'exception' => $e]);
        }
    }
    #[Route(path: '/reposnse-mesures-instruction/instruction/{id}', name: 'greffier_rapporteur_mesures_instructions_reponse')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function reponsemesuresInstruction(
        Request $request,
        DossierRepository $dossierRepository,
        MesuresInstructions $mesuresInstructions,
        ReponseMesuresInstructionsRepository $reponseMesuresInstructionsRepository,
        EntityManagerInterface $entityManager,
        MailService $mailService,
        FileUploader $fileUploader,
    ): Response {
        $reponse = new ReponseMesuresInstructions();
        $form = $this->createForm(ReponseMesureType::class, $reponse);
        $form->handleRequest($request);
        $dossier = $mesuresInstructions->getDossier();
        if ($form->isSubmitted() && $form->isValid()) {
            $reponse->setMesure($mesuresInstructions);
            $this->enregistrerPieces($form, $dossier, $mesuresInstructions, $fileUploader, $entityManager);
            $reponseMesuresInstructionsRepository->add($reponse, true);
            $reponsePartieValue = $form->get('reponsePartie')->getData();
            if ($reponsePartieValue) {
                $mesuresInstructions->setEtat('CONTACTE');
            } else {
                $mesuresInstructions->setEtat('NON CONTACTE');
            }
            $entityManager->persist($reponse);
            $entityManager->persist($mesuresInstructions);

            $entityManager->flush();
            if ($reponsePartieValue) {
                $this->notifierLesParties($mesuresInstructions, $mailService);
            }
            return $this->redirectToRoute('greffier_mesures_instructions_dossier_list', ['id' => $mesuresInstructions->getDossier()->getId()]);
        }
        return $this->render('conseiller_rapporteur/reponses_mesures_instructins.html.twig', [
            'mesures' => $mesuresInstructions,
            'form' => $form->createView(),
            'dossier' => $dossier
        ]);
    }

    #[Route(path: '/reposnse-mesures-instruction/instruction/edit/{id}', name: 'greffier_rapporteur_mesures_instructions_reponse_edit')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function reponsemesuresInstructionComplete(
        Request $request,
        DossierRepository $dossierRepository,
        EntityManagerInterface $entityManager,
        ReponseMesuresInstructions $reponseMesuresInstructions,
        MailService $mailService,
        ReponseMesuresInstructionsRepository $reponseMesuresInstructionsRepository,
        FileUploader $fileUploader,
    ): Response {
        $form = $this->createForm(ReponseMesureType::class, $reponseMesuresInstructions);
        $form->handleRequest($request);
        $dossierId = $reponseMesuresInstructions->getMesure()->getDossier()->getId();
        $mesuresInstructions = $reponseMesuresInstructions->getMesure();
        if ($form->isSubmitted() && $form->isValid()) {
            $dossier = $mesuresInstructions->getDossier();
            $this->enregistrerPieces($form, $dossier, $mesuresInstructions, $fileUploader, $entityManager);
            $reponseMesuresInstructionsRepository->add($reponseMesuresInstructions, true);


            // Récupère la valeur soumise du champ (true/false)
            $reponsePartieValue = $form->get('reponsePartie')->getData();
            // La partie est jointe pour la première fois à la modification : elle et ses avocats sont avisés.
            $avisAEnvoyer = $reponsePartieValue && in_array($mesuresInstructions->getEtat(), [null, 'EN COURS', 'NON CONTACTE'], true);
            if ($reponsePartieValue) {
                $mesuresInstructions->setEtat('CONTACTE');
            } else {
                $mesuresInstructions->setEtat('NON CONTACTE');
            }
            $entityManager->persist($mesuresInstructions);
            $entityManager->flush();
            if ($avisAEnvoyer) {
                $this->notifierLesParties($mesuresInstructions, $mailService);
            }

            return $this->redirectToRoute('greffier_mesures_instructions_dossier_list', ['id' => $dossierId]);
        }
        return $this->render('conseiller_rapporteur/reponses_mesures_instructins.html.twig', [
            'mesures' => $reponseMesuresInstructions->getMesure(),
            'form' => $form->createView(),
            'dossier' => $dossierId
        ]);
    }

    #[Route(path: '/cloture-dossier/{id}', name: 'greffier_cloture_dossier')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function clotureDossier(Request $request, Dossier $dossier, DossierRepository $dossierRepository): Response
    {
        $form = $this->createForm(ClotureDossierType::class, $dossier);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $dossier->setEtatDossier('FERME');
            $dossier->setDateCloture(new \DateTime());
            $dossier->setClos(true);
            $dossierRepository->add($dossier, true);
            $this->addFlash('success', 'Le dossier à été cloturé avec succes');
            return $this->redirectToRoute('greffier_dossier_open_list');
        }
        return $this->render('greffe/greffe_fermerture_dossier.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/programmer-une-audience', name: 'greffier_audience_new', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function audience(Request $request, AudienceRepository $audienceRepository, MailerInterface $mailer, DossierRepository $dossierRepository): Response
    {
        $audience = new Audience();
        // Sans l'utilisateur, le formulaire ne proposait aucun dossier.
        $form = $this->createForm(AudienceType::class, $audience, ['user' => $this->getUser()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            foreach ($form->get('dossiers')->getData() as $dossier) {
                $dossier->setEtatDossier('AUDIENCE');
                $requerant_mail = $dossier->getRequerant()->getEmail();
                $request_telephone = $dossier->getRequerant()->getTelephone();
                $defendeur_mail = $dossier->getDefendeur()->getEmail();
                $defendeur_telephone = $dossier->getDefendeur()->getTelephone();
                $smsMessage = "L'audience du  dossier : " . $dossier->getIntituleObjet() . " a été programmé le : " . $audience->getDateAudience()->format("Y-m-d") . " à " . $audience->getHeureAudience()->format("H:i:s");
                if ($requerant_mail) {
                    $email = (new TemplatedEmail())
                        ->from(new Address($this->getParameter('app.mail_expediteur'), 'Cour suprême'))
                        ->to(new Address($requerant_mail))
                        ->subject('Programmation de l\'audience du dossier : ' . $dossier->getReferenceDossier())
                        ->priority(Email::PRIORITY_HIGH)
                        ->htmlTemplate('mailer/partie_audience.html.twig')
                        ->context([
                            'dossier' => $dossier,
                            'audience' => $audience,
                            'nom' => $dossier->getRequerant()->getNom()
                        ]);
                    $mailer->send($email);
                }

                if ($defendeur_mail) {
                    $email = (new TemplatedEmail())
                        ->from(new Address($this->getParameter('app.mail_expediteur'), 'Cour suprême'))
                        ->to(new Address($defendeur_mail))
                        ->subject('Programmation de l\'audience du dossier : ' . $dossier->getReferenceDossier())
                        ->priority(Email::PRIORITY_HIGH)
                        ->htmlTemplate('mailer/partie_audience.html.twig')
                        ->context([
                            'dossier' => $dossier,
                            'audience' => $audience,
                            'nom' => $dossier->getDefendeur()->getNom()
                        ]);
                    $mailer->send($email);
                }

                foreach ($dossier->getUserDossiers() as $membre) {
                    if ($membre->getUSer()->getEmail()) {
                        $email = (new TemplatedEmail())
                            ->from(new Address($this->getParameter('app.mail_expediteur'), 'Cour suprême'))
                            ->to(new Address($membre->getUSer()->getEmail()))
                            ->subject('Programmation de l\'audience du dossier : ' . $dossier->getReferenceDossier())
                            ->priority(Email::PRIORITY_HIGH)
                            ->htmlTemplate('mailer/partie_audience.html.twig')
                            ->context([
                                'dossier' => $dossier,
                                'audience' => $audience,
                                'nom' => $membre->getUSer()->getNom()
                            ]);
                        $mailer->send($email);
                    }
                }
                $dossier->addAudience($audience);
                $audience->addDossier($dossier);
                $dossierRepository->add($dossier, true);
            }
            $audienceRepository->add($audience, true);
            $this->addFlash('success', 'L\'audience  a été programmé avec succes');
            return $this->redirectToRoute('greffier_audience_programme', ['id' => $audience->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->render('audience/new.html.twig', [
            'audience' => $audience,
            'form' => $form,
        ]);
    }

    #[Route(path: '/audience-programme/{id}', name: 'greffier_audience_programme', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function audienceProgramme(Audience $audience, \App\Repository\ActeRepository $acteRepository): Response
    {
        return $this->render('dossier/audience_programme.html.twig', [
            'audience' => $audience,
            'actes' => $acteRepository->deLAudience($audience),
        ]);
    }

    #[Route(path: '/audiences/liste', name: 'greffier_audience_liste', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function listeAudience(AudienceRepository $audienceRepository): Response
    {
        $audiences = $audienceRepository->findBy([], ['id' => 'DESC']);

        return $this->render('audience/index_audience.html.twig', [
            'audiences' => $audiences,
        ]);
    }

    #[Route(path: '/dossier-audience', name: 'greffier_audience_dossier', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function dossierPasseEnAudience(DossierRepository $dossierRepository): Response
    {
        return $this->render('greffe/dossier-audience-by-greffier.html.twig', [
            'dossiers' => $dossierRepository->findBy([
                'etatDossier' => "AUDIENCE",
            ]),
        ]);
    }

    #[Route(path: '/deliberation-dossier/{id}', name: 'greffier_deliberation_dossier')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function deliberationDossier(Request $request, Dossier $dossier, DossierRepository $dossierRepository, DeliberationDossiersRepository $deliberationDossiersRepository): Response
    {
        $delibre = new DeliberationDossiers();
        $form = $this->createForm(DeliberationDossiersType::class, $delibre);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $dossier->setEtatDossier('DELIBERE');
            $delibre->setDossier($dossier);
            $dossierRepository->add($dossier);
            $deliberationDossiersRepository->add($delibre, true);
            $this->addFlash('success', 'Le dossier à été deliberer avec succes');
            return $this->redirectToRoute('greffier_deliberation_dossier_list');
        }
        return $this->render('greffe/greffe_deliberer_dossier.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/liste-deliberation-dossier', name: 'greffier_deliberation_dossier_list')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function listeDossierDeliberes(DossierRepository $dossierRepository): Response
    {
        return $this->render('greffe/dossier-delibere-by-greffier.html.twig', [
            'dossiers' => $dossierRepository->findBy([
                'etatDossier' => "DELIBERE",
            ]),
        ]);
    }

    public function envoiSMS($msg, $telephone)
    {
        $baseurl = $this->getParameter("sms_gateway.baseurl");
        $apikey = $this->getParameter("sms_gateway.apikey");
        $apikeyPrefix = $this->getParameter("sms_gateway.apikeyprefix");

        $configuration = (new Configuration())
            ->setHost($baseurl)
            ->setApiKeyPrefix('Authorization', $apikeyPrefix)
            ->setApiKey('Authorization', $apikey);

        $client = new \GuzzleHttp\Client();
        $sendSmsApi = new SendSmsApi($client, $configuration);

        $destination = (new SmsDestination())->setTo($telephone);
        $message = (new SmsTextualMessage())
            ->setFrom('InfoSMS')
            ->setText($msg)
            ->setDestinations([$destination]);

        $request = (new SmsAdvancedTextualRequest())->setMessages([$message]);

        try {
            $smsResponse = $sendSmsApi->sendSmsMessage($request);
            dump($smsResponse);
        } catch (\Throwable $apiException) {
            dump($apiException);
        }
    }

    #[Route(path: '{id}/mise-a-jour-statut/', name: 'greffier_mise_ajour')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function ajouterMouvement(Request $request, Dossier $dossier, EntityManagerInterface $em, StatutRepository $statutRepository, MailService $mailService): Response
    {
        $mouvement = new Mouvement();
        $mouvement->setDossier($dossier);

        $form = $this->createForm(MouvementType::class, $mouvement, [
            'dossier' => $dossier
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $mouvement->setUser($this->getUser());
            $dossier->setStatut($mouvement->getStatut()->getLibelle());
            $em->persist($mouvement);
            $em->persist($dossier);
            $em->flush();

            $this->addFlash('success', 'Le statut du  dossier à été enregistré avec succes');

            $sujet = 'Statut actuel de votre recours';
            $mail = $dossier->getRequerant()->getEmail();
            $context = [
                'requerent' => $dossier->getRequerant()->getPrenoms() . ' ' . $dossier->getRequerant()->getNom(),
                'statut' => $dossier->getStatut(),
                'codeSuivi' => $dossier->getCodeSuivi(),
                'lien' => $this->generateUrl('front_recours_status', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ];

            $mailService->sendEmail($mail, $sujet, 'notification_statut.html.twig', $context);

            return $this->redirectToRoute('dossier_historique', ['id' => $dossier->getId()]);
        }

        return $this->render('greffe/miseajourdossier.html.twig', [
            'form' => $form->createView(),
            'dossier' => $dossier
        ]);
    }

    #[Route(path: '/mise-a-jour-historique/{id}', name: 'dossier_historique')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function historique(Dossier $dossier, EntityManagerInterface $em): Response
    {
        $mouvements = $dossier->getMouvements();

        return $this->render('greffe/historique.html.twig', [
            'dossier' => $dossier,
            'mouvements' => $mouvements,
        ]);
    }

    #[Route(path: '/mise-a-jour/{id}/update', name: 'mouvement_update')]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function historiqueedit(Request $request, Mouvement $mouvement, EntityManagerInterface $em): Response
    {
        $dossier = $mouvement->getDossier();
        $form = $this->createForm(MouvementUpdateType::class, $mouvement);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $dossier->setStatut($mouvement->getStatut()->getLibelle());
            $em->persist($mouvement);
            $em->persist($dossier);
            $em->flush();
            $this->addFlash('success', 'Le statut du  dossier à été mis à jour avec succes');

            return $this->redirectToRoute('dossier_historique', ['id' => $dossier->getId()]);
        }

        return $this->render('greffe/miseajourdossierstatut.html.twig', [
            'mouvement' => $mouvement,
            'dossier' => $mouvement->getDossier(),
            'form' => $form,
        ]);
    }

    #[Route(path: '/publier-calendrier', name: 'greffier_publie_calendrier', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function publierCalendrier(Request $request, FileUploader $fileUploader, DossierRepository $dossierRepository, MailerInterface $mailer): Response
    {
        $form = $this->createForm(CalendrierType::class, null, [
            'user' => $this->getUser(),
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $calendrier = $form->get('calendrier')->getData();
            $fichier = null;
            if ($calendrier) {
                $fichier = $fileUploader->upload($calendrier, null, 'calendrier');
            }

            foreach ($form->get('dossiers')->getData() as $dossier) {
                $dossier->setStatut('Dossier audiencé');
                $dossier->setCalendrier($fichier);
                $dossierRepository->add($dossier, true);
            }

            $requerant_mail = $dossier->getRequerant()->getEmail();
            $request_telephone = $dossier->getRequerant()->getTelephone();
            $defendeur_mail = $dossier->getDefendeur()->getEmail();
            $defendeur_telephone = $dossier->getDefendeur()->getTelephone();
        }

        return $this->render('greffe/publiercalendrier.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/arret/{id}', name: 'greffier_arret_new', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
    public function arrets(
        #[CurrentUser] User    $user,
        Dossier  $dossier,
        Request $request,
        ArretsRepository $arretsRepository,
        FileUploader $fileUploader,
        MailerInterface $mailer,
        DossierRepository $dossierRepository
    ): Response {
        $arret = new Arrets();
        $form = $this->createForm(ArretResumeType::class, $arret);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $arret->setDossier($dossier);
            $file_arret = $form->get('arret_file')->getData();
            $fichier = $fileUploader->upload($file_arret, null);
            $dossier->setStatut('Dossier vidé : Arrêt disponible');
            $arret->setArret($fichier);
            $dossier->setEtatDossier("ARRETS");
            $arretsRepository->add($arret, true);
            // $audienceRepository->add($audience, true);
            //     $smsMessage = "L'audience du  dossier : " . $dossier->getReferenceDossier() . " a été programmé le : " . $audience->getDateAudience()->format("Y-m-d H:i:s");
            //            dd($smsMessage);
            $requerant_mail = $dossier->getRequerant()->getEmail();
            $request_telephone = $dossier->getRequerant()->getTelephone();
            $defendeur_mail = $dossier->getDefendeur()->getEmail();
            $defendeur_telephone = $dossier->getDefendeur()->getTelephone();



            $email = (new TemplatedEmail())
                ->from(new Address($this->getParameter('app.mail_expediteur'), 'Cour suprême'))
                ->to(new Address($requerant_mail))
                // ->priority(Email::PRIORITY_HIGH)
                ->subject('Arrêt du dossier : ' . $dossier->getReferenceDossier())
                ->priority(Email::PRIORITY_HIGH)

                // path of the Twig template to render
                ->htmlTemplate('mailer/auience_mail_front.html.twig')

                // pass variables (name => value) to the template
                ->context([
                    'dossier' => $dossier,
                    'arret' => $arret->getArret(),
                    'nom' => $dossier->getRequerant()->getNom()

                ]);

            $mailer->send($email);


            /* if ($defendeuail) {
                $email = (new TemplatedEmail())
                    ->from(new Address($this->getParameter('app.mail_expediteur'), 'Cour suprême'))
                    ->to(new Address($defendeur_mail))
                    // ->priority(Email::PRIORITY_HIGH)
                    ->subject('Programmation de l\'audience du dossier : ' . $dossier->getReferenceDossier())
                    ->priority(Email::PRIORITY_HIGH)

                    // path of the Twig template to render
                    ->htmlTemplate('mailer/partie_audience.html.twig')

                    // pass variables (name => value) to the template
                    ->context([
                        'dossier' => $dossier,
                        'audience' => $audience,
                        'nom' => $dossier->getDefendeur()->getNom()

                    ]);

                $mailer->send($email);
            }

            foreach ($dossier->getUserDossiers() as $membre) {
                if ($membre->getUSer()->getEmail()) {
                    $email = (new TemplatedEmail())
                        ->from(new Address($this->getParameter('app.mail_expediteur'), 'Cour suprême'))
                        ->to(new Address($membre->getUSer()->getEmail()))
                        // ->priority(Email::PRIORITY_HIGH)
                        ->subject('Programmation de l\'audience du dossier : ' . $dossier->getReferenceDossier())
                        ->priority(Email::PRIORITY_HIGH)

                        // path of the Twig template to render
                        ->htmlTemplate('mailer/partie_audience.html.twig')

                        // pass variables (name => value) to the template
                        ->context([
                            'dossier' => $dossier,
                            'audience' => $audience,
                            'nom' => $membre->getUSer()->getNom()

                        ]);

                    $mailer->send($email);
              }
            }


            /*         if ($request_telephone) {
                         $this->envoiSMS($smsMessage, $request_telephone);

                     }
                     if ($defendeur_telephone) {
                         $this->envoiSMS($smsMessage, $defendeur_telephone);

                     }*/
            $this->addFlash('success', 'L\'audience du dossier : ' . $dossier->getReferenceDossier() . ' a été programmé avec succes');
            return $this->redirectToRoute('admin_arret_list', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('greffe/publicationarret.html.twig', [
            'arret' => $arret,
            'dossier' => $dossier,
            'form' => $form,
        ]);
    }

    /**
     * Pièces jointes par le greffe à sa réponse à une mesure d'instruction : versées au dossier.
     * Avant : le champ existait dans le formulaire mais n'était jamais lu, les fichiers étaient perdus.
     */
    private function enregistrerPieces(FormInterface $form, Dossier $dossier, MesuresInstructions $mesure, FileUploader $fileUploader, EntityManagerInterface $entityManager): void
    {
        foreach ($form->get('pieces') as $pieceForm) {
            $fichier = $pieceForm->get('document')->getData();
            if (!$fichier) {
                continue;
            }
            $piece = new DossierPiecesJointes();
            $piece->setName($pieceForm->get('name')->getData() ?: 'Pièce — ' . ($mesure->getInstruction()?->getLibelle() ?? "mesure d'instruction"));
            $piece->setUrl($fileUploader->upload($fichier, $dossier->getReferenceDossier(), 'piecesJointes'));
            $piece->setDossier($dossier);
            $entityManager->persist($piece);
        }
    }

    /**
     * Notification d'une mesure par le greffier (« partie contactée ») : courriel à la partie concernée, ou aux deux,
     * et à leurs avocats. Une partie ou un avocat sans adresse est ignoré.
     */
    private function notifierLesParties(MesuresInstructions $mesure, MailService $mailService): void
    {
        $dossier = $mesure->getDossier();
        $parties = match ($mesure->getPartiesConcernes()) {
            'Requérant' => ['Requérant' => $dossier->getRequerant()],
            'Défendeur' => ['Défendeur' => $dossier->getDefendeur()],
            default => ['Requérant' => $dossier->getRequerant(), 'Défendeur' => $dossier->getDefendeur()],
        };
        foreach ($parties as $qualite => $partie) {
            if (!$partie) {
                continue;
            }
            if ($partie->getEmail()) {
                $this->sendMailToR_D($dossier, $mesure, $mailService, $qualite);
            }
            foreach ($partie->getConseiller() as $conseiller) {
                if ($conseiller->getEmail()) {
                    $this->sendMailToConseillerR_D($conseiller, $dossier, $mesure, $mailService);
                }
            }
        }
    }

    /** Variables communes des courriels de mesure aux parties et à leurs avocats. */
    private function contexteMesurePartie(Dossier $dossier, MesuresInstructions $mesure): array
    {
        $fin = $mesure->getTermineAt();

        return [
            'numeroRecours' => $dossier->getReferenceDossier() ?? $dossier->getCodeSuivi(),
            'mesureInstruction' => $mesure->getInstruction()?->getLibelle() ?? 'Mesure d\'instruction',
            'delais' => $mesure->getInstruction()?->getDelaiLibelle(),
            'date_debut_mesure' => $mesure->getCreatedAt(),
            'date_fin_mesure' => $fin,
            'nombre_jour_restant' => $fin ? max(0, (int) (new DateTimeImmutable('today'))->diff($fin)->format('%r%a')) : null,
            'lien' => $this->generateUrl('front_recours_status', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    private function sendMailToRapporteur($userDossier, $mesuresInstructions, $dossier, $mailService)
    {
        $mail = $userDossier->getUser()->getUserIdentifier();
        $sujet = "Information mesure d'instruction du dossier";

        $context = [
            'destinataire' => $userDossier->getUser()->getUserInformations(),
            'profile' => $userDossier->getProfil(),
            'mesureInstruction' => $mesuresInstructions,
            'dossier_objet' => $dossier->getObjet()->getName(),
            'ResponsemesureInstruction' => new DateTimeImmutable(),
            'nomRequerant' => $dossier->getRequerant()->getNomComplet(),
            'infoConseille' => $dossier->getRequerant()->getConseiller(),
            'numeroRecours' => $dossier->getReferenceDossier() ?? $dossier->getCodeSuivi(),
            'mesureInstructionLibelle' => $mesuresInstructions->getInstruction()->getLibelle(),
            'delais' => $mesuresInstructions->getInstruction()->getDelaiLibelle(),
            'date_debut_mesure' => $mesuresInstructions->getCreatedAt(),
            'date_fin_mesure' => $mesuresInstructions->getTermineAt(),
            'nombre_jour_restant' => date_diff(
                new DateTimeImmutable(),
                $mesuresInstructions->getTermineAt()
            )->days,
            'lien' => $this->generateUrl('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL)
        ];

        $mailService->sendEmail($mail, $sujet, 'premiere_notification_mesure/rapporteurs/first-mail-user-instruction.html.twig', $context);
    }

    private function sendMailToR_D($dossier, $mesuresInstructions, $mailService, $type)
    {
        $partie = $type === 'Défendeur' ? $dossier->getDefendeur() : $dossier->getRequerant();
        // Personne morale : sa dénomination (le nom et les prénoms sont vides).
        $destinataire = $partie->getType() === 'moral' && $partie->getIntitule() ? $partie->getIntitule() : $partie->getNomComplet();

        $sujet = 'Mesure d\'instruction — ' . ($dossier->getReferenceDossier() ?? $dossier->getCodeSuivi());
        $context = ['destinataire' => $destinataire] + $this->contexteMesurePartie($dossier, $mesuresInstructions);

        $mailService->sendEmail($partie->getEmail(), $sujet, 'premiere_notification_mesure/requerants_defendeurs/first-mail-user-instruction.html.twig', $context);
    }

    private function sendMailToConseillerR_D($conseiller, $dossier, $mesuresInstructions, $mailService)
    {
        $sujet = 'Mesure d\'instruction — ' . ($dossier->getReferenceDossier() ?? $dossier->getCodeSuivi());
        $context = ['destinataire' => $conseiller->fullName(), 'cabinet' => $conseiller->getNomCabinet()]
            + $this->contexteMesurePartie($dossier, $mesuresInstructions);

        $mailService->sendEmail($conseiller->getEmail(), $sujet, 'premiere_notification_mesure/conseille_requerants_defendeurs/first-mail-user-instruction.html.twig', $context);
    }
}
