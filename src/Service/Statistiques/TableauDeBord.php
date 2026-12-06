<?php

namespace App\Service\Statistiques;

use App\Entity\Acte;
use App\Entity\Dossier;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Chiffres du tableau de bord d'un périmètre sur une période.
 * Une ligne par dossier du périmètre avec les dates de chaque étape, puis tout est calculé ici :
 * entrées, sorties, stock, étape courante, délais comparés au manuel, dossiers à traiter, charge.
 */
class TableauDeBord
{
    /** Étapes courantes, dans l'ordre du circuit. */
    public const ETAPES_COURANTES = [
        'a_ouvrir' => 'À ouvrir',
        'a_affecter' => 'À affecter',
        'instruction' => 'En instruction',
        'parquet' => 'Au Parquet général',
        'en_etat' => 'En état (rapport, audience)',
        'delibere' => 'En délibéré',
    ];

    private const LIMITE_LISTE = 15;

    public function __construct(private readonly Connection $db)
    {
    }

    public function calculer(Perimetre $perimetre, Periode $periode): array
    {
        $ref = $periode->dateDeReference();
        $dossiers = $this->dossiers($perimetre);
        $enCours = [];
        $entrees = $sorties = 0;
        $parMois = array_fill_keys(array_keys($periode->mois()), ['entrees' => 0, 'sorties' => 0]);

        foreach ($dossiers as $d) {
            $entree = $perimetre->type === Perimetre::RAPPORTEUR ? $d['affectation'] : $d['reception'];
            if ($periode->contient($entree)) {
                ++$entrees;
                $parMois[$entree->format('Y-m')]['entrees'] = ($parMois[$entree->format('Y-m')]['entrees'] ?? 0) + 1;
            }
            $sortie = $d['arret'] ?? ($d['clos'] ? $d['cloture'] : null);
            if ($periode->contient($sortie)) {
                ++$sorties;
                $parMois[$sortie->format('Y-m')]['sorties'] = ($parMois[$sortie->format('Y-m')]['sorties'] ?? 0) + 1;
            }
            $etape = $this->etape($d, $ref);
            if ($etape !== null && $entree !== null && $entree <= $ref) {
                $enCours[] = $d + ['etape' => $etape];
            }
        }

        // « À traiter » et la charge décrivent le travail d'aujourd'hui, quelle que soit l'année affichée.
        $maintenant = new \DateTimeImmutable();
        $aujourdhui = $periode->estEnCours() ? $enCours : array_values(array_filter(array_map(
            fn ($d) => ($e = $this->etape($d, $maintenant)) !== null ? $d + ['etape' => $e] : null,
            $dossiers,
        )));

        $parEtape = array_fill_keys(array_keys(self::ETAPES_COURANTES), 0);
        foreach ($enCours as $d) {
            ++$parEtape[$d['etape']];
        }

        return [
            'flux' => [
                'entrees' => $entrees,
                'sorties' => $sorties,
                'stock' => count($enCours),
                // Taux d'écoulement : dossiers sortis pour 100 entrés. Au-dessus de 100, le stock baisse.
                'ecoulement' => $entrees > 0 ? (int) round(100 * $sorties / $entrees) : null,
            ],
            'par_mois' => array_map(fn ($cle, $libelle) => ['mois' => $libelle] + $parMois[$cle], array_keys($periode->mois()), $periode->mois()),
            'par_etape' => $parEtape,
            'delais' => $this->delais($dossiers, $periode, $ref, $perimetre),
            'a_traiter' => $this->aTraiter($perimetre, $aujourdhui, $maintenant),
            'charge' => $this->charge($perimetre, $aujourdhui),
        ];
    }

    /** Étape du dossier à la date $ref ; null s'il est sorti (arrêt, clôture) ou abandonné. */
    private function etape(array $d, \DateTimeImmutable $ref): ?string
    {
        $avant = fn (?\DateTimeImmutable $date) => $date !== null && $date <= $ref;
        if ($avant($d['arret']) || ($d['clos'] && ($d['cloture'] === null || $avant($d['cloture']))) || $d['etat'] === 'ABANDONNE') {
            return null;
        }

        return match (true) {
            $avant($d['delibere']) => 'delibere',
            $avant($d['pg_envoi']) && !$avant($d['pg_retour']) => 'parquet',
            $avant($d['fin_instruction']) => 'en_etat',
            $avant($d['affectation']) => 'instruction',
            $avant($d['ouverture']) => 'a_affecter',
            default => 'a_ouvrir',
        };
    }

    /** Pour chaque étape du manuel : délais des étapes terminées dans la période, et étapes en cours déjà hors délai. */
    private function delais(array $dossiers, Periode $periode, \DateTimeImmutable $ref, Perimetre $perimetre): array
    {
        // Étape du manuel => [date de début, date de fin, étape courante du dossier tant qu'elle n'est pas finie].
        $bornes = [
            'ouverture' => ['reception', 'ouverture', 'a_ouvrir'],
            'affectation' => ['ouverture', 'affectation', 'a_affecter'],
            'instruction' => ['affectation', 'fin_instruction', 'instruction'],
            'conclusions' => ['pg_envoi', 'pg_retour', 'parquet'],
        ];
        $resultat = [];
        foreach (DelaisManuel::ETAPES as $cle => $etape) {
            $ligne = $etape + ['cle' => $cle, 'mesures' => 0, 'mediane' => null, 'dans_delai' => null, 'en_retard' => [], 'nb_en_retard' => 0];
            if (isset($bornes[$cle])) {
                [$debut, $fin, $etapeCourante] = $bornes[$cle];
                $durees = [];
                $ok = 0;
                foreach ($dossiers as $d) {
                    if ($d[$debut] === null) {
                        continue;
                    }
                    // Une date de fin antérieure au début (saisie incohérente) compte comme une étape faite sans délai.
                    $termine = $d[$fin] !== null && $d[$fin] <= $ref;
                    if ($termine && $periode->contient($d[$fin])) {
                        $durees[] = max(0, $d[$fin]->getTimestamp() - $d[$debut]->getTimestamp()) / 86400;
                        $ok += DelaisManuel::dansLeDelai($cle, $d[$debut], $d[$fin]) ? 1 : 0;
                    } elseif (!$termine && $d[$debut] <= $ref && $this->etape($d, $ref) === $etapeCourante && DelaisManuel::echeance($cle, $d[$debut]) < $ref) {
                        $ligne['en_retard'][] = $this->resume($d) + ['depuis' => $d[$debut], 'retard' => self::duree(($ref->getTimestamp() - DelaisManuel::echeance($cle, $d[$debut])->getTimestamp()) / 86400)];
                    }
                }
                $ligne['mesures'] = count($durees);
                $ligne['mediane'] = $durees ? self::duree(self::mediane($durees)) : null;
                $ligne['dans_delai'] = $durees ? (int) round(100 * $ok / count($durees)) : null;
            } elseif ($cle === 'avis_audience' && $perimetre->type !== Perimetre::RAPPORTEUR) {
                [$mesures, $ok] = $this->avisAudience($perimetre, $periode);
                $ligne['mesures'] = $mesures;
                $ligne['dans_delai'] = $mesures ? (int) round(100 * $ok / $mesures) : null;
            } elseif ($cle === 'avis_audience') {
                $ligne['mesure'] = false;
            }
            usort($ligne['en_retard'], fn ($a, $b) => $a['depuis'] <=> $b['depuis']);
            $ligne['nb_en_retard'] = count($ligne['en_retard']);
            $ligne['en_retard'] = array_slice($ligne['en_retard'], 0, self::LIMITE_LISTE);
            $resultat[] = $ligne;
        }

        return $resultat;
    }

    /** Audiences de la période dont le rôle signé a été envoyé : combien l'ont été au moins 15 jours avant. */
    private function avisAudience(Perimetre $perimetre, Periode $periode): array
    {
        [$condition, $params] = $perimetre->condition();
        $lignes = $this->db->fetchAllAssociative(
            "SELECT a.id, a.date_audience, MIN(r.envoye_at) envoi
               FROM audience a
               JOIN acte r ON r.audience_id = a.id AND r.type = :role AND r.envoye_at IS NOT NULL
              WHERE a.date_audience >= :debut AND a.date_audience < :fin
                AND EXISTS (SELECT 1 FROM dossier_audience da JOIN dossier d ON d.id = da.dossier_id WHERE da.audience_id = a.id AND $condition)
              GROUP BY a.id, a.date_audience",
            $params + ['role' => Acte::TYPE_ROLE, 'debut' => $periode->debut->format('Y-m-d H:i:s'), 'fin' => $periode->fin->format('Y-m-d H:i:s')],
        );
        $ok = 0;
        foreach ($lignes as $l) {
            $audience = new \DateTimeImmutable($l['date_audience']);
            $ok += new \DateTimeImmutable($l['envoi']) <= $audience->sub(new \DateInterval('P15D')) ? 1 : 0;
        }

        return [count($lignes), $ok];
    }

    private function aTraiter(Perimetre $perimetre, array $enCours, \DateTimeImmutable $ref): array
    {
        $liste = fn (string $etape) => array_values(array_filter($enCours, fn ($d) => $d['etape'] === $etape));
        $blocs = [];
        // Circuit pratiqué : le président de chambre autorise l'ouverture, puis le greffier en chef ouvre le dossier.
        $aOuvrir = array_filter($liste('a_ouvrir'), fn ($d) => $d['autorisation']);
        $aAutoriser = array_filter($liste('a_ouvrir'), fn ($d) => !$d['autorisation']);
        if ($perimetre->type === Perimetre::GREFFE) {
            $blocs['a_ouvrir'] = ['titre' => 'Dossiers autorisés à ouvrir', 'aide' => 'Ouverture dans les 24 h (ancienneté comptée depuis l\'autorisation du président).', 'lignes' => $this->avecAnciennete(array_values($aOuvrir), 'date_autorisation', 'ouverture', $ref)];
            $blocs['actes'] = ['titre' => 'Actes en attente de votre signature', 'aide' => null, 'lignes' => $this->actesASigner()];
            $blocs['roles'] = ['titre' => 'Audiences des 15 prochains jours sans rôle envoyé', 'aide' => 'Le rôle et les avis d\'audience partent au moins 15 jours avant l\'audience.', 'lignes' => $this->audiencesSansRole()];
        }
        if ($perimetre->type === Perimetre::CHAMBRE) {
            $blocs['a_autoriser'] = ['titre' => 'Recours reçus à autoriser', 'aide' => 'Le manuel prévoit l\'ouverture dans les 24 h suivant la réception.', 'lignes' => $this->avecAnciennete(array_values($aAutoriser), 'reception', 'ouverture', $ref)];
            $blocs['a_affecter'] = ['titre' => 'Dossiers ouverts à affecter', 'aide' => 'Désignation du rapporteur dans les 24 h suivant l\'ouverture.', 'lignes' => $this->avecAnciennete($liste('a_affecter'), 'ouverture', 'affectation', $ref)];
            $blocs['parquet'] = ['titre' => 'Dossiers au Parquet général', 'aide' => 'Conclusions attendues dans les 2 mois.', 'lignes' => $this->avecAnciennete($liste('parquet'), 'pg_envoi', 'conclusions', $ref)];
        }
        if ($perimetre->type === Perimetre::RAPPORTEUR) {
            $blocs['instruction'] = ['titre' => 'Mes dossiers en instruction', 'aide' => 'Instruction en 6 mois sauf urgence.', 'lignes' => $this->avecAnciennete($liste('instruction'), 'affectation', 'instruction', $ref)];
            $blocs['en_etat'] = ['titre' => 'Mes dossiers en état', 'aide' => 'Rapport à déposer, puis mise au rôle.', 'lignes' => $this->avecAnciennete($liste('en_etat'), 'fin_instruction', null, $ref)];
        }
        $blocs['mesures'] = ['titre' => 'Mesures d\'instruction échues non exécutées', 'aide' => 'Échéance dépassée et réponse non marquée « terminée ».', 'lignes' => $this->mesuresEchues($perimetre, $ref)];

        foreach ($blocs as &$bloc) {
            $bloc['total'] = count($bloc['lignes']);
            $bloc['lignes'] = array_slice($bloc['lignes'], 0, self::LIMITE_LISTE);
        }

        return $blocs;
    }

    /** Dossiers d'une étape, du plus ancien au plus récent, avec leur ancienneté et le dépassement éventuel. */
    private function avecAnciennete(array $dossiers, string $depuis, ?string $etapeManuel, \DateTimeImmutable $ref): array
    {
        $lignes = [];
        foreach ($dossiers as $d) {
            $debut = $d[$depuis];
            $lignes[] = $this->resume($d) + [
                'depuis' => $debut,
                'anciennete' => $debut ? self::duree(($ref->getTimestamp() - $debut->getTimestamp()) / 86400) : null,
                'hors_delai' => $debut && $etapeManuel && isset(DelaisManuel::ETAPES[$etapeManuel]) && DelaisManuel::echeance($etapeManuel, $debut) < $ref,
            ];
        }
        usort($lignes, fn ($a, $b) => ($a['depuis'] ?? $ref) <=> ($b['depuis'] ?? $ref));

        return $lignes;
    }

    private function actesASigner(): array
    {
        return array_map(fn ($l) => [
            'id' => null,
            'acte' => self::uuid($l['id']),
            'reference' => $l['titre'] . ($l['reference'] ? ' — ' . $l['reference'] : ''),
            'detail' => $l['redacteur'],
            'depuis' => $l['soumis_at'] ? new \DateTimeImmutable($l['soumis_at']) : null,
            'hors_delai' => false,
        ], $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(a.id)) id, a.titre, a.soumis_at, d.reference_dossier reference, CONCAT_WS(' ', u.prenoms, u.nom) redacteur
               FROM acte a LEFT JOIN dossier d ON d.id = a.dossier_id LEFT JOIN user u ON u.id = a.redige_par_id
              WHERE a.statut = :statut ORDER BY a.soumis_at",
            ['statut' => Acte::STATUT_A_SIGNER],
        ));
    }

    private function audiencesSansRole(): array
    {
        return array_map(fn ($l) => [
            'id' => null,
            'audience' => self::uuid($l['id']),
            'reference' => 'Audience du ' . (new \DateTimeImmutable($l['date_audience']))->format('d/m/Y'),
            'detail' => $l['nb'] . ' dossier' . ($l['nb'] > 1 ? 's' : ''),
            'depuis' => new \DateTimeImmutable($l['date_audience']),
            'hors_delai' => true,
        ], $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(a.id)) id, a.date_audience, COUNT(da.dossier_id) nb
               FROM audience a LEFT JOIN dossier_audience da ON da.audience_id = a.id
              WHERE a.date_audience >= CURDATE() AND a.date_audience < CURDATE() + INTERVAL 15 DAY
                AND NOT EXISTS (SELECT 1 FROM acte r WHERE r.audience_id = a.id AND r.type = :role AND r.envoye_at IS NOT NULL)
              GROUP BY a.id, a.date_audience ORDER BY a.date_audience",
            ['role' => Acte::TYPE_ROLE],
        ));
    }

    private function mesuresEchues(Perimetre $perimetre, \DateTimeImmutable $ref): array
    {
        [$condition, $params] = $perimetre->condition();

        return array_map(fn ($l) => [
            'id' => self::uuid($l['dossier_id']),
            'reference' => $l['reference'] ?: ($l['code_suivi'] ?: 'Sans référence'),
            'detail' => trim(($l['libelle'] ?? 'Mesure') . ($l['greffier'] ? ' — ' . $l['greffier'] : '')),
            'depuis' => new \DateTimeImmutable($l['echeance']),
            'anciennete' => self::duree(($ref->getTimestamp() - (new \DateTimeImmutable($l['echeance']))->getTimestamp()) / 86400),
            'hors_delai' => true,
        ], $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(d.id)) dossier_id, d.reference_dossier reference, d.code_suivi, i.libelle, m.termine_at echeance,
                    CONCAT_WS(' ', g.prenoms, g.nom) greffier
               FROM mesures_instructions m
               JOIN dossier d ON d.id = m.dossier_id
               LEFT JOIN instructions i ON i.id = m.instruction_id
               LEFT JOIN reponse_mesures_instructions r ON r.mesure_id = m.id
               LEFT JOIN user g ON g.id = m.greffier_id
              WHERE $condition
                AND COALESCE(m.nature, '') NOT IN (:exclues)
                AND COALESCE(r.termine, 0) = 0
                AND m.termine_at < :ref
                AND COALESCE(d.clos, 0) = 0
              ORDER BY m.termine_at",
            $params + ['exclues' => [Dossier::NATURE_COMMUNICATION_CONCLUSIONS, 'PG'], 'ref' => $ref->format('Y-m-d H:i:s')],
            ['exclues' => ArrayParameterType::STRING],
        ));
    }

    /** Dossiers en cours par rapporteur (président de chambre) ou par greffier (greffier en chef). */
    private function charge(Perimetre $perimetre, array $enCours): array
    {
        $cle = match ($perimetre->type) {
            Perimetre::CHAMBRE => 'rapporteur',
            Perimetre::GREFFE => 'greffier',
            default => null,
        };
        if ($cle === null) {
            return [];
        }
        $charge = [];
        foreach ($enCours as $d) {
            if (in_array($d['etape'], ['a_ouvrir', 'a_affecter'], true)) {
                continue;
            }
            $nom = $d[$cle] ?: 'Non désigné';
            $charge[$nom] ??= ['nom' => $nom, 'total' => 0, 'instruction' => 0, 'en_retard' => 0];
            ++$charge[$nom]['total'];
            if ($d['etape'] === 'instruction') {
                ++$charge[$nom]['instruction'];
                if ($d['affectation'] && DelaisManuel::echeance('instruction', $d['affectation']) < new \DateTimeImmutable()) {
                    ++$charge[$nom]['en_retard'];
                }
            }
        }
        usort($charge, fn ($a, $b) => $b['total'] <=> $a['total'] ?: strcmp($a['nom'], $b['nom']));

        return $charge;
    }

    private function dossiers(Perimetre $perimetre): array
    {
        [$condition, $params] = $perimetre->condition();
        $lignes = $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(d.id)) id, d.reference_dossier reference, d.code_suivi, d.etat_dossier etat, COALESCE(d.clos, 0) clos,
                    d.date_cloture cloture, COALESCE(d.date_enregistrement, d.created_at) reception, d.date_ouverture ouverture,
                    d.fin_mesures_instruction_at fin_instruction, s.name chambre,
                    COALESCE(d.autorisation, 0) autorisation, COALESCE(d.date_autorisation, d.updated_at) date_autorisation,
                    COALESCE(
                        (SELECT MIN(a.date_affectation) FROM affecter_section a WHERE a.dossier_id = d.id),
                        (SELECT MIN(ud.date_affectation) FROM user_dossier ud WHERE ud.dossier_id = d.id AND ud.profil = 'CONSEILLER RAPPORTEUR')
                    ) affectation,
                    (SELECT MIN(x.date_affection) FROM affecter_structure x JOIN structure sx ON sx.id = x.structure_id
                      WHERE x.dossier_id = d.id AND sx.code_structure = 'PG') pg_envoi,
                    (SELECT MAX(x.date_affection) FROM affecter_structure x JOIN structure sx ON sx.id = x.de_id
                      WHERE x.dossier_id = d.id AND sx.code_structure = 'PG') pg_retour,
                    (SELECT MIN(ar.date_arret) FROM arrets ar WHERE ar.dossier_id = d.id) arret,
                    (SELECT MAX(dl.datetime) FROM deliberation_dossiers dl WHERE dl.dossier_id = d.id) delibere,
                    (SELECT CONCAT_WS(' ', u.prenoms, u.nom) FROM user_dossier ud JOIN user u ON u.id = ud.user_id
                      WHERE ud.dossier_id = d.id AND ud.profil = 'CONSEILLER RAPPORTEUR' ORDER BY ud.date_affectation DESC LIMIT 1) rapporteur,
                    (SELECT CONCAT_WS(' ', u.prenoms, u.nom) FROM user_dossier ud JOIN user u ON u.id = ud.user_id
                      WHERE ud.dossier_id = d.id AND ud.profil = 'GREFFIER' ORDER BY ud.date_affectation DESC LIMIT 1) greffier
               FROM dossier d LEFT JOIN structure s ON s.id = d.structure_id
              WHERE $condition",
            $params,
        );

        $dates = ['cloture', 'reception', 'date_autorisation', 'ouverture', 'fin_instruction', 'affectation', 'pg_envoi', 'pg_retour', 'arret', 'delibere'];

        return array_map(function (array $l) use ($dates) {
            foreach ($dates as $champ) {
                $l[$champ] = $l[$champ] ? new \DateTimeImmutable($l[$champ]) : null;
            }
            $l['clos'] = (bool) $l['clos'];
            $l['autorisation'] = (bool) $l['autorisation'];
            $l['id'] = self::uuid($l['id']);
            // Un retour du Parquet antérieur au dernier envoi ne compte pas : le dossier y est retourné.
            if ($l['pg_retour'] && $l['pg_envoi'] && $l['pg_retour'] < $l['pg_envoi']) {
                $l['pg_retour'] = null;
            }

            return $l;
        }, $lignes);
    }

    private function resume(array $d): array
    {
        return [
            'id' => $d['id'],
            'reference' => $d['reference'] ?: ($d['code_suivi'] ?: 'Sans référence'),
            'detail' => implode(' — ', array_filter([$d['chambre'] ?? null, $d['rapporteur'] ?? null])),
        ];
    }

    /** Identifiant hexadécimal (LOWER(HEX(id))) → forme RFC 4122 attendue par les routes. */
    private static function uuid(string $hex): string
    {
        return Uuid::fromBinary(hex2bin($hex))->toRfc4122();
    }

    public static function mediane(array $valeurs): float
    {
        sort($valeurs);
        $n = count($valeurs);
        $milieu = intdiv($n, 2);

        return $n % 2 ? $valeurs[$milieu] : ($valeurs[$milieu - 1] + $valeurs[$milieu]) / 2;
    }

    /** « 18 h », « 12 j », « 4,5 mois » */
    public static function duree(float $jours): string
    {
        $jours = max(0, $jours);
        if ($jours < 2) {
            return max(1, (int) round($jours * 24)) . ' h';
        }
        if ($jours < 61) {
            return (int) round($jours) . ' j';
        }

        return str_replace('.', ',', (string) round($jours / 30.44, 1)) . ' mois';
    }
}
