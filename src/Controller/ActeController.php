<?php

namespace App\Controller;

use App\Entity\Acte;
use App\Entity\Audience;
use App\Entity\Dossier;
use App\Entity\Partie;
use App\Entity\User;
use App\Repository\ActeRepository;
use App\Repository\UserDossierRepository;
use App\Service\Actes\ActePdf;
use App\Service\Actes\ModelesActes;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Actes du greffe signés par le greffier en chef : rédaction par le greffier, soumission, envoi aux parties.
 * La signature elle-même est dans SignatureActeController. Tout le greffe (greffiers, greffier en chef) peut
 * consulter les actes ; seul leur rédacteur les modifie, les transmet et les envoie.
 */
#[Route(path: '/actes')]
#[IsGranted(new \Symfony\Component\ExpressionLanguage\Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
class ActeController extends AbstractController
{
    public function __construct(private readonly HtmlSanitizerInterface $appActeSanitizer)
    {
    }

    #[Route(path: '', name: 'acte_index', methods: ['GET'])]
    public function index(ActeRepository $actes): Response
    {
        return $this->render('acte/index.html.twig', [
            'actes' => $actes->redigesPar($this->utilisateur()),
        ]);
    }

    #[Route(path: '/communication/dossier/{id}', name: 'acte_communication_new', methods: ['GET', 'POST'])]
    public function nouvelleCommunication(Request $request, Dossier $dossier, ModelesActes $modeles, UserDossierRepository $userDossiers, EntityManagerInterface $em, ValidatorInterface $validator): Response
    {
        $this->verifierGreffierDuDossier($dossier, $userDossiers);
        $acte = $modeles->communication($dossier, $this->utilisateur());

        return $this->rediger($request, $acte, $em, $validator);
    }

    #[Route(path: '/role/audience/{id}', name: 'acte_role_new', methods: ['GET', 'POST'])]
    public function nouveauRole(Request $request, Audience $audience, ModelesActes $modeles, UserDossierRepository $userDossiers, EntityManagerInterface $em, ValidatorInterface $validator): Response
    {
        if (!$this->isGranted('ROLE_GREFFIER_EN_CHEF')) {
            $greffierDUneAffaire = false;
            foreach ($audience->getDossiers() as $dossier) {
                $greffierDUneAffaire = $greffierDUneAffaire || $userDossiers->findOneBy(['dossier' => $dossier, 'user' => $this->getUser(), 'profil' => 'GREFFIER']) !== null;
            }
            if (!$greffierDUneAffaire) {
                throw $this->createAccessDeniedException('Seul le greffier d\'une affaire de cette audience en rédige le rôle.');
            }
        }
        $acte = $modeles->role($audience, $this->utilisateur());

        return $this->rediger($request, $acte, $em, $validator);
    }

    #[Route(path: '/{id}/modifier', name: 'acte_edit', methods: ['GET', 'POST'])]
    public function modifier(Request $request, Acte $acte, EntityManagerInterface $em, ValidatorInterface $validator): Response
    {
        $this->verifierRedacteur($acte);
        if (!$acte->estModifiable()) {
            $this->addFlash('error', 'Cet acte n\'est plus modifiable : il est ' . mb_strtolower($acte->getStatutLibelle()) . '.');
            return $this->redirectToRoute('acte_show', ['id' => $acte->getId()]);
        }

        return $this->rediger($request, $acte, $em, $validator);
    }

    #[Route(path: '/{id}', name: 'acte_show', methods: ['GET'])]
    public function show(Acte $acte): Response
    {

        return $this->render('acte/show.html.twig', [
            'acte' => $acte,
            'code' => ActePdf::formaterCode($acte->getCodeVerification()),
            'est_redacteur' => $acte->getRedigePar() === $this->getUser(),
        ]);
    }

    #[Route(path: '/{id}/soumettre', name: 'acte_soumettre', methods: ['POST'])]
    public function soumettre(Request $request, Acte $acte, EntityManagerInterface $em): Response
    {
        $this->verifierRedacteur($acte);
        if (!$this->isCsrfTokenValid('soumettre' . $acte->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, recommencez.');
        } elseif (!$acte->estModifiable()) {
            $this->addFlash('error', 'Cet acte a déjà été transmis.');
        } else {
            $acte->soumettre();
            $em->flush();
            $this->addFlash('success', 'L\'acte est transmis au greffier en chef pour signature.');
        }

        return $this->redirectToRoute('acte_show', ['id' => $acte->getId()]);
    }

    /** Aperçu du projet (filigrane, sans signature) : rédacteur et signataires. */
    #[Route(path: '/{id}/apercu', name: 'acte_apercu', methods: ['GET'])]
    public function apercu(Acte $acte, ActePdf $pdf): Response
    {

        return $this->pdf($acte->estSigne() ? (string) $pdf->signe($acte) : $pdf->projet($acte), $acte, $acte->estSigne() ? 'acte' : 'projet');
    }

    #[Route(path: '/{id}/pdf', name: 'acte_pdf', methods: ['GET'])]
    public function telecharger(Acte $acte, ActePdf $pdf): Response
    {
        $contenu = $acte->estSigne() ? $pdf->signe($acte) : null;
        if ($contenu === null) {
            throw $this->createNotFoundException('Aucun acte signé.');
        }

        return $this->pdf($contenu, $acte, 'acte', true);
    }

    /** Envoi de l'acte signé aux parties (et à leurs avocats) par courriel, avec le PDF en pièce jointe. */
    #[Route(path: '/{id}/envoyer', name: 'acte_envoyer', methods: ['GET', 'POST'])]
    public function envoyer(Request $request, Acte $acte, ActePdf $pdf, MailerInterface $mailer, EntityManagerInterface $em): Response
    {
        $this->verifierRedacteur($acte);
        if (!$acte->estSigne()) {
            $this->addFlash('error', 'L\'acte doit d\'abord être signé par le greffier en chef.');
            return $this->redirectToRoute('acte_show', ['id' => $acte->getId()]);
        }
        $destinataires = $this->destinatairesPossibles($acte);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('envoyer' . $acte->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Jeton de sécurité invalide, recommencez.');
                return $this->redirectToRoute('acte_envoyer', ['id' => $acte->getId()]);
            }
            $choisis = array_values(array_intersect(array_keys($destinataires), (array) $request->request->all('destinataires')));
            $horsPlateforme = $request->request->getBoolean('hors_plateforme');
            if ($choisis === [] && !$horsPlateforme) {
                $this->addFlash('error', 'Choisissez au moins un destinataire, ou indiquez que l\'acte a été remis hors de la plateforme.');
                return $this->redirectToRoute('acte_envoyer', ['id' => $acte->getId()]);
            }
            $contenu = (string) $pdf->signe($acte);
            foreach ($choisis as $adresse) {
                $mailer->send((new TemplatedEmail())
                    ->from(new Address($this->getParameter('app.mail_expediteur'), 'Greffe de la Cour suprême'))
                    ->to($adresse)
                    ->subject($acte->getTitre() . ($acte->getDossier() ? ' — dossier ' . $acte->getDossier()->getReferenceDossier() : ''))
                    ->htmlTemplate('mailer/acte_envoye.html.twig')
                    ->context([
                        'acte' => $acte,
                        'code' => ActePdf::formaterCode($acte->getCodeVerification()),
                        'lien_verification' => $this->generateUrl('acte_verification', ['code' => $acte->getCodeVerification()], UrlGeneratorInterface::ABSOLUTE_URL),
                    ])
                    ->attach($contenu, $this->nomFichier($acte, 'acte'), 'application/pdf'));
            }
            $acte->marquerEnvoye($horsPlateforme ? array_merge($choisis, ['Remis hors plateforme (courrier, main propre)']) : $choisis);
            $em->flush();
            $this->addFlash('success', $choisis !== []
                ? 'L\'acte a été envoyé à ' . \count($choisis) . ' destinataire(s).'
                : 'La remise de l\'acte hors plateforme est enregistrée.');

            return $this->redirectToRoute('acte_show', ['id' => $acte->getId()]);
        }

        return $this->render('acte/envoyer.html.twig', [
            'acte' => $acte,
            'destinataires' => $destinataires,
        ]);
    }

    private function rediger(Request $request, Acte $acte, EntityManagerInterface $em, ValidatorInterface $validator): Response
    {
        $erreurs = [];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('rediger-acte', (string) $request->request->get('_token'))) {
                $erreurs[] = 'Jeton de sécurité invalide, recommencez.';
            } else {
                $acte->setTitre(trim((string) $request->request->get('titre')));
                $acte->setContenu($this->appActeSanitizer->sanitize((string) $request->request->get('contenu')));
                $acte->marquerModifie();
                foreach ($validator->validate($acte) as $violation) {
                    $erreurs[] = $violation->getMessage();
                }
                if ($erreurs === []) {
                    $soumettre = $request->request->get('action') === 'soumettre';
                    if ($soumettre) {
                        $acte->soumettre();
                    }
                    $em->persist($acte);
                    $em->flush();
                    $this->addFlash('success', $soumettre
                        ? 'L\'acte est enregistré et transmis au greffier en chef pour signature.'
                        : 'Le brouillon est enregistré.');

                    return $this->redirectToRoute('acte_show', ['id' => $acte->getId()]);
                }
            }
        }

        return $this->render('acte/rediger.html.twig', [
            'acte' => $acte,
            'erreurs' => $erreurs,
            'balises' => ModelesActes::BALISES[$acte->getType()],
        ], new Response(null, $erreurs ? 422 : 200));
    }

    /** @return array<string, string> adresse => description */
    private function destinatairesPossibles(Acte $acte): array
    {
        $dossiers = $acte->getDossier() ? [$acte->getDossier()] : ($acte->getAudience()?->getDossiers()->toArray() ?? []);
        $adresses = [];
        foreach ($dossiers as $dossier) {
            foreach (['requérant' => $dossier->getRequerant(), 'défendeur' => $dossier->getDefendeur()] as $qualite => $partie) {
                if (!$partie instanceof Partie) {
                    continue;
                }
                $nom = ModelesActes::nomPartie($partie);
                $prefixe = \count($dossiers) > 1 ? $dossier->getReferenceDossier() . ' — ' : '';
                if ($partie->getEmail()) {
                    $adresses[mb_strtolower(trim($partie->getEmail()))] ??= $prefixe . ucfirst($qualite) . ' : ' . $nom;
                }
                foreach ($partie->getConseiller() as $conseil) {
                    if ($conseil->getEmail()) {
                        $adresses[mb_strtolower(trim($conseil->getEmail()))] ??= $prefixe . 'Avocat du ' . $qualite . ' : Me ' . trim($conseil->getNomAvocat() . ' ' . $conseil->getPrenomAvocat());
                    }
                }
            }
        }

        return array_filter($adresses, static fn ($d, $adresse) => filter_var($adresse, FILTER_VALIDATE_EMAIL) !== false, ARRAY_FILTER_USE_BOTH);
    }

    private function verifierGreffierDuDossier(Dossier $dossier, UserDossierRepository $userDossiers): void
    {
        if ($this->isGranted('ROLE_GREFFIER_EN_CHEF')) {
            return;
        }
        if (!$userDossiers->findOneBy(['dossier' => $dossier, 'user' => $this->getUser(), 'profil' => 'GREFFIER'])) {
            throw $this->createAccessDeniedException('Seul le greffier du dossier rédige ses actes.');
        }
    }

    private function verifierRedacteur(Acte $acte): void
    {
        if ($acte->getRedigePar() !== $this->getUser()) {
            throw $this->createAccessDeniedException('Seul le greffier qui a rédigé cet acte peut le modifier ou l\'envoyer.');
        }
    }

    private function pdf(string $contenu, Acte $acte, string $prefixe, bool $telechargement = false): Response
    {
        return new Response($contenu, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($telechargement ? 'attachment' : 'inline') . '; filename="' . $this->nomFichier($acte, $prefixe) . '"',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    private function nomFichier(Acte $acte, string $prefixe): string
    {
        $base = $acte->getDossier()?->getReferenceDossier() ?? $acte->getAudience()?->getDateAudience()?->format('Y-m-d') ?? 'acte';

        return $prefixe . '-' . $acte->getType() . '-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $base) . '.pdf';
    }

    private function utilisateur(): User
    {
        /** @var User $user */
        $user = $this->getUser();

        return $user;
    }
}
