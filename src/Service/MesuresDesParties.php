<?php

namespace App\Service;

use App\Entity\Dossier;
use App\Entity\Instructions;
use App\Entity\MesuresInstructions;
use App\Entity\Partie;
use App\Entity\ReponseMesuresInstructions;
use App\Entity\User;
use App\Repository\InstructionsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Mesures d'instruction que les parties exécutent elles-mêmes en ligne, enchaînées automatiquement :
 * - « Paiement de consignation » : terminée par le paiement ; le paiement prescrit aussitôt le mémoire ampliatif.
 * - « Production de mémoire ampliatif » : terminée par le dépôt du mémoire, qui prescrit le mémoire en défense.
 * - « Production de mémoire en défense » (deux mois ; « … (matière pénale) » : un mois, selon la section du dossier) :
 *   terminée par le dépôt du mémoire, communiqué ensuite au requérant (sans réplique). Faute de mémoire dans le
 *   délai, elle ne bloque plus la clôture de l'instruction : le défendeur est forclos.
 *
 * Les mesures sont prescrites au nom du rapporteur du dossier, avec le délai paramétré pour chaque instruction
 * (écran « Mesures d'instruction ») ; une instruction désactivée n'est plus prescrite automatiquement.
 * Le greffier est averti de chaque mesure prescrite et de chaque pièce déposée en ligne.
 */
class MesuresDesParties
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InstructionsRepository $instructions,
        private readonly MailService $mailService,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * La consignation est payée (sans flush) : la mesure de consignation est terminée et le mémoire ampliatif
     * prescrit. Retourne la mesure de mémoire ampliatif créée, ou null.
     */
    public function consignationPayee(Dossier $dossier, string $mode): ?MesuresInstructions
    {
        foreach ($this->mesures($dossier, Instructions::PAIEMENT_CONSIGNATION) as $mesure) {
            $this->terminer($mesure, sprintf('Consignation payée en ligne (%s) le %s.', $mode, $this->maintenant()));
        }

        if ($dossier->isMemoireAmpliatif()) {
            return null;
        }

        return $this->prescrire($dossier, $this->instructions->findOneBy(['libelle' => Instructions::MEMOIRE_AMPLIATIF]), 'Requérant',
            'Mesure prescrite automatiquement après le paiement de la consignation.');
    }

    /**
     * Le mémoire ampliatif vient d'être déposé (sans flush) : les mesures « mémoire ampliatif » encore ouvertes sont
     * terminées.
     *
     * @return MesuresInstructions[] mesures terminées
     */
    public function memoireDepose(Dossier $dossier, bool $parLeRequerant): array
    {
        $texte = sprintf('Mémoire ampliatif déposé %s le %s.', $parLeRequerant ? 'en ligne par le requérant' : 'au greffe', $this->maintenant());

        return $this->terminerToutes($dossier, Instructions::MEMOIRE_AMPLIATIF, $texte);
    }

    /**
     * Le mémoire ampliatif est au dossier (sans flush) : il est communiqué au défendeur, qui doit produire son
     * mémoire en défense dans le délai paramétré. Retourne la mesure créée, ou null.
     */
    public function prescrireLaDefense(Dossier $dossier): ?MesuresInstructions
    {
        if ($dossier->isMemoireEnDefense() || !$dossier->getDefendeur() || $this->mesuresDeDefense($dossier)) {
            return null;
        }

        return $this->prescrire($dossier, $this->instructionDeDefense($dossier), 'Défendeur',
            'Mesure prescrite automatiquement après le dépôt du mémoire ampliatif : le greffe communique le mémoire au défendeur et lui remet son code de suivi.');
    }

    /**
     * Le mémoire en défense vient d'être déposé (sans flush) : les mesures « mémoire en défense » encore ouvertes
     * sont terminées.
     *
     * @return MesuresInstructions[] mesures terminées
     */
    public function defenseDeposee(Dossier $dossier, bool $parLeDefendeur): array
    {
        $texte = sprintf('Mémoire en défense déposé %s le %s.', $parLeDefendeur ? 'en ligne par le défendeur' : 'au greffe', $this->maintenant());

        return array_values(array_filter($this->mesuresDeDefense($dossier), fn (MesuresInstructions $m) => $this->terminer($m, $texte)));
    }

    /**
     * À la clôture de l'instruction (sans flush) : le défendeur qui n'a pas conclu dans le délai est forclos ; ses
     * mesures de mémoire en défense sont terminées sans réponse.
     */
    public function forclore(Dossier $dossier): void
    {
        foreach ($this->mesuresDeDefense($dossier) as $mesure) {
            if ($mesure->isDelaiExpire()) {
                $this->terminer($mesure, sprintf('Délai expiré le %s sans mémoire en défense. Instruction close le %s.',
                    $mesure->getTermineAt()->format('d/m/Y'), $this->maintenant()), false);
            }
        }
    }

    /** Avertit le greffier du dossier qu'une partie a exécuté une mesure en ligne (pièce déposée, paiement). */
    public function avertirDuDepot(Dossier $dossier, string $piece, \DateTimeInterface $date, string $partie = 'le requérant'): void
    {
        $greffier = $this->membre($dossier, 'GREFFIER');
        if (!$greffier) {
            return;
        }
        $this->mailService->sendEmail($greffier->getUserIdentifier(), $piece . ' — ' . $this->numero($dossier), 'piece_deposee.html.twig', [
            'greffier' => $greffier->getUserInformations(),
            'partie' => $partie,
            'numeroRecours' => $this->numero($dossier),
            'piece' => $piece,
            'date' => $date,
            'lien' => $this->urlGenerator->generate('greffier_mesures_instructions_dossier_list', ['id' => $dossier->getId()], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    /** Avertit le greffier d'une mesure prescrite automatiquement, comme pour une mesure prescrite par le rapporteur. */
    public function avertirDeLaMesure(MesuresInstructions $mesure): void
    {
        $this->mailService->sendEmail($mesure->getGreffier()->getUserIdentifier(), 'Nouvelle Mesure d\'instruction', 'mail_new_instruction.html.twig', [
            'greffier' => $mesure->getGreffier()->getUserInformations(),
            'numeroRecours' => $this->numero($mesure->getDossier()),
            'mesureInstruction' => $mesure->getInstruction()->getLibelle(),
            'lien' => $this->urlGenerator->generate('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    /**
     * Communique le mémoire en défense au requérant et à ses avocats, pour information : aucune réplique n'est
     * prévue. Seules les adresses connues reçoivent le courriel ; le mémoire reste consultable sur la page de suivi.
     */
    public function communiquerLaDefense(Dossier $dossier): void
    {
        $requerant = $dossier->getRequerant();
        if (!$requerant) {
            return;
        }
        $destinataires = [];
        if ($requerant->getEmail()) {
            $destinataires[$requerant->getEmail()] = $this->nom($requerant);
        }
        foreach ($requerant->getConseiller() as $avocat) {
            if ($avocat->getEmail()) {
                $destinataires[$avocat->getEmail()] = trim('Me ' . $avocat->getNomAvocat() . ' ' . $avocat->getPrenomAvocat());
            }
        }

        foreach ($destinataires as $email => $nom) {
            try {
                $this->mailService->sendEmail($email, 'Mémoire en défense communiqué — ' . $this->numero($dossier), 'memoire_communique.html.twig', [
                    'destinataire' => $nom,
                    'numeroRecours' => $this->numero($dossier),
                    'piece' => 'Mémoire en défense',
                    'date' => $dossier->getDateMemoireEnDefense() ?? new \DateTimeImmutable(),
                    'lien' => $this->urlGenerator->generate('front_recours_status', [], UrlGeneratorInterface::ABSOLUTE_URL),
                ]);
            } catch (\Throwable $e) {
                $this->logger->error('Mémoire en défense non communiqué par courriel', ['dossier' => (string) $dossier->getId(), 'exception' => $e]);
            }
        }
    }

    /**
     * Prescrit la mesure (sans flush) ; null si l'instruction manque ou est désactivée, si la mesure existe déjà,
     * si l'instruction du dossier est close ou si le dossier n'a pas de greffier.
     */
    private function prescrire(Dossier $dossier, ?Instructions $instruction, string $partie, string $observations): ?MesuresInstructions
    {
        if (!$instruction || $instruction->isActive() === false || $dossier->isFinMesuresInstruction() || $this->mesures($dossier, $instruction->getLibelle())) {
            return null;
        }
        $greffier = $this->membre($dossier, 'GREFFIER');
        if (!$greffier) {
            $this->logger->warning('Mesure non prescrite automatiquement : aucun greffier affecté', ['dossier' => (string) $dossier->getId(), 'mesure' => $instruction->getLibelle()]);

            return null;
        }

        $creation = new \DateTime();
        $mesure = (new MesuresInstructions())
            ->setDossier($dossier)
            ->setInstruction($instruction)
            ->setGreffier($greffier)
            ->setConseillerRapporteur($this->membre($dossier, 'CONSEILLER RAPPORTEUR'))
            ->setPartiesConcernes($partie)
            ->setObservations($observations)
            ->setEtat('EN COURS')
            ->setCreatedAt($creation)
            ->setTermineAt($instruction->echeance($creation));
        $dossier->addMesuresInstruction($mesure);
        $this->em->persist($mesure);

        return $mesure;
    }

    /**
     * L'instruction « mémoire en défense » de la matière du dossier (pénale : un mois ; autres : deux mois), créée avec
     * le délai par défaut si le paramétrage ne l'a pas encore.
     */
    private function instructionDeDefense(Dossier $dossier): Instructions
    {
        [$libelle, $delai] = $dossier->isMatierePenale()
            ? [Instructions::MEMOIRE_EN_DEFENSE_PENAL, Instructions::DELAI_MEMOIRE_EN_DEFENSE_PENAL]
            : [Instructions::MEMOIRE_EN_DEFENSE, Instructions::DELAI_MEMOIRE_EN_DEFENSE];
        $instruction = $this->instructions->findOneBy(['libelle' => $libelle]);
        if (!$instruction) {
            $instruction = (new Instructions())->setLibelle($libelle)->setDelais($delai)->setUniteDelai(Instructions::UNITE_MOIS)->setActive(true);
            $this->em->persist($instruction);
        }

        return $instruction;
    }

    /** @return MesuresInstructions[] mesures qui attendent le mémoire en défense (production, mise en demeure) */
    private function mesuresDeDefense(Dossier $dossier): array
    {
        return array_values(array_filter(
            $dossier->getMesuresInstructions()->toArray(),
            fn (MesuresInstructions $m) => $m->getInstruction()?->attendLeMemoireEnDefense() ?? false,
        ));
    }

    /** @return MesuresInstructions[] mesures terminées */
    private function terminerToutes(Dossier $dossier, string $libelle, string $texte): array
    {
        return array_values(array_filter(
            $this->mesures($dossier, $libelle),
            fn (MesuresInstructions $m) => $this->terminer($m, $texte),
        ));
    }

    /** Termine la mesure (réponse du greffe créée au besoin) ; false si elle l'était déjà. */
    private function terminer(MesuresInstructions $mesure, string $texte, bool $executee = true): bool
    {
        $reponse = $mesure->getReponses();
        if ($reponse?->isTermine()) {
            return false;
        }
        if (!$reponse) {
            $reponse = (new ReponseMesuresInstructions())->setMesure($mesure);
            $mesure->setReponses($reponse);
        }
        $reponse->setTermine(true)->setReponse(trim($reponse->getReponse() . "\n" . $texte));
        if ($executee) {
            $reponse->setReponsePartie(true);
            $mesure->setEtat('EXECUTE');
        }
        $this->em->persist($reponse);

        return true;
    }

    /** @return MesuresInstructions[] */
    private function mesures(Dossier $dossier, string $libelle): array
    {
        return array_values(array_filter(
            $dossier->getMesuresInstructions()->toArray(),
            fn (MesuresInstructions $m) => $m->getInstruction()?->getLibelle() === $libelle,
        ));
    }

    private function membre(Dossier $dossier, string $profil): ?User
    {
        foreach ($dossier->getUserDossiers() as $membre) {
            if ($membre->getProfil() === $profil && $membre->getUser()) {
                return $membre->getUser();
            }
        }

        return null;
    }

    private function nom(Partie $partie): string
    {
        return $partie->getType() === 'moral' ? (string) $partie->getIntitule() : trim($partie->getNom() . ' ' . $partie->getPrenoms());
    }

    private function numero(Dossier $dossier): string
    {
        return $dossier->getReferenceDossier() ?? $dossier->getCodeSuivi() ?? '';
    }

    private function maintenant(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Porto-Novo')))->format('d/m/Y à H\hi');
    }
}
