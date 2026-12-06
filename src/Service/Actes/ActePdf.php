<?php

namespace App\Service\Actes;

use App\Entity\Acte;
use App\Entity\User;
use App\Repository\SignatureUtilisateurRepository;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * PDF des actes du greffe, présentés comme les actes papier de la Cour : en-tête « République du Bénin / Cour
 * suprême / chambre / Greffe » avec l'emblème, pages numérotées, paraphe et cachet du greffier en chef sur chaque
 * page et signature complète sur la dernière. Deux versions : le projet (filigrane, sans signature) et l'acte
 * signé, qui porte en plus un QR code renvoyant à la page publique de vérification.
 */
class ActePdf
{
    private const CM = 28.3465;

    public function __construct(
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly StockagePrive $stockage,
        private readonly AutoriteSignature $autorite,
        private readonly SignatureUtilisateurRepository $signatures,
        #[Autowire('%kernel.project_dir%/public/images/logo-cs.jpg')]
        private readonly string $logo,
    ) {
    }

    public function projet(Acte $acte): string
    {
        return $this->rendre($acte, ['projet' => true]);
    }

    /**
     * Signe l'acte : fige le signataire et la mention, produit le PDF définitif, l'enregistre et calcule
     * son empreinte. L'appelant enregistre l'entité (flush).
     *
     * @throws \DomainException message affichable si le signataire ne peut pas signer
     */
    public function signer(Acte $acte, User $signataire): void
    {
        if ($acte->getStatut() !== Acte::STATUT_A_SIGNER) {
            throw new \DomainException('Cet acte n\'est pas en attente de signature.');
        }
        if ($manque = $this->autorite->manque($signataire)) {
            throw new \DomainException($manque);
        }
        $signature = $this->stockage->lire((string) $this->signatures->pour($signataire)?->getSignatureFichier());
        $cachet = $this->stockage->lire((string) $this->autorite->cachet($signataire));
        if (!$signature || !$cachet) {
            throw new \DomainException('L\'image de la signature ou du cachet est illisible : déposez-la de nouveau.');
        }

        $acte->signer($signataire, $this->autorite->mention($signataire), strtoupper(bin2hex(random_bytes(8))));
        $lien = $this->urls->generate('acte_verification', ['code' => $acte->getCodeVerification()], UrlGeneratorInterface::ABSOLUTE_URL);
        $qr = (new QRCode(new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'outputBase64' => true,
            'scale' => 4,
            'quietzoneSize' => 1,
        ])))->render($lien);

        $pdf = $this->rendre($acte, [
            'projet' => false,
            'signature' => self::dataUri($signature),
            'cachet' => self::dataUri($cachet),
            'qr' => $qr,
            'lien' => $lien,
        ], [$cachet, $signature]);
        $acte->setFichier($this->stockage->ecrire('actes/' . $acte->getSigneAt()->format('Y'), $pdf, 'pdf'), hash('sha256', $pdf));
    }

    /** PDF signé tel qu'enregistré (jamais régénéré : l'empreinte publiée doit rester valable). */
    public function signe(Acte $acte): ?string
    {
        return $acte->getFichier() ? $this->stockage->lire($acte->getFichier()) : null;
    }

    public static function formaterCode(?string $code): string
    {
        return $code ? implode(' ', str_split($code, 4)) : '';
    }

    /**
     * Rôle d'audience : ce qui précède le premier tableau (« Audience publique du… / Rôle des affaires /
     * Section / Salle ») s'imprime à droite de l'en-tête de la Cour, comme sur les rôles papier.
     *
     * @return array{0: string, 1: string} [en-tête de droite, corps]
     */
    public static function decouper(Acte $acte): array
    {
        $contenu = (string) $acte->getContenu();
        $position = stripos($contenu, '<table');
        if ($acte->getType() !== Acte::TYPE_ROLE || $position === false || $position === 0) {
            return ['', $contenu];
        }

        return [substr($contenu, 0, $position), substr($contenu, $position)];
    }

    /**
     * @param array{0: string, 1: string}|null $paraphe images (cachet, signature) apposées en bas de chaque page,
     *                                              sauf la dernière qui porte la signature complète
     */
    private function rendre(Acte $acte, array $contexte, ?array $paraphe = null): string
    {
        [$enteteDroite, $corps] = self::decouper($acte);
        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Serif');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->twig->render('pdfs/acte.html.twig', $contexte + [
            'acte' => $acte,
            'role' => $acte->getType() === Acte::TYPE_ROLE,
            'entete_droite' => $enteteDroite,
            'corps' => $corps,
            'mention' => explode("\n", (string) $acte->getMentionSignature(), 2) + [1 => ''],
            'fait_le' => $acte->getSigneAt() ? ModelesActes::dateLongue($acte->getSigneAt()) : null,
            'initiales' => self::initiales($acte->getRedigePar()?->getFullName()),
            'logo' => is_file($this->logo) ? 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($this->logo)) : null,
            'code' => self::formaterCode($acte->getCodeVerification()),
        ]));
        $dompdf->setPaper('A4', $acte->getType() === Acte::TYPE_ROLE ? 'landscape' : 'portrait');
        $dompdf->render();

        $temporaires = [];
        try {
            $images = [];
            foreach ($paraphe ?? [] as $octets) {
                $chemin = tempnam(sys_get_temp_dir(), 'acte');
                file_put_contents($chemin, $octets);
                $temporaires[] = $chemin;
                $images[] = [$chemin, getimagesize($chemin)];
            }
            $dompdf->getCanvas()->page_script(static function (int $page, int $pages, Canvas $canvas, FontMetrics $polices) use ($images): void {
                $largeur = $canvas->get_width();
                $hauteur = $canvas->get_height();
                $police = $polices->getFont('DejaVu Serif', 'normal');
                $droite = $largeur - 1.8 * self::CM;
                $canvas->text($droite - 6, $hauteur - 0.75 * self::CM, (string) $page, $police, 9, [0.3, 0.3, 0.3]);
                if ($images !== [] && $page < $pages) {
                    // Cachet puis paraphe par-dessus, en bas à droite (comme le visa page par page du greffier en chef),
                    // chacun ramené dans son cadre en gardant ses proportions.
                    foreach ($images as $i => [$chemin, $taille]) {
                        [$cadreL, $cadreH] = $i === 0 ? [4.2 * self::CM, 2.2 * self::CM] : [3.0 * self::CM, 1.6 * self::CM];
                        $ratio = $taille ? $taille[0] / max(1, $taille[1]) : 1;
                        $h = min($cadreH, $cadreL / $ratio);
                        $w = $h * $ratio;
                        $centreX = $droite - 2.4 * self::CM;
                        $centreY = $hauteur - 2.0 * self::CM;
                        $canvas->image($chemin, $centreX - $w / 2, $centreY - $h / 2, $w, $h);
                    }
                }
            });

            return (string) $dompdf->output();
        } finally {
            array_map('unlink', array_filter($temporaires, 'is_file'));
        }
    }

    private static function dataUri(string $octets): string
    {
        $infos = @getimagesizefromstring($octets);

        return 'data:' . ($infos['mime'] ?? 'image/png') . ';base64,' . base64_encode($octets);
    }

    /** Initiales du rédacteur, en tête de page (« AAG ») comme sur les actes dactylographiés. */
    private static function initiales(?string $nom): string
    {
        $lettres = '';
        foreach (preg_split('/[\s\-]+/u', trim((string) $nom)) ?: [] as $mot) {
            $lettres .= mb_strtoupper(mb_substr($mot, 0, 1));
        }

        return $lettres;
    }
}
