<?php

namespace App\Service\Statistiques;

use App\Entity\DeliberationDossiers;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Suivi des dossiers en cours d'un périmètre (président de chambre : sa chambre ; Président de la Cour : toute la Cour).
 * Une ligne par dossier : son étape dans le circuit, depuis quand il y est et l'échéance fixée par le manuel
 * de procédures (partie IV), signalée quand elle est dépassée.
 *
 * Les étapes viennent de TableauDeBord::etape(), regroupées pour la barre d'avancement ; s'y ajoute l'étape qui suit
 * l'arrêt tant qu'un destinataire reste à notifier.
 */
class SuiviDesDossiers
{
    /** Étapes de la barre d'avancement, dans l'ordre du circuit. */
    public const ETAPES = [
        'reception' => 'Réception',
        'ouvert' => 'Ouvert, à transmettre',
        'section' => 'En section',
        'instruction' => 'Instruction',
        'parquet' => 'Parquet général',
        'en_etat' => 'Rapport et audience',
        'delibere' => 'Délibéré',
        'notification' => 'Arrêt à notifier',
    ];

    /** Étape du tableau de bord → étape de la barre. */
    private const REGROUPEMENT = [
        'a_valider' => 'reception',
        'a_autoriser' => 'reception',
        'a_ouvrir' => 'reception',
        'a_affecter' => 'ouvert',
        'en_section' => 'section',
        'instruction' => 'instruction',
        'parquet' => 'parquet',
        'en_etat' => 'en_etat',
        'delibere' => 'delibere',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly TableauDeBord $tableauDeBord,
    ) {
    }

    /**
     * @param array{chambre?: string, section?: string, rapporteur?: string, etape?: string, retard?: bool} $filtres
     *
     * @return array{lignes: list<array>, total: int, par_etape: array<string, int>, en_retard: int,
     *               chambres: list<string>, sections: list<string>, rapporteurs: list<string>}
     */
    public function suivre(Perimetre $perimetre, array $filtres = []): array
    {
        $maintenant = new \DateTimeImmutable();
        $complements = $this->complements($perimetre);

        $toutes = [];
        foreach ($this->tableauDeBord->dossiers($perimetre) as $d) {
            $c = $complements[$d['id']] ?? null;
            $etape = $this->tableauDeBord->etape($d, $maintenant);
            if ($etape === null && !($d['arret'] && $c && $c['a_notifier'] > 0)) {
                continue; // dossier vidé (arrêt notifié, clôture), abandonné ou rejeté
            }
            $toutes[] = $this->ligne($d, $etape, $c, $maintenant);
        }

        $valeurs = fn (string $cle) => array_values(array_unique(array_filter(array_column($toutes, $cle))));
        [$chambres, $sections, $rapporteurs] = [$valeurs('chambre'), $valeurs('section'), $valeurs('rapporteur')];
        sort($chambres);
        sort($sections);
        sort($rapporteurs);

        // Compteurs par étape : sur les autres filtres, pour que les pastilles d'étape restent utilisables.
        $sansEtape = array_values(array_filter($toutes, fn ($l) => $this->retenue($l, ['etape' => ''] + $filtres)));
        $parEtape = array_fill_keys(array_keys(self::ETAPES), 0);
        foreach ($sansEtape as $l) {
            ++$parEtape[$l['etape']];
        }

        $lignes = array_values(array_filter($sansEtape, fn ($l) => $this->retenue($l, $filtres)));
        usort($lignes, fn ($a, $b) => [$a['rang'], !$a['hors_delai'], $a['depuis']] <=> [$b['rang'], !$b['hors_delai'], $b['depuis']]);

        return [
            'lignes' => $lignes,
            'total' => count($sansEtape),
            'par_etape' => $parEtape,
            'en_retard' => count(array_filter($sansEtape, fn ($l) => $l['hors_delai'])),
            'chambres' => $chambres,
            'sections' => $sections,
            'rapporteurs' => $rapporteurs,
        ];
    }

    private function retenue(array $l, array $filtres): bool
    {
        foreach (['chambre', 'section', 'rapporteur', 'etape'] as $cle) {
            if (($filtres[$cle] ?? '') !== '' && $l[$cle] !== $filtres[$cle]) {
                return false;
            }
        }

        return empty($filtres['retard']) || $l['hors_delai'];
    }

    private function ligne(array $d, ?string $etape, ?array $c, \DateTimeImmutable $maintenant): array
    {
        $groupe = $etape === null ? 'notification' : self::REGROUPEMENT[$etape];
        $echeance = fn (string $etapeManuel, ?\DateTimeImmutable $debut) => $debut ? DelaisManuel::echeance($etapeManuel, $debut) : null;
        $detail = null;
        $limite = null; // date affichée ; null : pas de délai au manuel pour cette étape

        switch ($groupe) {
            case 'reception':
                $depuis = $etape === 'a_ouvrir' ? $d['date_autorisation'] : $d['reception'];
                $limite = $echeance('ouverture', $d['reception']);
                break;
            case 'ouvert':
                $depuis = $d['ouverture'];
                $limite = $echeance('affectation', $d['ouverture']);
                break;
            case 'section':
                $depuis = $d['transmission'] ?? $d['ouverture'];
                $limite = $echeance('affectation', $d['ouverture']);
                $detail = 'Greffier et rapporteur à désigner';
                break;
            case 'instruction':
                $depuis = $d['affectation'];
                $limite = $echeance('instruction', $d['affectation']);
                break;
            case 'parquet':
                $depuis = $d['pg_envoi'];
                $limite = $echeance('conclusions', $d['pg_envoi']);
                $detail = $d['avocat_general'] ? 'Avocat général : ' . $d['avocat_general'] : null;
                break;
            case 'en_etat':
                $depuis = max($d['fin_instruction'], $d['pg_retour']);
                $detail = $c && $c['audience'] ? 'Audience du ' . $c['audience']->format('d/m/Y') : 'Audience à fixer';
                break;
            case 'delibere':
                $depuis = $d['delibere'];
                if ($c && $c['prononce']) {
                    // Minute à déposer au plus tard le 7e jour après le prononcé (en retard à partir du 8e).
                    $limite = $c['prononce']->modify('+' . DeliberationDossiers::DELAI_MINUTE_JOURS . ' days');
                    $detail = 'Prononcé prévu le ' . $c['prononce']->format('d/m/Y') . ', minute dans les 7 jours';
                } else {
                    $detail = 'Date de prononcé non renseignée';
                }
                break;
            default: // notification
                $depuis = $d['arret'];
                $limite = $echeance('notification', $d['arret']?->setTime(0, 0));
                $detail = $c['a_notifier'] . ' destinataire' . ($c['a_notifier'] > 1 ? 's' : '') . ' à notifier';
        }

        // Mêmes règles que le tableau de bord ; la minute est en retard à partir du lendemain du 7e jour.
        $finDeDelai = $limite && $groupe === 'delibere' ? $limite->setTime(0, 0)->modify('+1 day') : $limite;
        $horsDelai = $finDeDelai !== null && $finDeDelai <= $maintenant;

        return [
            'id' => $d['id'],
            'reference' => $d['reference'] ?: ($d['code_suivi'] ?: 'Sans référence'),
            'parties' => $c ? implode(' c/ ', array_filter([$c['requerant'], $c['defendeur']])) : '',
            'chambre' => $d['chambre'],
            'section' => $c['section'] ?? null,
            'rapporteur' => $d['rapporteur'],
            'greffier' => $d['greffier'],
            'etape' => $groupe,
            'rang' => array_search($groupe, array_keys(self::ETAPES), true) + 1,
            'etape_libelle' => $etape === null ? 'Arrêt rendu, notification en cours' : TableauDeBord::ETAPES_COURANTES[$etape],
            'detail' => $detail,
            'depuis' => $depuis,
            'age' => $depuis ? TableauDeBord::duree(($maintenant->getTimestamp() - $depuis->getTimestamp()) / 86400) : null,
            'limite' => $limite,
            'heure' => in_array($groupe, ['reception', 'ouvert', 'section'], true), // délai de 24 h : limite à l'heure près
            'hors_delai' => $horsDelai,
            'retard' => $horsDelai ? TableauDeBord::duree(($maintenant->getTimestamp() - $finDeDelai->getTimestamp()) / 86400) : null,
        ];
    }

    /** Section, parties, prochaine audience, prononcé annoncé et notifications restantes, par identifiant de dossier. */
    private function complements(Perimetre $perimetre): array
    {
        [$condition, $params] = $perimetre->condition();
        $nom = fn (string $p) => "CASE WHEN $p.type = 'moral' THEN $p.intitule ELSE CONCAT_WS(' ', $p.nom, $p.prenoms) END";
        $lignes = $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(d.id)) id, sec.name section, {$nom('r')} requerant, {$nom('f')} defendeur,
                    (SELECT MIN(a.date_audience) FROM audience a JOIN dossier_audience da ON da.audience_id = a.id
                      WHERE da.dossier_id = d.id AND a.date_audience >= CURDATE()) audience,
                    (SELECT dl.prononce_prevu_le FROM deliberation_dossiers dl WHERE dl.dossier_id = d.id
                      ORDER BY dl.datetime DESC, dl.id DESC LIMIT 1) prononce,
                    (SELECT COUNT(*) FROM notification_arret n JOIN arrets ar ON ar.id = n.arret_id
                      WHERE ar.dossier_id = d.id AND n.notifiee_at IS NULL) a_notifier
               FROM dossier d
               LEFT JOIN affecter_section asx ON asx.dossier_id = d.id
               LEFT JOIN section sec ON sec.id = asx.section_id
               LEFT JOIN partie r ON r.id = d.requerant_id
               LEFT JOIN partie f ON f.id = d.defendeur_id
              WHERE $condition",
            $params,
        );

        $parId = [];
        foreach ($lignes as $l) {
            $parId[Uuid::fromBinary(hex2bin($l['id']))->toRfc4122()] = [
                'section' => $l['section'],
                'requerant' => trim((string) $l['requerant']) ?: null,
                'defendeur' => trim((string) $l['defendeur']) ?: null,
                'audience' => $l['audience'] ? new \DateTimeImmutable($l['audience']) : null,
                'prononce' => $l['prononce'] ? new \DateTimeImmutable($l['prononce']) : null,
                'a_notifier' => (int) $l['a_notifier'],
            ];
        }

        return $parId;
    }
}
