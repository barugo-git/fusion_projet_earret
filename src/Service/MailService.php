<?php

namespace App\Service;

use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class MailService
{
    public function __construct(
        private MailerInterface $mailer,
        #[Autowire('%app.mail_expediteur%')]
        private string $expediteur,
    ) {
    }

    public function sendEmail(string $to, string $subject, string $emailTemplate, array $context): void
    {
        try {
            $this->envoyer($to, $subject, $emailTemplate, $context);
        } catch (TransportExceptionInterface $e) {
            // Ici tu peux logger l'erreur si nécessaire
        }
    }

    /**
     * Comme sendEmail, mais l'échec d'envoi remonte à l'appelant (qui doit savoir si le courriel est parti).
     *
     * @throws TransportExceptionInterface
     */
    public function envoyer(string $to, string $subject, string $emailTemplate, array $context): void
    {
        $this->mailer->send((new TemplatedEmail())
            ->from(new Address($this->expediteur, 'Cour suprême'))
            ->to(new Address($to))
            ->priority(Email::PRIORITY_HIGH)
            ->subject($subject)
            ->htmlTemplate('mailer/' . $emailTemplate)
            ->context($context));
    }
}
