<?php

namespace App\Service\Actes;

use App\Entity\Acte;
use App\Entity\Audience;
use App\Entity\Dossier;
use App\Entity\Partie;
use App\Entity\Structure;
use App\Entity\User;
use App\Repository\ModeleActeRepository;

/**
 * Modèles des actes du greffe et remplacement des balises ({reference}, {requerant}…) à la rédaction.
 * Tant que le greffier en chef n'a pas enregistré de modèle pour une chambre, le modèle par défaut ci-dessous sert.
 */
class ModelesActes
{
    /** Balises proposées, par type d'acte : nom => description. */
    public const BALISES = [
        Acte::TYPE_COMMUNICATION => [
            'reference' => 'N° du dossier',
            'requerant' => 'Requérant',
            'avocats_requerant' => 'Avocat(s) du requérant',
            'defendeur' => 'Défendeur',
            'avocats_defendeur' => 'Avocat(s) du défendeur',
            'chambre' => 'Chambre',
            'section' => 'Section',
            'objet' => 'Objet du recours',
            'arret_attaque' => 'Décision attaquée',
            'greffier' => 'Greffier du dossier',
            'date' => 'Date du jour (6 décembre 2026)',
        ],
        Acte::TYPE_ROLE => [
            'jour_audience' => 'Jour de l\'audience (VENDREDI 27 FÉVRIER 2026)',
            'date_audience' => 'Date de l\'audience (27/02/2026)',
            'heure_audience' => 'Heure de l\'audience (09 H)',
            'chambre' => 'Chambre',
            'section' => 'Section des affaires inscrites',
            'salle' => 'Salle d\'audience de la chambre',
            'liste_dossiers' => 'Tableau des affaires (en délibéré, renvoyées, nouvelles)',
            'nombre_dossiers' => 'Nombre d\'affaires',
            'greffier' => 'Greffier',
            'date' => 'Date du jour (6 décembre 2026)',
        ],
    ];

    /** Séparateur de l'en-tête des rôles, comme sur les rôles papier. */
    private const TIRETS = '<p>-----------</p>';

    private const DEFAUT = [
        Acte::TYPE_COMMUNICATION => [
            'titre' => 'Communication de pièces',
            'contenu' => '<p><strong>Dossier n° {reference}</strong> — {chambre}</p>'
                . '<p><strong>Affaire :</strong> {requerant} contre {defendeur}</p>'
                . '<p><strong>Destinataire :</strong> {defendeur}, ayant pour conseil {avocats_defendeur}</p>'
                . '<p>Le Greffier en chef de la Cour suprême a l\'honneur de vous communiquer, dans l\'affaire ci-dessus référencée, les pièces suivantes :</p>'
                . '<ul><li>mémoire ampliatif du requérant ;</li></ul>'
                . '<p>Vous êtes invité(e) à produire vos observations ou votre mémoire en réplique dans le délai prescrit par la loi.</p>',
        ],
        Acte::TYPE_ROLE => [
            'titre' => 'Rôle de l\'audience du {date_audience}',
            // Ce qui précède le tableau s'imprime à droite de l'en-tête de la Cour (voir ActePdf::decouper()).
            'contenu' => '<p><strong>AUDIENCE PUBLIQUE DU {jour_audience} À {heure_audience}</strong></p>' . self::TIRETS
                . '<p><strong>RÔLE DES AFFAIRES</strong></p>' . self::TIRETS
                . '<p><strong>{section}</strong></p>' . self::TIRETS
                . '<p><strong>SALLE DES AUDIENCES DE LA {chambre} ({salle})</strong></p>'
                . '{liste_dossiers}',
        ],
    ];

    public function __construct(private readonly ModeleActeRepository $modeles)
    {
    }

    /** @return array{titre: string, contenu: string, personnalise: bool} */
    public function modele(string $type, ?Structure $structure): array
    {
        $modele = $this->modeles->pour($type, $structure);
        if ($modele) {
            return ['titre' => (string) $modele->getTitre(), 'contenu' => (string) $modele->getContenu(), 'personnalise' => true];
        }

        return self::DEFAUT[$type] + ['personnalise' => false];
    }

    public static function modeleParDefaut(string $type): array
    {
        return self::DEFAUT[$type];
    }

    /** Prépare un acte de communication de pièces pour un dossier, à partir du modèle de sa chambre. */
    public function communication(Dossier $dossier, User $greffier): Acte
    {
        $acte = (new Acte(Acte::TYPE_COMMUNICATION))
            ->setDossier($dossier)
            ->setStructure($dossier->getStructure())
            ->setRedigePar($greffier);
        $modele = $this->modele(Acte::TYPE_COMMUNICATION, $dossier->getStructure());
        $valeurs = $this->valeursDossier($dossier, $greffier);

        return $acte->setTitre($this->remplacer($modele['titre'], $valeurs, false))
            ->setContenu($this->remplacer($modele['contenu'], $valeurs, true));
    }

    /** Prépare le rôle d'une audience, à partir du modèle de la chambre de ses affaires. */
    public function role(Audience $audience, User $greffier): Acte
    {
        $dossiers = $audience->getDossiers()->toArray();
        $structure = ($dossiers[0] ?? null)?->getStructure() ?? $greffier->getStructure();
        $acte = (new Acte(Acte::TYPE_ROLE))
            ->setAudience($audience)
            ->setStructure($structure)
            ->setRedigePar($greffier);
        $modele = $this->modele(Acte::TYPE_ROLE, $structure);
        $heure = $audience->getHeureAudience();
        $sections = [];
        foreach ($dossiers as $dossier) {
            if ($nom = $dossier->getAffecterSection()?->getSection()?->getName()) {
                $sections[mb_strtoupper($nom)] = true;
            }
        }
        $salle = $structure?->getSalles()->first();
        $valeurs = [
            'jour_audience' => $audience->getDateAudience() ? mb_strtoupper(self::dateLongue($audience->getDateAudience(), true)) : '',
            'date_audience' => $audience->getDateAudience()?->format('d/m/Y') ?? '',
            'heure_audience' => $heure ? $heure->format('H') . ' H' . ($heure->format('i') !== '00' ? ' ' . $heure->format('i') : '') : '',
            'chambre' => mb_strtoupper((string) $structure?->getName()),
            'section' => implode(' — ', array_keys($sections)),
            'salle' => $salle ? mb_strtoupper((string) $salle->getNom()) : '',
            'nombre_dossiers' => (string) \count($dossiers),
            'greffier' => (string) $greffier->getFullName(),
            'date' => self::dateLongue(new \DateTimeImmutable()),
        ];
        $html = [
            'liste_dossiers' => $this->tableauDossiers($dossiers, $audience),
        ];

        return $acte->setTitre($this->remplacer($modele['titre'], $valeurs, false))
            ->setContenu($this->remplacer($modele['contenu'], $valeurs, true, $html));
    }

    /** « 6 décembre 2026 », ou « vendredi 27 février 2026 » avec le jour. */
    public static function dateLongue(\DateTimeInterface $date, bool $avecJour = false): string
    {
        $formateur = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, null, null, $avecJour ? 'EEEE d MMMM y' : 'd MMMM y');

        return (string) $formateur->format($date);
    }

    /** @return array<string, string> */
    private function valeursDossier(Dossier $dossier, User $greffier): array
    {
        return [
            'reference' => (string) $dossier->getReferenceDossier(),
            'requerant' => self::nomPartie($dossier->getRequerant()),
            'avocats_requerant' => self::avocats($dossier->getRequerant()),
            'defendeur' => self::nomPartie($dossier->getDefendeur()),
            'avocats_defendeur' => self::avocats($dossier->getDefendeur()),
            'chambre' => (string) $dossier->getStructure()?->getName(),
            'section' => (string) $dossier->getAffecterSection()?->getSection()?->getName(),
            'objet' => (string) ($dossier->getObjet()?->getName() ?? $dossier->getIntituleObjet()),
            'arret_attaque' => (string) $dossier->getArreteAttaquee(),
            'greffier' => (string) ($dossier->getAffecterSection()?->getGreffier()?->getFullName() ?? $greffier->getFullName()),
            'date' => self::dateLongue(new \DateTimeImmutable()),
        ];
    }

    /**
     * @param array<string, string> $valeurs  textes, échappés si $html
     * @param array<string, string> $fragments HTML produit par l'application, inséré tel quel
     */
    private function remplacer(string $texte, array $valeurs, bool $html, array $fragments = []): string
    {
        $remplacements = [];
        foreach ($valeurs as $cle => $valeur) {
            $valeur = $valeur !== '' ? $valeur : '…';
            $remplacements['{' . $cle . '}'] = $html ? htmlspecialchars($valeur, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $valeur;
        }
        foreach ($fragments as $cle => $fragment) {
            $remplacements['{' . $cle . '}'] = $html ? $fragment : '';
        }

        return strtr($texte, $remplacements);
    }

    /**
     * Tableau du rôle, présenté comme les rôles papier de la Cour : affaires regroupées (en délibéré, renvoyées
     * d'une audience antérieure, nouvelles), numéro d'ordre continu, parties « requérant C/ défendeur », objet,
     * et une colonne « Décisions » laissée vide pour l'audience.
     *
     * @param Dossier[] $dossiers
     */
    private function tableauDossiers(array $dossiers, Audience $audience): string
    {
        if ($dossiers === []) {
            return '<p>Aucune affaire inscrite.</p>';
        }
        $e = static fn (?string $v): string => htmlspecialchars(mb_strtoupper((string) $v), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $groupes = ['delibere' => [], 'renvoyee' => [], 'nouvelle' => []];
        foreach ($dossiers as $dossier) {
            $groupes[self::groupe($dossier, $audience)][] = $dossier;
        }
        $intitules = [
            'delibere' => ['AFFAIRE EN DÉLIBÉRÉ', 'AFFAIRES EN DÉLIBÉRÉ'],
            'renvoyee' => ['AFFAIRE RENVOYÉE', 'AFFAIRES RENVOYÉES'],
            'nouvelle' => ['AFFAIRE NOUVELLE', 'AFFAIRES NOUVELLES'],
        ];
        $lignes = '';
        $ordre = 0;
        foreach ($groupes as $groupe => $liste) {
            if ($liste === []) {
                continue;
            }
            $lignes .= '<tr><td colspan="5">' . $intitules[$groupe][\count($liste) > 1 ? 1 : 0] . '</td></tr>';
            foreach ($liste as $dossier) {
                $lignes .= '<tr><td>' . str_pad((string) ++$ordre, 2, '0', STR_PAD_LEFT) . '</td>'
                    . '<td>' . $e($dossier->getReferenceDossier()) . '</td>'
                    . '<td>' . $e(self::nomPartie($dossier->getRequerant())) . '<br>C/<br>' . $e(self::nomPartie($dossier->getDefendeur())) . '</td>'
                    . '<td>' . $e($dossier->getIntituleObjet() ?: $dossier->getObjet()?->getName()) . '</td>'
                    . '<td></td></tr>';
            }
        }

        return '<table><thead><tr><th>N° D\'ORDRE</th><th>N° DU DOSSIER</th><th>NOM ET PRÉNOMS DES PARTIES</th><th>OBJET</th><th>DÉCISIONS</th></tr></thead><tbody>'
            . $lignes . '</tbody></table>';
    }

    /** En délibéré (prononcé attendu), renvoyée d'une audience antérieure, ou nouvelle. */
    private static function groupe(Dossier $dossier, Audience $audience): string
    {
        if ($dossier->getEtatDossier() === 'DELIBERE') {
            return 'delibere';
        }
        foreach ($dossier->getAudience() as $autre) {
            if ($autre !== $audience && $autre->getDateAudience() && $audience->getDateAudience()
                && $autre->getDateAudience() < $audience->getDateAudience()) {
                return 'renvoyee';
            }
        }

        return 'nouvelle';
    }

    public static function nomPartie(?Partie $partie): string
    {
        if (!$partie) {
            return '';
        }

        return trim($partie->getType() === 'moral'
            ? (string) $partie->getIntitule()
            : $partie->getNom() . ' ' . $partie->getPrenoms());
    }

    public static function avocats(?Partie $partie): string
    {
        if (!$partie) {
            return '';
        }
        $noms = [];
        foreach ($partie->getConseiller() as $conseil) {
            $nom = trim('Me ' . $conseil->getNomAvocat() . ' ' . $conseil->getPrenomAvocat());
            if ($nom !== 'Me') {
                $noms[] = $nom;
            }
        }

        return implode(', ', $noms);
    }
}
