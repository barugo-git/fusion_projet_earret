<?php

namespace App\Service;

use App\Entity\Arrets;
use App\Entity\NotificationArret;
use App\Entity\Partie;
use App\Entity\User;
use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Notification de l'arrêt aux parties et au Parquet général (manuel 4.1.2, 4.2, 4.3).
 *
 * Au dépôt de l'arrêt, une notification est préparée pour chaque destinataire : le requérant, le défendeur, leurs
 * avocats, le procureur général et l'avocat général du dossier. Ceux dont l'adresse est connue reçoivent l'arrêt par
 * courriel ; les autres restent « à notifier » jusqu'à ce que le greffe enregistre la notification faite autrement.
 */
class NotificationDesArrets
{
    public function __construct(
        private readonly MailService $mailService,
        private readonly UserRepository $users,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Prépare les notifications de l'arrêt (sans flush) et envoie le courriel aux destinataires dont l'adresse est
     * connue. Un arrêt déjà préparé ne l'est pas une seconde fois.
     *
     * @return array{0: int, 1: int} [notifiés par courriel, restant à notifier par le greffe]
     */
    public function notifier(Arrets $arret, ?User $greffier): array
    {
        if ($arret->getNotifications()->isEmpty()) {
            foreach ($this->destinataires($arret) as [$qualite, $nom, $email]) {
                $arret->addNotification(new NotificationArret($arret, $qualite, $nom, $email));
            }
        }

        $envoyes = 0;
        foreach ($arret->getNotificationsAFaire() as $notification) {
            if ($notification->getEmail() && $this->envoyer($notification, $greffier)) {
                ++$envoyes;
            }
        }

        return [$envoyes, count($arret->getNotificationsAFaire())];
    }

    /** Envoie le courriel d'une notification ; en cas d'échec, la notification reste à faire avec le motif. */
    public function envoyer(NotificationArret $notification, ?User $greffier): bool
    {
        $arret = $notification->getArret();
        $dossier = $arret->getDossier();
        $parquet = in_array($notification->getQualite(), [NotificationArret::QUALITE_PROCUREUR_GENERAL, NotificationArret::QUALITE_AVOCAT_GENERAL], true);

        try {
            $this->mailService->envoyer((string) $notification->getEmail(), 'Notification de l\'arrêt' . ($arret->getNumArret() ? ' n° ' . $arret->getNumArret() : '') . ' — dossier ' . $dossier?->getReferenceDossier(), 'arret_notifie.html.twig', [
                'destinataire' => $notification->getDestinataire(),
                'qualite' => $notification->getQualite(),
                'arret' => $arret,
                'dossier' => $dossier,
                'lien_suivi' => $parquet ? null : $this->urls->generate('front_recours_status', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
            $notification->notifier(NotificationArret::MODE_COURRIEL, new \DateTimeImmutable(), $greffier, 'Envoyé à ' . $notification->getEmail());

            return true;
        } catch (\Throwable $e) {
            $notification->setObservation('Échec de l\'envoi du courriel à ' . $notification->getEmail() . ' : à notifier autrement.');
            $this->logger->error('Arrêt non notifié par courriel', ['arret' => (string) $arret->getId(), 'exception' => $e]);

            return false;
        }
    }

    /** @return list<array{0: string, 1: string, 2: ?string}> [qualité, nom, email] */
    private function destinataires(Arrets $arret): array
    {
        $dossier = $arret->getDossier();
        $liste = [];
        foreach ([
            [$dossier?->getRequerant(), NotificationArret::QUALITE_REQUERANT, NotificationArret::QUALITE_AVOCAT_REQUERANT],
            [$dossier?->getDefendeur(), NotificationArret::QUALITE_DEFENDEUR, NotificationArret::QUALITE_AVOCAT_DEFENDEUR],
        ] as [$partie, $qualite, $qualiteAvocat]) {
            if (!$partie instanceof Partie) {
                continue;
            }
            $liste[] = [$qualite, $this->nom($partie), $partie->getEmail()];
            foreach ($partie->getConseiller() as $conseiller) {
                $annuaire = $conseiller->getAvocatBarreau();
                $nom = $annuaire ? $annuaire->getLibelle() : trim('Me ' . $conseiller->getNomAvocat() . ' ' . $conseiller->getPrenomAvocat());
                if (trim($nom) === 'Me') {
                    continue;
                }
                $liste[] = [$qualiteAvocat, $nom, $annuaire?->getEmail() ?: $conseiller->getEmail()];
            }
        }

        foreach ($this->users->findBy(['titre' => 'PROCUREUR GENERAL', 'actif' => true]) as $procureur) {
            $liste[] = [NotificationArret::QUALITE_PROCUREUR_GENERAL, $procureur->getFullName(), $procureur->getEmail()];
        }
        foreach ($dossier?->getUserDossiers() ?? [] as $membre) {
            if ($membre->getProfil() === 'AVOCAT GENERAL' && $membre->getUser()) {
                $liste[] = [NotificationArret::QUALITE_AVOCAT_GENERAL, $membre->getUser()->getFullName(), $membre->getUser()->getEmail()];
            }
        }

        // Chaque qualité garde sa ligne au registre, même si deux destinataires partagent une adresse ; seuls les
        // doublons d'une même qualité (avocat inscrit deux fois pour la même partie…) sont écartés.
        $vus = [];

        return array_values(array_filter($liste, function (array $d) use (&$vus) {
            $cle = $d[0] . '|' . ($d[2] ? mb_strtolower($d[2]) : mb_strtolower($d[1]));
            if (isset($vus[$cle])) {
                return false;
            }
            $vus[$cle] = true;

            return true;
        }));
    }

    private function nom(Partie $partie): string
    {
        $nom = $partie->getType() === 'moral' ? (string) $partie->getIntitule() : trim($partie->getNom() . ' ' . $partie->getPrenoms());

        return $nom !== '' ? $nom : 'Partie sans nom';
    }
}
