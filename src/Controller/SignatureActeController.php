<?php

namespace App\Controller;

use App\Entity\Acte;
use App\Entity\DelegationSignature;
use App\Entity\ModeleActe;
use App\Entity\SignatureUtilisateur;
use App\Entity\Structure;
use App\Entity\User;
use App\Repository\ActeRepository;
use App\Repository\DelegationSignatureRepository;
use App\Repository\ModeleActeRepository;
use App\Repository\SignatureUtilisateurRepository;
use App\Repository\StructureRepository;
use App\Repository\UserRepository;
use App\Service\Actes\ActePdf;
use App\Service\Actes\AutoriteSignature;
use App\Service\Actes\ModelesActes;
use App\Service\Actes\StockagePrive;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Côté signataire : le greffier en chef, ou son intérimaire en fonction, signe les actes du greffe.
 * Le greffier en chef gère aussi les intérims, le cachet du greffe et les modèles d'actes par chambre.
 */
class SignatureActeController extends AbstractController
{
    public function __construct(private readonly AutoriteSignature $autorite)
    {
    }

    #[Route(path: '/signature/actes', name: 'signature_actes', methods: ['GET'])]
    public function aSigner(ActeRepository $actes, SignatureUtilisateurRepository $signatures): Response
    {
        $user = $this->signataire();

        return $this->render('signature/actes.html.twig', [
            'a_signer' => $actes->aSigner(),
            'signes' => $actes->signesRecemment(),
            'manque' => $this->autorite->manque($user),
            'interim' => $this->autorite->interimEnVigueur($user),
        ]);
    }

    #[Route(path: '/signature/actes/{id}', name: 'signature_acte_show', methods: ['GET'])]
    public function show(Acte $acte): Response
    {
        $user = $this->signataire();

        return $this->render('signature/show.html.twig', [
            'acte' => $acte,
            'manque' => $acte->getStatut() === Acte::STATUT_A_SIGNER ? $this->autorite->manque($user) : null,
            'mention' => $this->autorite->mention($user),
            'code' => ActePdf::formaterCode($acte->getCodeVerification()),
        ]);
    }

    #[Route(path: '/signature/actes/{id}/signer', name: 'signature_acte_signer', methods: ['POST'])]
    public function signer(Request $request, Acte $acte, ActePdf $pdf, EntityManagerInterface $em): Response
    {
        $user = $this->signataire();
        if (!$this->isCsrfTokenValid('signer' . $acte->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, recommencez.');

            return $this->redirectToRoute('signature_acte_show', ['id' => $acte->getId()]);
        }
        try {
            $pdf->signer($acte, $user);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('signature_acte_show', ['id' => $acte->getId()]);
        }
        $em->flush();
        $this->addFlash('success', 'L\'acte « ' . $acte->getTitre() . ' » est signé. Il est retourné au greffier '
            . $acte->getRedigePar()?->getFullName() . ' pour envoi aux parties.');

        return $this->redirectToRoute('signature_actes');
    }

    #[Route(path: '/signature/actes/{id}/renvoyer', name: 'signature_acte_renvoyer', methods: ['POST'])]
    public function renvoyer(Request $request, Acte $acte, EntityManagerInterface $em): Response
    {
        $this->signataire();
        $commentaire = trim((string) $request->request->get('commentaire'));
        if (!$this->isCsrfTokenValid('renvoyer' . $acte->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, recommencez.');
        } elseif ($acte->getStatut() !== Acte::STATUT_A_SIGNER) {
            $this->addFlash('error', 'Cet acte n\'est pas en attente de signature.');
        } elseif ($commentaire === '') {
            $this->addFlash('error', 'Indiquez au greffier ce qu\'il faut corriger.');
        } else {
            $acte->renvoyerPourCorrection(mb_substr($commentaire, 0, 2000));
            $em->flush();
            $this->addFlash('success', 'L\'acte est renvoyé au greffier pour correction.');

            return $this->redirectToRoute('signature_actes');
        }

        return $this->redirectToRoute('signature_acte_show', ['id' => $acte->getId()]);
    }

    /** Dépôt de l'image de la signature (signataires) et du cachet du greffe (greffier en chef). */
    #[Route(path: '/signature/ma-signature', name: 'signature_ma_signature', methods: ['GET', 'POST'])]
    public function maSignature(Request $request, SignatureUtilisateurRepository $signatures, StockagePrive $stockage, EntityManagerInterface $em): Response
    {
        $user = $this->signataire();
        $estGec = AutoriteSignature::estGreffierEnChef($user);
        $fiche = $signatures->pour($user) ?? new SignatureUtilisateur($user);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('ma-signature', (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Jeton de sécurité invalide, recommencez.');

                return $this->redirectToRoute('signature_ma_signature');
            }
            $fichiers = ['signature' => $request->files->get('signature')];
            if ($estGec) {
                $fichiers['cachet'] = $request->files->get('cachet');
            }
            $fichiers = array_filter($fichiers, static fn ($f) => $f instanceof UploadedFile);
            if ($fichiers === []) {
                $this->addFlash('error', 'Choisissez une image à déposer.');

                return $this->redirectToRoute('signature_ma_signature');
            }
            try {
                foreach ($fichiers as $nature => $fichier) {
                    $chemin = $stockage->enregistrerImage($fichier, $nature === 'cachet' ? 'cachets' : 'signatures');
                    if ($nature === 'cachet') {
                        $stockage->supprimer($fiche->getCachetFichier());
                        $fiche->setCachetFichier($chemin);
                    } else {
                        $stockage->supprimer($fiche->getSignatureFichier());
                        $fiche->setSignatureFichier($chemin);
                    }
                }
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('error', $e->getMessage());

                return $this->redirectToRoute('signature_ma_signature');
            }
            $em->persist($fiche);
            $em->flush();
            $this->addFlash('success', 'Votre dépôt est enregistré. Il sera apposé sur les prochains actes que vous signerez.');

            return $this->redirectToRoute('signature_ma_signature');
        }

        return $this->render('signature/ma_signature.html.twig', [
            'fiche' => $fiche,
            'est_gec' => $estGec,
            'signature' => $stockage->dataUri($fiche->getSignatureFichier()),
            'cachet' => $stockage->dataUri($this->autorite->cachet($user)),
            'cachet_propre' => $fiche->getCachetFichier() !== null,
            'mention' => $this->autorite->mention($user),
            'interim' => $this->autorite->interimEnVigueur($user),
        ]);
    }

    /** Intérims : le greffier en chef désigne un greffier qui signe pour lui pendant une période. */
    #[Route(path: '/signature/interims', name: 'signature_interims', methods: ['GET', 'POST'])]
    public function interims(Request $request, DelegationSignatureRepository $delegations, UserRepository $users, EntityManagerInterface $em, ValidatorInterface $validator): Response
    {
        $gec = $this->greffierEnChef();
        $greffiers = array_values(array_filter($users->findBy([], ['nom' => 'ASC']), static fn (User $u) => $u !== $gec
            && \in_array('ROLE_GREFFIER', $u->getRoles(), true)
            && $u->isActif() !== false));
        $erreurs = [];
        $saisie = ['delegue' => '', 'debut' => (new \DateTimeImmutable())->format('Y-m-d'), 'fin' => ''];

        if ($request->isMethod('POST')) {
            $saisie = array_merge($saisie, array_map('strval', $request->request->all('interim')));
            if (!$this->isCsrfTokenValid('interim', (string) $request->request->get('_token'))) {
                $erreurs[] = 'Jeton de sécurité invalide, recommencez.';
            } else {
                $delegue = null;
                foreach ($greffiers as $greffier) {
                    if ((string) $greffier->getId() === $saisie['delegue']) {
                        $delegue = $greffier;
                    }
                }
                $debut = \DateTimeImmutable::createFromFormat('!Y-m-d', $saisie['debut']) ?: null;
                $fin = \DateTimeImmutable::createFromFormat('!Y-m-d', $saisie['fin']) ?: null;
                if (!$delegue) {
                    $erreurs[] = 'Choisissez le greffier intérimaire.';
                }
                if (!$debut || !$fin) {
                    $erreurs[] = 'Indiquez les dates de début et de fin de l\'intérim.';
                }
                if ($erreurs === []) {
                    $delegation = (new DelegationSignature())->setDelegant($gec)->setDelegue($delegue)->setDebut($debut)->setFin($fin);
                    foreach ($validator->validate($delegation) as $violation) {
                        $erreurs[] = $violation->getMessage();
                    }
                    if ($erreurs === []) {
                        $em->persist($delegation);
                        $em->flush();
                        $this->addFlash('success', $delegue->getFullName() . ' signera « Pour le Greffier en chef, P.O. » du '
                            . $debut->format('d/m/Y') . ' au ' . $fin->format('d/m/Y') . '.');

                        return $this->redirectToRoute('signature_interims');
                    }
                }
            }
        }

        return $this->render('signature/interims.html.twig', [
            'delegations' => $delegations->historique(),
            'greffiers' => $greffiers,
            'saisie' => $saisie,
            'erreurs' => $erreurs,
        ], new Response(null, $erreurs ? 422 : 200));
    }

    #[Route(path: '/signature/interims/{id}/revoquer', name: 'signature_interim_revoquer', methods: ['POST'])]
    public function revoquerInterim(Request $request, DelegationSignature $delegation, EntityManagerInterface $em): Response
    {
        $this->greffierEnChef();
        if (!$this->isCsrfTokenValid('revoquer' . $delegation->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, recommencez.');
        } elseif ($delegation->getRevoqueeAt()) {
            $this->addFlash('error', 'Cet intérim est déjà révoqué.');
        } else {
            $delegation->revoquer();
            $em->flush();
            $this->addFlash('success', 'L\'intérim de ' . $delegation->getDelegue()?->getFullName() . ' est révoqué.');
        }

        return $this->redirectToRoute('signature_interims');
    }

    /** Modèles d'actes : un par type et par chambre, le modèle « toutes chambres » servant à défaut. */
    #[Route(path: '/signature/modeles', name: 'signature_modeles', methods: ['GET'])]
    public function modeles(StructureRepository $structures, ModeleActeRepository $modeles): Response
    {
        $this->greffierEnChef();
        $lignes = [];
        foreach (Acte::TYPES as $type) {
            foreach (array_merge([null], $this->chambres($structures)) as $structure) {
                $lignes[] = [
                    'type' => $type,
                    'structure' => $structure,
                    'modele' => $modeles->findOneBy(['type' => $type, 'structure' => $structure]),
                ];
            }
        }

        return $this->render('signature/modeles.html.twig', ['lignes' => $lignes]);
    }

    #[Route(path: '/signature/modeles/{type}/{structure}', name: 'signature_modele_edit', requirements: ['type' => 'communication_pieces|role_audience'], defaults: ['structure' => 'toutes'], methods: ['GET', 'POST'])]
    public function modifierModele(Request $request, string $type, string $structure, StructureRepository $structures, ModeleActeRepository $modeles, HtmlSanitizerInterface $appActeSanitizer, EntityManagerInterface $em): Response
    {
        $gec = $this->greffierEnChef();
        $chambre = null;
        if ($structure !== 'toutes') {
            foreach ($this->chambres($structures) as $candidate) {
                if ((string) $candidate->getId() === $structure) {
                    $chambre = $candidate;
                }
            }
            if (!$chambre) {
                throw $this->createNotFoundException('Chambre inconnue.');
            }
        }
        $modele = $modeles->findOneBy(['type' => $type, 'structure' => $chambre]);
        $defaut = $chambre ? $modeles->findOneBy(['type' => $type, 'structure' => null]) : null;
        $valeurs = [
            'titre' => $modele?->getTitre() ?? $defaut?->getTitre() ?? ModelesActes::modeleParDefaut($type)['titre'],
            'contenu' => $modele?->getContenu() ?? $defaut?->getContenu() ?? ModelesActes::modeleParDefaut($type)['contenu'],
        ];
        $erreurs = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('modele-acte', (string) $request->request->get('_token'))) {
                $erreurs[] = 'Jeton de sécurité invalide, recommencez.';
            } elseif ($request->request->get('action') === 'supprimer') {
                if ($modele) {
                    $em->remove($modele);
                    $em->flush();
                }
                $this->addFlash('success', 'Le modèle propre à cette chambre est supprimé : le modèle commun s\'applique.');

                return $this->redirectToRoute('signature_modeles');
            } else {
                $valeurs = [
                    'titre' => trim((string) $request->request->get('titre')),
                    'contenu' => $appActeSanitizer->sanitize((string) $request->request->get('contenu')),
                ];
                if ($valeurs['titre'] === '' || trim(strip_tags($valeurs['contenu'])) === '') {
                    $erreurs[] = 'Le titre et le texte du modèle sont obligatoires.';
                } else {
                    $modele ??= (new ModeleActe())->setType($type)->setStructure($chambre);
                    $modele->setTitre(mb_substr($valeurs['titre'], 0, 255))->setContenu($valeurs['contenu'])->marquerModifie($gec);
                    $em->persist($modele);
                    $em->flush();
                    $this->addFlash('success', 'Le modèle est enregistré : il servira aux prochains actes rédigés.');

                    return $this->redirectToRoute('signature_modeles');
                }
            }
        }

        return $this->render('signature/modele_edit.html.twig', [
            'type' => $type,
            'chambre' => $chambre,
            'modele' => $modele,
            'valeurs' => $valeurs,
            'erreurs' => $erreurs,
            'balises' => ModelesActes::BALISES[$type],
        ], new Response(null, $erreurs ? 422 : 200));
    }

    /** @return Structure[] les chambres juridictionnelles (mêmes codes que les formulaires de dossier) */
    private function chambres(StructureRepository $structures): array
    {
        return $structures->findBy(['codeStructure' => ['CJ', 'CA']], ['name' => 'ASC']);
    }

    private function signataire(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->autorite->peutSigner($user)) {
            throw $this->createAccessDeniedException('Réservé au greffier en chef et à son intérimaire en fonction.');
        }

        return $user;
    }

    private function greffierEnChef(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || !AutoriteSignature::estGreffierEnChef($user)) {
            throw $this->createAccessDeniedException('Réservé au greffier en chef.');
        }

        return $user;
    }
}
