<?php

namespace App\Service;

use App\Entity\Dossier;
use App\Entity\Instructions;
use App\Entity\MesuresInstructions;
use App\Entity\ReponseMesuresInstructions;
use App\Entity\User;
use App\Repository\InstructionsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Mesures d'instruction que le requérant exécute lui-même en ligne :
 * - « Paiement de consignation » : terminée par le paiement ; le greffier en est averti. Le paiement prescrit
 *   aussitôt la mesure suivante, « Production de mémoire ampliatif », avec le délai paramétré pour cette mesure,
 *   au nom du rapporteur du dossier ; le greffier en est averti.
 * - « Production de mémoire ampliatif » : terminée par le dépôt du mémoire ; si le requérant l'a déposé en ligne,
 *   le greffier en est averti.
 */
class MesuresDuRequerant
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

        return $this->prescrireLeMemoire($dossier);
    }

    /**
     * Le mémoire vient d'être déposé (sans flush) : les mesures « mémoire ampliatif » encore ouvertes sont terminées.
     *
     * @return MesuresInstructions[] mesures terminées
     */
    public function memoireDepose(Dossier $dossier, bool $parLeRequerant): array
    {
        $texte = sprintf('Mémoire ampliatif déposé %s le %s.', $parLeRequerant ? 'en ligne par le requérant' : 'au greffe', $this->maintenant());

        return array_values(array_filter(
            $this->mesures($dossier, Instructions::MEMOIRE_AMPLIATIF),
            fn (MesuresInstructions $m) => $this->terminer($m, $texte),
        ));
    }

    /** Avertit le greffier du dossier que le requérant a exécuté une mesure en ligne (pièce déposée, paiement). */
    public function avertirDuDepot(Dossier $dossier, string $piece, \DateTimeInterface $date): void
    {
        $greffier = $this->membre($dossier, 'GREFFIER');
        if (!$greffier) {
            return;
        }
        $this->mailService->sendEmail($greffier->getUserIdentifier(), $piece . ' — ' . $this->numero($dossier), 'piece_deposee.html.twig', [
            'greffier' => $greffier->getUserInformations(),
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
     * Prescrit le mémoire ampliatif (sans flush) ; null si la mesure existe déjà, si le mémoire est déjà déposé,
     * si l'instruction est close ou si le dossier n'a pas de greffier.
     */
    private function prescrireLeMemoire(Dossier $dossier): ?MesuresInstructions
    {
        $instruction = $this->instructions->findOneBy(['libelle' => Instructions::MEMOIRE_AMPLIATIF]);
        if (!$instruction || $dossier->isMemoireAmpliatif() || $dossier->isFinMesuresInstruction() || $this->mesures($dossier, Instructions::MEMOIRE_AMPLIATIF)) {
            return null;
        }
        $greffier = $this->membre($dossier, 'GREFFIER');
        if (!$greffier) {
            $this->logger->warning('Mémoire ampliatif non prescrit après la consignation : aucun greffier affecté', ['dossier' => (string) $dossier->getId()]);

            return null;
        }

        $creation = new \DateTime();
        $mesure = (new MesuresInstructions())
            ->setDossier($dossier)
            ->setInstruction($instruction)
            ->setGreffier($greffier)
            ->setConseillerRapporteur($this->membre($dossier, 'CONSEILLER RAPPORTEUR'))
            ->setPartiesConcernes('Requérant')
            ->setObservations('Mesure prescrite automatiquement après le paiement de la consignation.')
            ->setEtat('EN COURS')
            ->setCreatedAt($creation)
            ->setTermineAt((clone $creation)->modify('+' . (int) $instruction->getDelais() . ' days'));
        $dossier->addMesuresInstruction($mesure);
        $this->em->persist($mesure);

        return $mesure;
    }

    /** Termine la mesure (réponse du greffe créée au besoin) ; false si elle l'était déjà. */
    private function terminer(MesuresInstructions $mesure, string $texte): bool
    {
        $reponse = $mesure->getReponses();
        if ($reponse?->isTermine()) {
            return false;
        }
        if (!$reponse) {
            $reponse = (new ReponseMesuresInstructions())->setMesure($mesure);
            $mesure->setReponses($reponse);
        }
        $reponse->setTermine(true)->setReponsePartie(true)->setReponse($texte);
        $mesure->setEtat('EXECUTE');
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

    private function numero(Dossier $dossier): string
    {
        return $dossier->getReferenceDossier() ?? $dossier->getCodeSuivi() ?? '';
    }

    private function maintenant(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Porto-Novo')))->format('d/m/Y à H\hi');
    }
}
