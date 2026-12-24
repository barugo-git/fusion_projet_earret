<?php

namespace App\Service\Statistiques;

use App\Controller\PresidentChambreController;
use App\Entity\Acte;
use App\Entity\DeliberationDossiers;
use App\Entity\Dossier;
use App\Entity\NotificationArret;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Chiffres du tableau de bord d'un périmètre sur une période.
 * Une ligne par dossier du périmètre avec les dates de chaque étape du circuit, puis tout est calculé ici :
 * chiffres-clés, étape courante, délais comparés au manuel, dossiers à traiter, charge de travail.
 *
 * Circuit enregistré par la plateforme : dépôt (en ligne : validation par le bureau d'orientation) →
 * autorisation d'ouverture par le président de chambre → ouverture par le greffe → transmission à une section →
 * désignation du rapporteur et du greffier → instruction → Parquet général → dossier en état → délibéré → arrêt.
 */
class TableauDeBord
{
    /** Étapes courantes, dans l'ordre du circuit. */
    public const ETAPES_COURANTES = [
        'a_valider' => 'Demande en ligne à valider',
        'a_autoriser' => 'À autoriser par le président',
        'a_ouvrir' => 'À ouvrir par le greffe',
        'a_affecter' => 'À transmettre à une section',
        'en_section' => 'Rapporteur à désigner',
        'instruction' => 'En instruction',
        'parquet' => 'Au Parquet général',
        'en_etat' => 'En état (rapport, audience)',
        'delibere' => 'En délibéré',
    ];

    /** Étapes du manuel mesurées : [date de début, date de fin, étapes courantes tant qu'elle n'est pas finie]. */
    private const BORNES = [
        'ouverture' => ['reception', 'ouverture', ['a_valider', 'a_autoriser', 'a_ouvrir']],
        'affectation' => ['ouverture', 'affectation', ['a_affecter', 'en_section']],
        'instruction' => ['affectation', 'fin_instruction', ['instruction']],
        'conclusions' => ['pg_envoi', 'pg_retour', ['parquet']],
    ];

    private const LIMITE_LISTE = 15;

    public function __construct(private readonly Connection $db)
    {
    }

    public function calculer(Perimetre $perimetre, Periode $periode): array
    {
        $ref = $periode->dateDeReference();
        $maintenant = new \DateTimeImmutable();
        $dossiers = $this->dossiers($perimetre);
        $t = $perimetre->type;
        $champEntree = match ($t) {
            Perimetre::RAPPORTEUR, Perimetre::GREFFIER => 'affectation',
            Perimetre::SECTION => 'transmission',
            Perimetre::PARQUET, Perimetre::AVOCAT => 'pg_envoi',
            default => 'reception',
        };
        $auParquet = in_array($t, [Perimetre::PARQUET, Perimetre::AVOCAT], true);

        $entrees = $sorties = $enLigne = 0;
        $parMois = array_fill_keys(array_keys($periode->mois()), ['entrees' => 0, 'sorties' => 0]);
        $enCours = [];
        foreach ($dossiers as $d) {
            $entree = $d[$champEntree];
            if ($periode->contient($entree)) {
                ++$entrees;
                ++$parMois[$entree->format('Y-m')]['entrees'];
                $enLigne += $d['externe'] ? 1 : 0;
            }
            $sortie = $auParquet ? $d['pg_retour'] : ($d['arret'] ?? ($d['clos'] ? $d['cloture'] : null));
            if ($periode->contient($sortie)) {
                ++$sorties;
                ++$parMois[$sortie->format('Y-m')]['sorties'];
            }
            $etape = $this->etape($d, $ref);
            if ($etape !== null && $entree !== null && $entree <= $ref && (!$auParquet || $etape === 'parquet')) {
                $enCours[] = $d + ['etape' => $etape];
            }
        }

        // « À traiter » et la charge décrivent le travail d'aujourd'hui, quelle que soit l'année affichée.
        $aujourdhui = $periode->estEnCours() ? $enCours : array_values(array_filter(array_map(
            fn ($d) => ($e = $this->etape($d, $maintenant)) !== null && $d[$champEntree] !== null && (!$auParquet || $e === 'parquet') ? $d + ['etape' => $e] : null,
            $dossiers,
        )));

        $parEtape = array_fill_keys(array_keys(self::ETAPES_COURANTES), 0);
        foreach ($enCours as $d) {
            ++$parEtape[$d['etape']];
        }
        // Étapes jamais vues par ce périmètre : retirées du graphique (le rapporteur ne voit pas les recours à valider).
        $parEtape = match ($t) {
            Perimetre::RAPPORTEUR, Perimetre::GREFFIER, Perimetre::SECTION => array_diff_key($parEtape, array_flip(['a_valider', 'a_autoriser', 'a_ouvrir', 'a_affecter'])),
            Perimetre::PARQUET, Perimetre::AVOCAT => [],
            default => $parEtape,
        };

        $flux = ['entrees' => $entrees, 'sorties' => $sorties, 'stock' => count($enCours),
            'ecoulement' => $entrees > 0 ? (int) round(100 * $sorties / $entrees) : null,
            'en_ligne' => $enLigne];

        return [
            'tuiles' => $this->tuiles($perimetre, $periode, $flux, $aujourdhui),
            'par_mois' => array_map(fn ($cle, $libelle) => ['mois' => $libelle] + $parMois[$cle], array_keys($periode->mois()), $periode->mois()),
            'libelles_mois' => $auParquet ? ['Dossiers reçus', 'Conclusions rendues'] : ['Entrées', 'Sorties'],
            'par_etape' => $parEtape,
            'delais' => $this->delais($dossiers, $periode, $ref, $perimetre),
            'a_traiter' => $this->aTraiter($perimetre, $aujourdhui, $maintenant),
            'charge' => $this->charge($perimetre, $aujourdhui, $maintenant),
        ];
    }

    private function tuiles(Perimetre $perimetre, Periode $periode, array $f, array $aujourdhui): array
    {
        $quand = $periode->estEnCours() ? 'aujourd\'hui' : 'à la fin de la période';
        $ecoulement = ['Taux d\'écoulement', $f['ecoulement'] === null ? '—' : $f['ecoulement'] . ' %',
            $f['ecoulement'] === null ? 'aucune entrée dans la période' : ($f['ecoulement'] >= 100 ? 'le stock diminue' : 'le stock augmente')];

        $tuiles = match ($perimetre->type) {
            Perimetre::ORIENTATION => [
                ['Recours reçus', $f['entrees'], 'dans la période'],
                ['Déposés en ligne', $f['entrees'] ? $f['en_ligne'] . ' (' . round(100 * $f['en_ligne'] / $f['entrees']) . ' %)' : '0', 'les autres au guichet'],
                ['Demandes en ligne à valider', count(array_filter($aujourdhui, fn ($d) => $d['etape'] === 'a_valider')), 'aujourd\'hui'],
                ['En attente d\'autorisation', count(array_filter($aujourdhui, fn ($d) => $d['etape'] === 'a_autoriser')), 'chez les présidents de chambre'],
            ],
            Perimetre::PARQUET, Perimetre::AVOCAT => [
                ['Dossiers communiqués', $f['entrees'], 'reçus dans la période'],
                ['Conclusions rendues', $f['sorties'], 'dans la période'],
                ['En attente de conclusions', $f['stock'], $quand],
                ['Taux d\'écoulement', $ecoulement[1], $ecoulement[2]],
            ],
            default => [
                [match ($perimetre->type) {
                    Perimetre::SECTION => 'Dossiers transmis à la section',
                    Perimetre::RAPPORTEUR => 'Dossiers reçus en affectation',
                    Perimetre::GREFFIER => 'Dossiers confiés',
                    default => 'Recours reçus',
                }, $f['entrees'], 'dans la période'],
                ['Dossiers vidés', $f['sorties'], 'arrêt rendu ou dossier clos'],
                ['Dossiers en cours', $f['stock'], $quand],
                $ecoulement,
            ],
        };

        return array_map(fn ($x) => ['libelle' => $x[0], 'valeur' => is_int($x[1]) ? number_format($x[1], 0, ',', ' ') : $x[1], 'aide' => $x[2]], $tuiles);
    }

    /**
     * Étape du dossier à la date $ref ; null s'il est sorti (arrêt, clôture), abandonné ou rejeté.
     * $d : une ligne de dossiers(). Sert aussi à l'écran de suivi des dossiers (SuiviDesDossiers).
     */
    public function etape(array $d, \DateTimeImmutable $ref): ?string
    {
        $avant = fn (?\DateTimeImmutable $date) => $date !== null && $date <= $ref;
        if ($avant($d['arret']) || ($d['clos'] && ($d['cloture'] === null || $avant($d['cloture']))) || in_array($d['etat'], ['ABANDONNE', 'REJET'], true)) {
            return null;
        }

        return match (true) {
            $avant($d['delibere']) => 'delibere',
            $avant($d['pg_envoi']) && !$avant($d['pg_retour']) => 'parquet',
            $avant($d['fin_instruction']) => 'en_etat',
            $avant($d['affectation']) => 'instruction',
            $avant($d['transmission']) => 'en_section',
            $avant($d['ouverture']) => 'a_affecter',
            $d['autorisation'] => 'a_ouvrir',
            $d['etat'] === 'NOUVEAU' => 'a_valider',
            default => 'a_autoriser',
        };
    }

    /** Pour chaque étape du manuel utile au rôle : délais des étapes terminées dans la période, et étapes en cours hors délai. */
    private function delais(array $dossiers, Periode $periode, \DateTimeImmutable $ref, Perimetre $perimetre): array
    {
        $resultat = [];
        foreach ($perimetre->etapesDuManuel() as $cle) {
            $ligne = DelaisManuel::ETAPES[$cle] + ['cle' => $cle, 'mesures' => 0, 'mediane' => null, 'dans_delai' => null, 'en_retard' => [], 'nb_en_retard' => 0];
            if (isset(self::BORNES[$cle])) {
                [$debut, $fin, $etapesCourantes] = self::BORNES[$cle];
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
                    } elseif (!$termine && $d[$debut] <= $ref && in_array($this->etape($d, $ref), $etapesCourantes, true)
                        && ($echeance = DelaisManuel::echeance($cle, $d[$debut])) < $ref) {
                        $ligne['en_retard'][] = $this->resume($d) + ['depuis' => $d[$debut], 'age' => '+ ' . self::ecart($echeance, $ref)];
                    }
                }
                $ligne['mesures'] = count($durees);
                $ligne['mediane'] = $durees ? self::duree(self::mediane($durees)) : null;
                $ligne['dans_delai'] = $durees ? (int) round(100 * $ok / count($durees)) : null;
            } elseif ($cle === 'avis_audience') {
                [$mesures, $ok] = $this->avisAudience($perimetre, $periode);
                $ligne['mesures'] = $mesures;
                $ligne['dans_delai'] = $mesures ? (int) round(100 * $ok / $mesures) : null;
            } elseif ($cle === 'arret') {
                [$durees, $ok, $ligne['en_retard']] = $this->minutesDArrets($perimetre, $periode, $ref);
                $ligne['mesures'] = count($durees);
                $ligne['mediane'] = $durees ? self::duree(self::mediane($durees)) : null;
                $ligne['dans_delai'] = $durees ? (int) round(100 * $ok / count($durees)) : null;
            } elseif ($cle === 'notification') {
                [$durees, $ok, $ligne['en_retard']] = $this->notificationsDArrets($perimetre, $periode, $ref);
                $ligne['mesures'] = count($durees);
                $ligne['mediane'] = $durees ? self::duree(self::mediane($durees)) : null;
                $ligne['dans_delai'] = $durees ? (int) round(100 * $ok / count($durees)) : null;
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
            $ok += new \DateTimeImmutable($l['envoi']) <= (new \DateTimeImmutable($l['date_audience']))->sub(new \DateInterval('P15D')) ? 1 : 0;
        }

        return [count($lignes), $ok];
    }

    /**
     * Dépôt de la minute : du prononcé (date de l'arrêt) au dépôt de la minute signée ; dans le délai si elle est
     * déposée au plus tard le 7e jour. En retard : dossiers en délibéré sans arrêt dont le prononcé annoncé remonte
     * à plus de 7 jours. Les arrêts déposés avant l'enregistrement de la date de dépôt ne comptent pas.
     *
     * @return array{0: list<float>, 1: int, 2: list<array>}
     */
    private function minutesDArrets(Perimetre $perimetre, Periode $periode, \DateTimeImmutable $ref): array
    {
        [$condition, $params] = $perimetre->condition();
        $durees = [];
        $ok = 0;
        foreach ($this->db->fetchAllAssociative(
            "SELECT a.date_arret, a.deposee_at FROM arrets a JOIN dossier d ON d.id = a.dossier_id
              WHERE a.date_arret IS NOT NULL AND a.deposee_at IS NOT NULL AND $condition",
            $params,
        ) as $l) {
            $prononce = (new \DateTimeImmutable($l['date_arret']))->setTime(0, 0);
            $depot = new \DateTimeImmutable($l['deposee_at']);
            if ($depot <= $ref && $periode->contient($depot)) {
                $durees[] = max(0, $depot->getTimestamp() - $prononce->getTimestamp()) / 86400;
                $ok += (int) $prononce->diff($depot->setTime(0, 0))->format('%r%a') <= DeliberationDossiers::DELAI_MINUTE_JOURS ? 1 : 0;
            }
        }

        $enRetard = array_values(array_filter(
            $this->minutesADeposer($perimetre, $ref),
            fn ($l) => $l['hors_delai'],
        ));

        return [$durees, $ok, $enRetard];
    }

    /**
     * Dossiers en délibéré, sans arrêt déposé, dont le prononcé annoncé est passé : minute à déposer.
     * Hors délai au-delà du 7e jour après le prononcé annoncé (une prorogation non enregistrée apparaît ici aussi).
     */
    private function minutesADeposer(Perimetre $perimetre, \DateTimeImmutable $ref): array
    {
        [$condition, $params] = $perimetre->condition();
        $lignes = $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(d.id)) id, d.reference_dossier reference, dl.prononce_prevu_le prononce
               FROM dossier d
               JOIN deliberation_dossiers dl ON dl.dossier_id = d.id
              WHERE d.etat_dossier = 'DELIBERE' AND dl.prononce_prevu_le IS NOT NULL AND dl.prononce_prevu_le <= :jour
                AND NOT EXISTS (SELECT 1 FROM arrets a WHERE a.dossier_id = d.id)
                AND NOT EXISTS (SELECT 1 FROM deliberation_dossiers dl2 WHERE dl2.dossier_id = d.id
                                AND (dl2.datetime > dl.datetime OR (dl2.datetime = dl.datetime AND dl2.id > dl.id)))
                AND $condition
              ORDER BY dl.prononce_prevu_le",
            $params + ['jour' => $ref->format('Y-m-d')],
        );

        return array_map(function ($l) use ($ref) {
            $prononce = new \DateTimeImmutable($l['prononce']);
            $echeance = $prononce->modify('+' . (DeliberationDossiers::DELAI_MINUTE_JOURS + 1) . ' days');

            return [
                'id' => self::uuid($l['id']),
                'reference' => $l['reference'] ?: 'Sans référence',
                'detail' => 'Prononcé prévu le ' . $prononce->format('d/m/Y'),
                'depuis' => $prononce,
                'age' => $echeance < $ref ? '+ ' . self::ecart($echeance, $ref) : self::ecart($prononce, $ref),
                'hors_delai' => $echeance <= $ref,
            ];
        }, $lignes);
    }

    /**
     * Notification des arrêts : un arrêt est notifié quand tous ses destinataires le sont ; sa durée va de la date de
     * l'arrêt à la dernière notification. Les arrêts déposés avant la mise en place des notifications (aucun
     * destinataire) ne comptent pas.
     *
     * @return array{0: list<float>, 1: int, 2: list<array>} [durées en jours des arrêts notifiés dans la période,
     *                                                        nombre dans le délai, arrêts encore à notifier hors délai]
     */
    private function notificationsDArrets(Perimetre $perimetre, Periode $periode, \DateTimeImmutable $ref): array
    {
        [$condition, $params] = $perimetre->condition();
        $lignes = $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(a.id)) id, a.num_arret, a.date_arret, d.reference_dossier reference,
                    MAX(n.notifiee_at) derniere, SUM(n.notifiee_at IS NULL OR n.notifiee_at > :ref) restantes
               FROM arrets a
               JOIN dossier d ON d.id = a.dossier_id
               JOIN notification_arret n ON n.arret_id = a.id
              WHERE a.date_arret IS NOT NULL AND a.date_arret <= :ref AND $condition
              GROUP BY a.id, a.num_arret, a.date_arret, d.reference_dossier",
            $params + ['ref' => $ref->format('Y-m-d H:i:s')],
        );

        $durees = $enRetard = [];
        $ok = 0;
        foreach ($lignes as $l) {
            $debut = (new \DateTimeImmutable($l['date_arret']))->setTime(0, 0);
            if ((int) $l['restantes'] === 0) {
                $fin = new \DateTimeImmutable($l['derniere']);
                if ($periode->contient($fin)) {
                    $durees[] = max(0, $fin->getTimestamp() - $debut->getTimestamp()) / 86400;
                    $ok += DelaisManuel::dansLeDelai('notification', $debut, $fin) ? 1 : 0;
                }
            } elseif (($echeance = DelaisManuel::echeance('notification', $debut)) < $ref) {
                $enRetard[] = [
                    'arret' => self::uuid($l['id']),
                    'reference' => 'Arrêt' . ($l['num_arret'] ? ' n° ' . $l['num_arret'] : '') . ($l['reference'] ? ' — ' . $l['reference'] : ''),
                    'detail' => null,
                    'depuis' => $debut,
                    'age' => '+ ' . self::ecart($echeance, $ref),
                    'hors_delai' => true,
                ];
            }
        }

        return [$durees, $ok, $enRetard];
    }

    private function aTraiter(Perimetre $perimetre, array $enCours, \DateTimeImmutable $maintenant): array
    {
        $etape = fn (string ...$etapes) => array_values(array_filter($enCours, fn ($d) => in_array($d['etape'], $etapes, true)));
        $horsDelai = fn (array $liste, string $debut, string $etapeManuel) => array_values(array_filter(
            $liste, fn ($d) => $d[$debut] && DelaisManuel::echeance($etapeManuel, $d[$debut]) < $maintenant,
        ));
        $bloc = fn (string $titre, ?string $aide, array $lignes) => ['titre' => $titre, 'aide' => $aide, 'lignes' => $lignes];
        $liste = fn (array $dossiers, string $depuis, ?string $etapeManuel) => $this->avecAnciennete($dossiers, $depuis, $etapeManuel, $maintenant);

        $blocs = match ($perimetre->type) {
            Perimetre::COUR => [
                'anciens' => $bloc('Dossiers en cours depuis plus d\'un an', 'Depuis la réception du recours.', $liste(
                    array_values(array_filter($enCours, fn ($d) => $d['reception'] && $d['reception'] < $maintenant->modify('-1 year'))), 'reception', null)),
                'instruction' => $bloc('Instructions au-delà de 6 mois', 'Délai du manuel : 6 mois sauf urgence.', $liste(
                    $horsDelai($etape('instruction'), 'affectation', 'instruction'), 'affectation', 'instruction')),
                'parquet' => $bloc('Conclusions du Parquet attendues depuis plus de 2 mois', null, $liste(
                    $horsDelai($etape('parquet'), 'pg_envoi', 'conclusions'), 'pg_envoi', 'conclusions')),
            ],
            Perimetre::GREFFE => [
                'a_ouvrir' => $bloc('Dossiers autorisés à ouvrir', 'Ouverture dans les 24 h (ancienneté comptée depuis l\'autorisation du président).', $liste($etape('a_ouvrir'), 'date_autorisation', 'ouverture')),
                'actes' => $bloc('Actes en attente de votre signature', null, $this->actes([Acte::STATUT_A_SIGNER], null)),
                'roles' => $bloc('Audiences des 15 prochains jours sans rôle envoyé', 'Le rôle et les avis d\'audience partent au moins 15 jours avant l\'audience.', $this->audiencesSansRole()),
                'minutes' => $bloc('Arrêts prononcés : minute à déposer', 'Dépôt de la minute signée dans les 7 jours du prononcé.', $this->minutesADeposer($perimetre, $maintenant)),
                'arrets' => $bloc('Arrêts à notifier', 'Notification aux parties et au Parquet général dans les 15 jours de l\'arrêt.', $this->arretsANotifier($perimetre, $maintenant)),
                'mesures' => $this->blocMesures($perimetre, $maintenant, true),
            ],
            Perimetre::CHAMBRE => [
                'a_autoriser' => $bloc('Recours reçus à autoriser', 'Le manuel prévoit l\'ouverture dans les 24 h suivant la réception.', $liste($etape('a_autoriser'), 'reception', 'ouverture')),
                'a_affecter' => $bloc('Dossiers ouverts à transmettre à une section', 'Désignation du rapporteur dans les 24 h suivant l\'ouverture.', $liste($etape('a_affecter'), 'ouverture', 'affectation')),
                'parquet' => $bloc('Dossiers au Parquet général', 'Conclusions attendues dans les 2 mois.', $liste($etape('parquet'), 'pg_envoi', 'conclusions')),
                'mesures' => $this->blocMesures($perimetre, $maintenant, true),
            ],
            Perimetre::SECTION => [
                'en_section' => $bloc('Dossiers reçus : rapporteur et greffier à désigner', 'Le manuel prévoit la désignation dans les 24 h.', $liste($etape('en_section'), 'transmission', 'affectation')),
                'instruction' => $bloc('Instructions au-delà de 6 mois', 'Délai du manuel : 6 mois sauf urgence.', $liste(
                    $horsDelai($etape('instruction'), 'affectation', 'instruction'), 'affectation', 'instruction')),
                'mesures' => $this->blocMesures($perimetre, $maintenant, true),
            ],
            Perimetre::RAPPORTEUR => [
                'instruction' => $bloc('Mes dossiers en instruction', 'Instruction en 6 mois sauf urgence.', $liste($etape('instruction'), 'affectation', 'instruction')),
                'en_etat' => $bloc('Mes dossiers en état', 'Rapport à déposer, puis mise au rôle.', $liste($etape('en_etat'), 'fin_instruction', null)),
                'mesures' => $this->blocMesures($perimetre, $maintenant, true),
            ],
            Perimetre::GREFFIER => [
                'mesures' => $this->blocMesures($perimetre, $maintenant, false),
                'a_corriger' => $bloc('Actes renvoyés pour correction', 'Le greffier en chef a demandé une correction avant signature.', $this->actes([Acte::STATUT_A_CORRIGER], $perimetre)),
                'a_envoyer' => $bloc('Actes signés à envoyer', null, $this->actes([Acte::STATUT_SIGNE], $perimetre)),
                'minutes' => $bloc('Arrêts prononcés : minute à déposer', 'Dépôt de la minute signée dans les 7 jours du prononcé.', $this->minutesADeposer($perimetre, $maintenant)),
                'arrets' => $bloc('Arrêts à notifier', 'Notification aux parties et au Parquet général dans les 15 jours de l\'arrêt.', $this->arretsANotifier($perimetre, $maintenant)),
                'audiences' => $bloc('Mes prochaines audiences (30 jours)', null, $this->prochainesAudiences($perimetre)),
            ],
            Perimetre::ORIENTATION => [
                'a_valider' => $bloc('Demandes en ligne à valider', 'Enregistrement immédiat ; ouverture du dossier dans les 24 h.', $liste($etape('a_valider'), 'reception', 'ouverture')),
                'a_autoriser' => $bloc('Recours transmis, en attente d\'autorisation', 'Chez le président de chambre ; pour information.', $liste($etape('a_autoriser'), 'reception', 'ouverture')),
            ],
            Perimetre::PARQUET, Perimetre::AVOCAT => [
                'parquet' => $bloc('Dossiers en attente de conclusions', 'Conclusions écrites dans les 2 mois sauf urgence.', $liste($etape('parquet'), 'pg_envoi', 'conclusions')),
            ],
        };

        foreach ($blocs as &$b) {
            $b['total'] = count($b['lignes']);
            $b['lignes'] = array_slice($b['lignes'], 0, self::LIMITE_LISTE);
        }

        return $blocs;
    }

    /** Dossiers d'une étape, du plus ancien au plus récent, avec leur ancienneté et le dépassement éventuel. */
    private function avecAnciennete(array $dossiers, string $depuis, ?string $etapeManuel, \DateTimeImmutable $ref): array
    {
        $lignes = array_map(fn ($d) => $this->resume($d) + [
            'depuis' => $d[$depuis],
            'age' => $d[$depuis] ? self::ecart($d[$depuis], $ref) : null,
            'hors_delai' => $d[$depuis] && $etapeManuel && DelaisManuel::echeance($etapeManuel, $d[$depuis]) < $ref,
        ], $dossiers);
        usort($lignes, fn ($a, $b) => ($a['depuis'] ?? $ref) <=> ($b['depuis'] ?? $ref));

        return $lignes;
    }

    /** Actes d'un statut ; pour un greffier, seulement ceux qu'il a rédigés. */
    private function actes(array $statuts, ?Perimetre $redacteur): array
    {
        $sql = "SELECT LOWER(HEX(a.id)) id, a.titre, COALESCE(a.soumis_at, a.updated_at, a.created_at) depuis, a.statut,
                       d.reference_dossier reference, CONCAT_WS(' ', u.prenoms, u.nom) redacteur
                  FROM acte a LEFT JOIN dossier d ON d.id = a.dossier_id LEFT JOIN user u ON u.id = a.redige_par_id
                 WHERE a.statut IN (:statuts)" . ($redacteur ? ' AND a.redige_par_id = :moi' : '') . ' ORDER BY depuis';
        $params = ['statuts' => $statuts] + ($redacteur ? ['moi' => $redacteur->user->getId()->toBinary()] : []);

        return array_map(fn ($l) => [
            'acte' => self::uuid($l['id']),
            'reference' => $l['titre'] . ($l['reference'] ? ' — ' . $l['reference'] : ''),
            'detail' => $redacteur ? null : $l['redacteur'],
            'depuis' => $l['depuis'] ? new \DateTimeImmutable($l['depuis']) : null,
            'age' => null,
            'hors_delai' => false,
        ], $this->db->fetchAllAssociative($sql, $params, ['statuts' => ArrayParameterType::STRING]));
    }

    /** Arrêts dont au moins un destinataire n'est pas encore notifié, du plus ancien au plus récent. */
    private function arretsANotifier(Perimetre $perimetre, \DateTimeImmutable $maintenant): array
    {
        [$condition, $params] = $perimetre->condition();

        return array_map(function ($l) use ($maintenant) {
            $date = $l['date_arret'] ? new \DateTimeImmutable($l['date_arret']) : null;

            return [
                'arret' => self::uuid($l['id']),
                'reference' => 'Arrêt' . ($l['num_arret'] ? ' n° ' . $l['num_arret'] : '') . ($l['reference'] ? ' — ' . $l['reference'] : ''),
                'detail' => $l['a_faire'] . ' destinataire' . ($l['a_faire'] > 1 ? 's' : '') . ' à notifier',
                'depuis' => $date,
                'age' => $date ? self::ecart($date, $maintenant) : null,
                'hors_delai' => $date && $date->setTime(0, 0)->modify('+' . NotificationArret::DELAI_JOURS . ' days') < $maintenant,
            ];
        }, $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(a.id)) id, a.num_arret, a.date_arret, d.reference_dossier reference, COUNT(n.id) a_faire
               FROM arrets a
               JOIN dossier d ON d.id = a.dossier_id
               JOIN notification_arret n ON n.arret_id = a.id AND n.notifiee_at IS NULL
              WHERE $condition
              GROUP BY a.id, a.num_arret, a.date_arret, d.reference_dossier
              ORDER BY a.date_arret",
            $params,
        ));
    }

    private function audiencesSansRole(): array
    {
        return array_map(fn ($l) => [
            'audience' => self::uuid($l['id']),
            'reference' => 'Audience du ' . (new \DateTimeImmutable($l['date_audience']))->format('d/m/Y'),
            'detail' => $l['nb'] . ' dossier' . ($l['nb'] > 1 ? 's' : ''),
            'depuis' => new \DateTimeImmutable($l['date_audience']),
            'age' => null,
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

    private function prochainesAudiences(Perimetre $perimetre): array
    {
        [$condition, $params] = $perimetre->condition();

        return array_map(fn ($l) => [
            'audience' => self::uuid($l['id']),
            'reference' => 'Audience du ' . (new \DateTimeImmutable($l['date_audience']))->format('d/m/Y'),
            'detail' => $l['nb'] . ' de mes dossiers' . ($l['role'] ? ' — rôle envoyé' : ' — rôle non envoyé'),
            'depuis' => new \DateTimeImmutable($l['date_audience']),
            'age' => null,
            'hors_delai' => !$l['role'] && new \DateTimeImmutable($l['date_audience']) < new \DateTimeImmutable('+15 days'),
        ], $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(a.id)) id, a.date_audience, COUNT(DISTINCT d.id) nb,
                    EXISTS (SELECT 1 FROM acte r WHERE r.audience_id = a.id AND r.type = :type_role AND r.envoye_at IS NOT NULL) role
               FROM audience a JOIN dossier_audience da ON da.audience_id = a.id JOIN dossier d ON d.id = da.dossier_id
              WHERE a.date_audience >= CURDATE() AND a.date_audience < CURDATE() + INTERVAL 30 DAY AND $condition
              GROUP BY a.id, a.date_audience ORDER BY a.date_audience",
            $params + ['type_role' => Acte::TYPE_ROLE],
        ));
    }

    /**
     * Mesures d'instruction non exécutées (réponse non marquée « terminée ») des dossiers du périmètre.
     * $seulementEchues : uniquement celles dont l'échéance est passée ; sinon toutes, par échéance.
     */
    private function blocMesures(Perimetre $perimetre, \DateTimeImmutable $maintenant, bool $seulementEchues): array
    {
        [$condition, $params] = $perimetre->condition();
        $lignes = array_map(function ($l) use ($maintenant) {
            $echeance = $l['echeance'] ? new \DateTimeImmutable($l['echeance']) : null;
            $echue = $echeance && $echeance < $maintenant;

            return [
                'id' => self::uuid($l['dossier_id']),
                'reference' => $l['reference'] ?: ($l['code_suivi'] ?: 'Sans référence'),
                'detail' => trim(($l['libelle'] ?? 'Mesure') . ($l['greffier'] ? ' — ' . $l['greffier'] : '')),
                'depuis' => $echeance,
                'age' => $echeance ? ($echue ? 'échue depuis ' . self::ecart($echeance, $maintenant) : 'échéance dans ' . self::ecart($maintenant, $echeance)) : null,
                'hors_delai' => $echue,
            ];
        }, $this->db->fetchAllAssociative(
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
                AND COALESCE(d.clos, 0) = 0" . ($seulementEchues ? ' AND m.termine_at < :maintenant' : '') . '
              ORDER BY m.termine_at',
            $params + ['exclues' => [Dossier::NATURE_COMMUNICATION_CONCLUSIONS, 'PG']] + ($seulementEchues ? ['maintenant' => $maintenant->format('Y-m-d H:i:s')] : []),
            ['exclues' => ArrayParameterType::STRING],
        ));

        return $seulementEchues
            ? ['titre' => 'Mesures d\'instruction échues non exécutées', 'aide' => 'Échéance dépassée et réponse non marquée « terminée ».', 'lignes' => $lignes]
            : ['titre' => 'Mesures d\'instruction à exécuter', 'aide' => 'Réponse non marquée « terminée », par échéance.', 'lignes' => $lignes];
    }

    /**
     * Répartition des dossiers en cours aujourd'hui :
     * par rapporteur (président de chambre, président de section), par greffier (greffier en chef),
     * par chambre (Président de la Cour, bureau d'orientation), par avocat général (procureur général).
     */
    private function charge(Perimetre $perimetre, array $enCours, \DateTimeImmutable $maintenant): ?array
    {
        [$cle, $titre, $colonne] = match ($perimetre->type) {
            Perimetre::CHAMBRE, Perimetre::SECTION => ['rapporteur', 'Charge de travail des rapporteurs', 'Rapporteur'],
            Perimetre::GREFFE => ['greffier', 'Charge de travail des greffiers', 'Greffier'],
            Perimetre::COUR, Perimetre::ORIENTATION => ['chambre', 'Dossiers en cours par chambre', 'Chambre'],
            Perimetre::PARQUET => ['avocat_general', 'Dossiers en attente par avocat général', 'Avocat général'],
            default => [null, null, null],
        };
        if ($cle === null) {
            return null;
        }
        $parquet = $perimetre->type === Perimetre::PARQUET;
        $parNom = $cle === 'chambre';
        $lignes = [];
        foreach ($enCours as $d) {
            if (!$parNom && in_array($d['etape'], ['a_valider', 'a_autoriser', 'a_ouvrir', 'a_affecter', 'en_section'], true)) {
                continue;
            }
            $nom = $d[$cle] ?: ($parNom ? 'Chambre non désignée' : 'Non désigné');
            $lignes[$nom] ??= ['nom' => $nom, 'total' => 0, 'a' => 0, 'b' => 0];
            ++$lignes[$nom]['total'];
            if ($parquet) {
                ++$lignes[$nom]['a'];
                $lignes[$nom]['b'] += DelaisManuel::echeance('conclusions', $d['pg_envoi']) < $maintenant ? 1 : 0;
            } elseif ($d['etape'] === 'instruction') {
                ++$lignes[$nom]['a'];
                $lignes[$nom]['b'] += $d['affectation'] && DelaisManuel::echeance('instruction', $d['affectation']) < $maintenant ? 1 : 0;
            }
        }
        usort($lignes, fn ($x, $y) => $y['total'] <=> $x['total'] ?: strcmp($x['nom'], $y['nom']));

        return [
            'titre' => $titre,
            'colonne' => $colonne,
            'colonnes' => $parquet ? ['En attente de conclusions', 'Au-delà de 2 mois'] : ['En instruction', 'Instruction au-delà de 6 mois'],
            'aide' => 'Dossiers en cours aujourd\'hui.' . (in_array($perimetre->type, [Perimetre::CHAMBRE, Perimetre::SECTION, Perimetre::GREFFE, Perimetre::PARQUET], true)
                ? ' Visible uniquement par vous.' : ''),
            'lignes' => array_values($lignes),
        ];
    }

    /** Dossiers du périmètre, une ligne chacun, avec les dates de chaque étape du circuit (DateTimeImmutable ou null). */
    public function dossiers(Perimetre $perimetre): array
    {
        [$condition, $params] = $perimetre->condition();
        $personne = fn (string $profil) => "(SELECT CONCAT_WS(' ', u.prenoms, u.nom) FROM user_dossier ud JOIN user u ON u.id = ud.user_id
                      WHERE ud.dossier_id = d.id AND ud.profil = '$profil' ORDER BY ud.date_affectation DESC LIMIT 1)";
        $lignes = $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(d.id)) id, d.reference_dossier reference, d.code_suivi, d.etat_dossier etat, COALESCE(d.clos, 0) clos,
                    COALESCE(d.externe, 0) externe, d.date_cloture cloture, COALESCE(d.date_enregistrement, d.created_at) reception,
                    COALESCE(d.autorisation, 0) autorisation, COALESCE(d.date_autorisation, d.updated_at) date_autorisation,
                    d.date_ouverture ouverture, d.fin_mesures_instruction_at fin_instruction, s.name chambre,
                    COALESCE(
                        (SELECT MIN(t.date_affection) FROM affecter_user t WHERE t.dossier_id = d.id AND t.motif = :motif_section),
                        (SELECT MIN(a.date_affectation) FROM affecter_section a WHERE a.dossier_id = d.id)
                    ) transmission,
                    COALESCE(
                        (SELECT MIN(a.date_affectation) FROM affecter_section a WHERE a.dossier_id = d.id AND a.conseiller_rapporteur_id IS NOT NULL),
                        (SELECT MIN(ud.date_affectation) FROM user_dossier ud WHERE ud.dossier_id = d.id AND ud.profil = 'CONSEILLER RAPPORTEUR')
                    ) affectation,
                    (SELECT MIN(x.date_affection) FROM affecter_structure x JOIN structure sx ON sx.id = x.structure_id
                      WHERE x.dossier_id = d.id AND sx.code_structure = 'PG') pg_envoi,
                    (SELECT MAX(x.date_affection) FROM affecter_structure x JOIN structure sx ON sx.id = x.de_id
                      WHERE x.dossier_id = d.id AND sx.code_structure = 'PG') pg_retour,
                    (SELECT MIN(ar.date_arret) FROM arrets ar WHERE ar.dossier_id = d.id) arret,
                    (SELECT MAX(dl.datetime) FROM deliberation_dossiers dl WHERE dl.dossier_id = d.id) delibere,
                    {$personne('CONSEILLER RAPPORTEUR')} rapporteur,
                    {$personne('GREFFIER')} greffier,
                    {$personne('AVOCAT GENERAL')} avocat_general
               FROM dossier d LEFT JOIN structure s ON s.id = d.structure_id
              WHERE $condition",
            $params + ['motif_section' => PresidentChambreController::MOTIF_TRANSMISSION_SECTION],
        );

        $dates = ['cloture', 'reception', 'date_autorisation', 'ouverture', 'fin_instruction', 'transmission', 'affectation', 'pg_envoi', 'pg_retour', 'arret', 'delibere'];

        return array_map(function (array $l) use ($dates) {
            foreach ($dates as $champ) {
                $l[$champ] = $l[$champ] ? new \DateTimeImmutable($l[$champ]) : null;
            }
            $l['id'] = self::uuid($l['id']);
            $l['clos'] = (bool) $l['clos'];
            $l['externe'] = (bool) $l['externe'];
            $l['autorisation'] = (bool) $l['autorisation'];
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

    private static function ecart(\DateTimeInterface $de, \DateTimeInterface $a): string
    {
        return self::duree(($a->getTimestamp() - $de->getTimestamp()) / 86400);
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
