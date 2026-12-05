<?php

namespace App\Service;

use App\Entity\AvocatBarreau;
use App\Repository\AvocatBarreauRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Import du tableau des avocats fourni par l'Ordre (.xlsx ou .csv) dans l'annuaire.
 *
 * Le .xlsx est lu directement (archive zip + XML) : pas de dépendance à PhpSpreadsheet.
 * Seule la première feuille est lue ; la ligne d'en-tête est cherchée dans les 10 premières lignes
 * et les colonnes sont reconnues par leur intitulé (« Nom », « Prénoms », « E-mail », « Tél. »…).
 *
 * Rapprochement d'une ligne avec l'annuaire : n° d'inscription, sinon email, sinon nom + prénoms.
 */
class ImportAvocats
{
    public const CHAMPS = ['numeroInscription', 'nom', 'prenoms', 'nomComplet', 'cabinet', 'email', 'telephone', 'adresse'];
    public const MAX_LIGNES = 5000;
    private const MAX_XML_OCTETS = 30 * 1024 * 1024;

    /** Intitulés reconnus, comparés sans accents, espaces ni ponctuation. */
    private const ENTETES = [
        'numeroInscription' => ['n', 'no', 'num', 'numero', 'numeroinscription', 'numerodinscription', 'ninscription', 'noinscription',
            'ndinscription', 'matricule', 'numeroordre', 'nordre', 'numerotableau', 'ntableau'],
        'nom' => ['nom', 'noms', 'nomavocat', 'nomdelavocat', 'nomdefamille'],
        'prenoms' => ['prenom', 'prenoms'],
        'nomComplet' => ['nometprenoms', 'nometprenom', 'nomsetprenoms', 'nomprenoms', 'nomprenom', 'avocat', 'nomcomplet', 'identite'],
        'cabinet' => ['cabinet', 'nomducabinet', 'nomcabinet', 'scp', 'societe', 'structure'],
        'email' => ['email', 'mail', 'courriel', 'adresseemail', 'adressemail', 'adressecourriel', 'emailprofessionnel'],
        'telephone' => ['telephone', 'telephones', 'tel', 'tels', 'contact', 'contacts', 'portable', 'cellulaire', 'numerodetelephone'],
        'adresse' => ['adresse', 'adressepostale', 'adressecabinet', 'adresseducabinet', 'siege', 'localisation'],
    ];

    public function __construct(
        private readonly AvocatBarreauRepository $repository,
        private readonly EntityManagerInterface $em,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * Lit le fichier et renvoie les lignes avec les champs reconnus.
     *
     * @return array{lignes: list<array<string, mixed>>, colonnes: array<string, string>}
     */
    public function lire(string $chemin, string $nomOriginal): array
    {
        $extension = strtolower(pathinfo($nomOriginal, PATHINFO_EXTENSION));
        $tableau = match ($extension) {
            'xlsx' => $this->lireXlsx($chemin),
            'csv', 'txt' => $this->lireCsv($chemin),
            default => throw new \InvalidArgumentException('Format non pris en charge : enregistrez le tableau en .xlsx ou en .csv.'),
        };

        // Ligne d'en-tête : la première des 10 premières lignes où l'on reconnaît un nom.
        foreach (array_slice($tableau, 0, 10, true) as $index => $cellules) {
            $colonnes = $this->reconnaitreEntetes($cellules);
            if (isset($colonnes['nom']) || isset($colonnes['nomComplet'])) {
                return ['lignes' => $this->extraireLignes($tableau, $index, $colonnes), 'colonnes' => array_map(fn ($i) => $cellules[$i], $colonnes)];
            }
        }

        throw new \InvalidArgumentException('Ligne d\'en-tête introuvable : le tableau doit avoir une colonne « Nom » (ou « Nom et prénoms »). Téléchargez le modèle.');
    }

    /**
     * Rapproche les lignes de l'annuaire. En simulation, rien n'est enregistré.
     *
     * @return array{crees: int, modifies: int, inchanges: int, desactives: int, erreurs: list<string>, avertissements: list<string>}
     */
    public function importer(array $lignes, bool $desactiverAbsents, bool $simulation): array
    {
        $rapport = ['crees' => 0, 'modifies' => 0, 'inchanges' => 0, 'desactives' => 0, 'erreurs' => [], 'avertissements' => []];

        $parNumero = $parEmail = $parNom = [];
        $existants = $this->repository->findAll();
        $empreintes = new \SplObjectStorage(); // état avant import, pour compter les fiches réellement modifiées
        foreach ($existants as $avocat) {
            $this->indexer($avocat, $parNumero, $parEmail, $parNom);
            $empreintes[$avocat] = $this->empreinte($avocat);
        }

        $vus = new \SplObjectStorage();
        $contrainteEmail = new Email();
        foreach ($lignes as $ligne) {
            $n = $ligne['ligne'];
            if (empty($ligne['nom'])) {
                $rapport['erreurs'][] = "Ligne $n : nom absent, ligne ignorée.";
                continue;
            }
            if (!empty($ligne['email']) && count($this->validator->validate($ligne['email'], $contrainteEmail)) > 0) {
                $rapport['avertissements'][] = "Ligne $n ({$ligne['nom']}) : email « {$ligne['email']} » invalide, non repris.";
                $ligne['email'] = null;
            }

            $avocat = $this->trouver($ligne, $parNumero, $parEmail, $parNom);
            $nouveau = $avocat === null;
            if ($nouveau) {
                $avocat = new AvocatBarreau();
            } elseif ($vus->contains($avocat)) {
                $rapport['avertissements'][] = "Ligne $n ({$ligne['nom']}) : avocat déjà présent plus haut dans le fichier, ligne fusionnée.";
            }

            $avocat->setNom($ligne['nom'])
                ->setPrenoms($ligne['prenoms'] ?? null ?: $avocat->getPrenoms())
                ->setCabinet($ligne['cabinet'] ?? null ?: $avocat->getCabinet())
                ->setEmail($ligne['email'] ?? null ?: $avocat->getEmail())
                ->setTelephone($ligne['telephone'] ?? null ?: $avocat->getTelephone())
                ->setAdresse($ligne['adresse'] ?? null ?: $avocat->getAdresse())
                ->setActif(true);
            if (!empty($ligne['numeroInscription'])) {
                $avocat->setNumeroInscription($ligne['numeroInscription']);
            }
            $vus->attach($avocat);

            if ($nouveau) {
                ++$rapport['crees'];
                if (!$simulation) {
                    $this->em->persist($avocat);
                }
            }
            $this->indexer($avocat, $parNumero, $parEmail, $parNom);
        }

        // Bilan par fiche existante (un doublon dans le fichier ne compte qu'une fois).
        foreach ($existants as $avocat) {
            if ($vus->contains($avocat)) {
                if ($empreintes[$avocat] !== $this->empreinte($avocat)) {
                    ++$rapport['modifies'];
                    $avocat->setUpdatedAt(new \DateTimeImmutable());
                } else {
                    ++$rapport['inchanges'];
                }
            } elseif ($desactiverAbsents && $avocat->isActif()) {
                $avocat->setActif(false)->setUpdatedAt(new \DateTimeImmutable());
                ++$rapport['desactives'];
            }
        }

        if ($simulation) {
            $this->em->clear(); // abandonne les modifications faites sur les fiches existantes
        } else {
            $this->em->flush();
        }

        return $rapport;
    }

    /** Fichier modèle à remplir (CSV lisible par Excel). */
    public static function modeleCsv(): string
    {
        $lignes = [
            ['N° inscription', 'Nom', 'Prénoms', 'Cabinet', 'Email', 'Téléphone', 'Adresse'],
            ['123', 'DUPONT', 'Jean Marc', 'Cabinet Dupont & Associés', 'jm.dupont@exemple.bj', '+229 01 00 00 00 00', 'Cotonou, quartier …'],
        ];

        return "\xEF\xBB\xBF" . implode("\r\n", array_map(fn ($l) => implode(';', array_map(
            fn ($v) => '"' . str_replace('"', '""', $v) . '"', $l)), $lignes)) . "\r\n";
    }

    private function trouver(array $ligne, array $parNumero, array $parEmail, array $parNom): ?AvocatBarreau
    {
        if (!empty($ligne['numeroInscription']) && isset($parNumero[self::cle($ligne['numeroInscription'])])) {
            return $parNumero[self::cle($ligne['numeroInscription'])];
        }
        if (!empty($ligne['email']) && isset($parEmail[mb_strtolower($ligne['email'])])) {
            $avocat = $parEmail[mb_strtolower($ligne['email'])];
            // Même email mais autre n° d'inscription : ce n'est pas le même avocat.
            if (empty($ligne['numeroInscription']) || $avocat->getNumeroInscription() === null) {
                return $avocat;
            }
        }
        $cleNom = self::cle($ligne['nom'] . ' ' . ($ligne['prenoms'] ?? ''));
        if (isset($parNom[$cleNom]) && (empty($ligne['numeroInscription']) || $parNom[$cleNom]->getNumeroInscription() === null)) {
            return $parNom[$cleNom];
        }

        return null;
    }

    private function indexer(AvocatBarreau $avocat, array &$parNumero, array &$parEmail, array &$parNom): void
    {
        if ($avocat->getNumeroInscription()) {
            $parNumero[self::cle($avocat->getNumeroInscription())] = $avocat;
        }
        if ($avocat->getEmail()) {
            $parEmail[$avocat->getEmail()] = $avocat;
        }
        $parNom[self::cle($avocat->getNom() . ' ' . $avocat->getPrenoms())] = $avocat;
    }

    private function empreinte(AvocatBarreau $a): string
    {
        return serialize([$a->getNumeroInscription(), $a->getNom(), $a->getPrenoms(), $a->getCabinet(), $a->getEmail(),
            $a->getTelephone(), $a->getAdresse(), $a->isActif()]);
    }

    /** Clé de comparaison : minuscules, sans accents, espaces ni ponctuation. */
    private static function cle(string $texte): string
    {
        $texte = \Normalizer::normalize(mb_strtolower(trim($texte)), \Normalizer::FORM_D);

        return preg_replace('/[^a-z0-9]/', '', preg_replace('/\p{Mn}/u', '', $texte));
    }

    /** @return array<string, int> champ => index de colonne */
    private function reconnaitreEntetes(array $cellules): array
    {
        $colonnes = [];
        foreach ($cellules as $index => $valeur) {
            $cle = self::cle((string) $valeur);
            foreach (self::ENTETES as $champ => $intitules) {
                if (!isset($colonnes[$champ]) && in_array($cle, $intitules, true)) {
                    $colonnes[$champ] = $index;
                    break;
                }
            }
        }

        return $colonnes;
    }

    private function extraireLignes(array $tableau, int $indexEntete, array $colonnes): array
    {
        $lignes = [];
        foreach ($tableau as $index => $cellules) {
            if ($index <= $indexEntete) {
                continue;
            }
            $ligne = ['ligne' => $index + 1];
            foreach ($colonnes as $champ => $i) {
                $valeur = trim(preg_replace('/\s+/u', ' ', (string) ($cellules[$i] ?? '')));
                $ligne[$champ] = $valeur !== '' ? $valeur : null;
            }
            if (count(array_filter($ligne, fn ($v) => $v !== null)) === 1) {
                continue; // ligne vide
            }
            if (!empty($ligne['nomComplet']) && empty($ligne['nom'])) {
                [$ligne['nom'], $prenoms] = self::separerNomPrenoms($ligne['nomComplet']);
                $ligne['prenoms'] ??= $prenoms;
            }
            unset($ligne['nomComplet']);
            $lignes[] = $ligne;
            if (count($lignes) > self::MAX_LIGNES) {
                throw new \InvalidArgumentException('Le fichier dépasse ' . self::MAX_LIGNES . ' lignes.');
            }
        }

        return $lignes;
    }

    /** « DUPONT Jean Marc » → nom = mots en majuscules en tête, prénoms = le reste. Sans majuscules : tout va au nom. */
    private static function separerNomPrenoms(string $complet): array
    {
        $complet = preg_replace('/^(Me|Maître|Maitre)\.?\s+/iu', '', $complet);
        $mots = explode(' ', $complet);
        $nom = [];
        while ($mots && mb_strlen($mots[0]) > 1 && mb_strtoupper($mots[0]) === $mots[0]) {
            $nom[] = array_shift($mots);
        }
        if (!$nom || !$mots) {
            return [$complet, null];
        }

        return [implode(' ', $nom), implode(' ', $mots)];
    }

    /** @return array<int, array<int, string>> lignes indexées à partir de 0, cellules par index de colonne */
    private function lireXlsx(string $chemin): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($chemin) !== true) {
            throw new \InvalidArgumentException('Fichier Excel illisible.');
        }
        try {
            $feuille = $this->cheminPremiereFeuille($zip);
            $partages = [];
            if (($xml = $this->xmlDuZip($zip, 'xl/sharedStrings.xml', false)) !== null) {
                foreach ($xml->si as $si) {
                    $partages[] = $this->texteRiche($si);
                }
            }
            $xml = $this->xmlDuZip($zip, $feuille, true);
            $tableau = [];
            foreach ($xml->sheetData->row as $row) {
                $numero = (int) $row['r'] - 1;
                $cellules = [];
                $position = 0;
                foreach ($row->c as $c) {
                    $position = isset($c['r']) ? self::indexColonne((string) $c['r']) : $position;
                    $cellules[$position] = $this->valeurCellule($c, $partages);
                    ++$position;
                }
                $tableau[$numero >= 0 ? $numero : count($tableau)] = $cellules;
                if (count($tableau) > self::MAX_LIGNES + 10) {
                    throw new \InvalidArgumentException('Le fichier dépasse ' . self::MAX_LIGNES . ' lignes.');
                }
            }

            return $tableau;
        } finally {
            $zip->close();
        }
    }

    private function cheminPremiereFeuille(\ZipArchive $zip): string
    {
        $classeur = $this->xmlDuZip($zip, 'xl/workbook.xml', true);
        $liens = $this->xmlDuZip($zip, 'xl/_rels/workbook.xml.rels', false);
        $premiere = $classeur->sheets->sheet[0] ?? null;
        if ($premiere !== null && $liens !== null) {
            $rid = (string) $premiere->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            foreach ($liens->Relationship as $lien) {
                if ((string) $lien['Id'] === $rid) {
                    $cible = ltrim((string) $lien['Target'], '/');

                    return str_starts_with($cible, 'xl/') ? $cible : 'xl/' . $cible;
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    private function xmlDuZip(\ZipArchive $zip, string $nom, bool $obligatoire): ?\SimpleXMLElement
    {
        $stat = $zip->statName($nom);
        if ($stat === false) {
            if ($obligatoire) {
                throw new \InvalidArgumentException('Fichier Excel incomplet (' . $nom . ' absent).');
            }

            return null;
        }
        if ($stat['size'] > self::MAX_XML_OCTETS) {
            throw new \InvalidArgumentException('Fichier Excel trop volumineux.');
        }
        $contenu = $zip->getFromName($nom);
        // Pas de DTD dans un classeur Excel : on refuse plutôt que de la traiter.
        if ($contenu === false || stripos($contenu, '<!DOCTYPE') !== false) {
            throw new \InvalidArgumentException('Fichier Excel invalide.');
        }
        $xml = simplexml_load_string($contenu, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        if ($xml === false) {
            throw new \InvalidArgumentException('Fichier Excel invalide.');
        }

        return $xml;
    }

    private function valeurCellule(\SimpleXMLElement $c, array $partages): string
    {
        $type = (string) $c['t'];
        if ($type === 'inlineStr') {
            return $this->texteRiche($c->is);
        }
        $valeur = (string) $c->v;
        if ($type === 's') {
            return $partages[(int) $valeur] ?? '';
        }
        // Nombres (n° d'inscription, téléphone saisi en nombre) : pas de notation scientifique.
        if (($type === '' || $type === 'n') && is_numeric($valeur) && (float) $valeur == floor((float) $valeur) && abs((float) $valeur) < 1e15) {
            return sprintf('%.0f', (float) $valeur);
        }

        return $valeur;
    }

    private function texteRiche(\SimpleXMLElement $element): string
    {
        if (isset($element->t)) {
            return (string) $element->t;
        }
        $texte = '';
        foreach ($element->r as $r) {
            $texte .= (string) $r->t;
        }

        return $texte;
    }

    private static function indexColonne(string $reference): int
    {
        $lettres = preg_replace('/[^A-Z]/', '', strtoupper($reference));
        $index = 0;
        foreach (str_split($lettres) as $lettre) {
            $index = $index * 26 + (ord($lettre) - 64);
        }

        return $index - 1;
    }

    private function lireCsv(string $chemin): array
    {
        $contenu = file_get_contents($chemin);
        if ($contenu === false) {
            throw new \InvalidArgumentException('Fichier illisible.');
        }
        $contenu = preg_replace('/^\xEF\xBB\xBF/', '', $contenu);
        if (!mb_check_encoding($contenu, 'UTF-8')) {
            $contenu = mb_convert_encoding($contenu, 'UTF-8', 'Windows-1252'); // CSV enregistré par Excel sous Windows
        }
        $premiere = strtok($contenu, "\n") ?: '';
        $separateurs = [';' => substr_count($premiere, ';'), ',' => substr_count($premiere, ','), "\t" => substr_count($premiere, "\t")];
        arsort($separateurs);
        $separateur = array_key_first($separateurs);

        $flux = fopen('php://memory', 'r+');
        fwrite($flux, $contenu);
        rewind($flux);
        $tableau = [];
        while (($cellules = fgetcsv($flux, 0, $separateur, '"', '')) !== false) {
            $tableau[] = $cellules;
            if (count($tableau) > self::MAX_LIGNES + 10) {
                throw new \InvalidArgumentException('Le fichier dépasse ' . self::MAX_LIGNES . ' lignes.');
            }
        }
        fclose($flux);

        return $tableau;
    }
}
