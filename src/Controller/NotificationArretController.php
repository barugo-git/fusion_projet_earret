<?php

namespace App\Controller;

use App\Entity\Arrets;
use App\Entity\NotificationArret;
use App\Service\NotificationDesArrets;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Suivi de la notification d'un arrêt par le greffe (manuel 4.1.2, 4.2, 4.3) : état par destinataire, notification
 * faite autrement que par courriel, nouvel envoi du courriel, bordereau de notification.
 */
#[Route(path: '/greffier/arrets')]
#[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
class NotificationArretController extends AbstractController
{
    #[Route(path: '/{id}/notifications', name: 'arret_notifications', methods: ['GET'])]
    public function notifications(Arrets $arret): Response
    {
        return $this->render('arrets/notifications.html.twig', [
            'arret' => $arret,
            'dossier' => $arret->getDossier(),
            'modes' => NotificationArret::MODES_MANUELS,
        ]);
    }

    /** Préparation des notifications d'un arrêt déposé avant leur mise en place : destinataires, puis courriels. */
    #[Route(path: '/{id}/preparer', name: 'arret_notifications_preparer', methods: ['POST'])]
    public function preparer(Arrets $arret, Request $request, NotificationDesArrets $service, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('preparer' . $arret->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, recommencez.');
        } elseif (!$arret->getNotifications()->isEmpty()) {
            $this->addFlash('error', 'Les notifications de cet arrêt sont déjà préparées.');
        } else {
            [$envoyes, $restants] = $service->notifier($arret, $this->getUser());
            $em->flush();
            if ($arret->getNotifications()->isEmpty()) {
                $this->addFlash('warning', 'Aucun destinataire n\'a été trouvé pour cet arrêt : vérifiez les parties du dossier.');
            } else {
                $this->addFlash('success', $envoyes . ' destinataire(s) notifié(s) par courriel.');
                if ($restants > 0) {
                    $this->addFlash('warning', $restants . ' destinataire(s) à notifier par le greffe.');
                }
            }
        }

        return $this->redirectToRoute('arret_notifications', ['id' => $arret->getId()], Response::HTTP_SEE_OTHER);
    }

    /** Notification faite par le greffe autrement que par courriel (remise en main propre, lettre recommandée…). */
    #[Route(path: '/notification/{id}/enregistrer', name: 'arret_notification_enregistrer', methods: ['POST'])]
    public function enregistrer(NotificationArret $notification, Request $request, EntityManagerInterface $em): Response
    {
        $arret = $notification->getArret();
        $mode = (string) $request->request->get('mode');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->request->get('date'));

        $refus = match (true) {
            !$this->isCsrfTokenValid('notification' . $notification->getId(), (string) $request->request->get('_token')) => 'Jeton de sécurité invalide, recommencez.',
            $notification->isNotifiee() => 'Cette notification est déjà enregistrée.',
            !in_array($mode, NotificationArret::MODES_MANUELS, true) => 'Choisissez le moyen de notification.',
            !$date || $date->format('Y-m-d') !== $request->request->get('date') => 'Indiquez la date de la notification.',
            $date > new \DateTimeImmutable('today') => 'La date de notification ne peut pas être dans le futur.',
            $arret->getDateArret() && $date < \DateTimeImmutable::createFromInterface($arret->getDateArret())->setTime(0, 0) => 'La notification ne peut pas précéder la date de l\'arrêt.',
            default => null,
        };
        if ($refus) {
            $this->addFlash('error', $refus);
        } else {
            $notification->notifier($mode, $date, $this->getUser(), (string) $request->request->get('observation'));
            $em->flush();
            $this->addFlash('success', 'Notification à ' . $notification->getDestinataire() . ' enregistrée.');
        }

        return $this->redirectToRoute('arret_notifications', ['id' => $arret->getId()], Response::HTTP_SEE_OTHER);
    }

    /** Nouvel envoi du courriel (après un échec, ou une adresse corrigée sur la fiche de la partie). */
    #[Route(path: '/notification/{id}/renvoyer', name: 'arret_notification_renvoyer', methods: ['POST'])]
    public function renvoyer(NotificationArret $notification, Request $request, NotificationDesArrets $service, EntityManagerInterface $em): Response
    {
        $arret = $notification->getArret();
        if (!$this->isCsrfTokenValid('renvoyer' . $notification->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, recommencez.');
        } elseif ($notification->isNotifiee() || !$notification->getEmail()) {
            $this->addFlash('error', 'Aucun courriel à envoyer pour ce destinataire.');
        } elseif ($service->envoyer($notification, $this->getUser())) {
            $em->flush();
            $this->addFlash('success', 'Arrêt notifié par courriel à ' . $notification->getDestinataire() . '.');
        } else {
            $em->flush();
            $this->addFlash('error', 'Le courriel n\'est pas parti : notifiez ce destinataire par un autre moyen.');
        }

        return $this->redirectToRoute('arret_notifications', ['id' => $arret->getId()], Response::HTTP_SEE_OTHER);
    }

    /** Bordereau de notification (PDF) : destinataires, moyen et date de chaque notification, colonne d'émargement. */
    #[Route(path: '/{id}/bordereau', name: 'arret_bordereau', methods: ['GET'])]
    public function bordereau(
        Arrets $arret,
        #[Autowire('%kernel.project_dir%/public/images/logo-cs.jpg')] string $logo,
    ): Response {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Serif');
        $pdf = new Dompdf($options);
        $pdf->loadHtml($this->renderView('pdfs/bordereau_notification.html.twig', [
            'arret' => $arret,
            'dossier' => $arret->getDossier(),
            'logo' => is_file($logo) ? 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($logo)) : null,
            'edite_le' => new \DateTimeImmutable(),
        ]));
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();

        $nom = 'bordereau-notification-' . preg_replace('/[^A-Za-z0-9-]+/', '-', (string) ($arret->getNumArret() ?: $arret->getDossier()?->getReferenceDossier() ?: 'arret')) . '.pdf';

        return new Response((string) $pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $nom . '"',
        ]);
    }
}
