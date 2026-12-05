<?php

namespace App\Service;

use App\Entity\Dossier;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Envoi du code de suivi du requérant après le dépôt du recours : au requérant, et à ses avocats
 * choisis dans l'annuaire du barreau (email vérifié par l'Ordre).
 * Un avocat saisi librement ne le reçoit pas : son email n'a été vérifié par personne.
 * Le code du défendeur n'est jamais envoyé ici : il est remis par le greffe (CodeDefendeurController).
 */
class EnvoiCodeSuivi
{
    public function __construct(
        private readonly MailService $mailService,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return list<string> emails des avocats prévenus */
    public function envoyerAuRequerant(Dossier $dossier): array
    {
        $requerant = $dossier->getRequerant();
        $code = $dossier->getCodeSuivi();
        if (!$requerant || !$code) {
            return [];
        }
        $lien = $this->urlGenerator->generate('front_recours_status', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $nomRequerant = trim($requerant->getPrenoms() . ' ' . $requerant->getNom());

        if ($requerant->getEmail()) {
            $this->mailService->sendEmail($requerant->getEmail(), 'Votre recours a été bien enregistré', 'resume.html.twig', [
                'requerent' => $nomRequerant,
                'codeSuivi' => $code,
                'lien' => $lien,
            ]);
        }

        $prevenus = [];
        foreach ($requerant->getConseiller() as $conseiller) {
            $email = $conseiller->getAvocatBarreau()?->getEmail();
            if (!$email || in_array($email, $prevenus, true) || $email === mb_strtolower((string) $requerant->getEmail())) {
                continue;
            }
            try {
                $this->mailService->sendEmail($email, 'Code de suivi du recours de ' . $nomRequerant, 'notification_simple.html.twig', [
                    'titre' => 'Recours déposé pour votre client',
                    'destinataire' => 'Maître ' . $conseiller->getAvocatBarreau()->getNom(),
                    'lignes' => [
                        'Vous avez été désigné(e) comme conseil de ' . $nomRequerant . ' dans un recours déposé devant la Cour suprême'
                            . ($dossier->getReferenceDossier() ? ' (dossier ' . $dossier->getReferenceDossier() . ')' : '') . '.',
                        'Le code ci-dessous permet de suivre le dossier en ligne, de payer la consignation, de déposer le mémoire ampliatif et les observations.',
                        'Si vous ne représentez pas cette partie, merci d\'en informer le greffe de la Cour suprême.',
                    ],
                    'code' => CodeGenerator::formater($code),
                    'lien' => $lien,
                    'libelle_lien' => 'Suivre le dossier',
                ]);
                $prevenus[] = $email;
            } catch (\Throwable $e) {
                // Le recours est enregistré : un email non parti ne doit pas faire échouer le dépôt.
                $this->logger->error('Code de suivi non envoyé à l\'avocat du requérant', ['dossier' => (string) $dossier->getId(), 'exception' => $e]);
            }
        }

        return $prevenus;
    }
}
