# Mises à jour manuelles de la base de données

La base n'est pas gérée par les migrations Doctrine et diffère déjà du mapping des entités.
**Ne jamais lancer `doctrine:schema:update`** : la commande supprimerait des colonnes utilisées.

Chaque modification de schéma est donc décrite ici et doit être exécutée à la main, **avant** le
déploiement du code qui en a besoin. Faire une sauvegarde de la base avant chaque exécution.

## 2026-12-05 — Code de suivi du défendeur (lot 1)

Le défendeur reçoit du greffe son propre code de suivi pour accéder à son dossier en ligne
(dépôt de ses observations sur les conclusions du Parquet général).

```sql
ALTER TABLE dossier
    ADD code_suivi_defendeur VARCHAR(20) DEFAULT NULL,
    ADD UNIQUE INDEX UNIQ_DOSSIER_CODE_SUIVI_DEFENDEUR (code_suivi_defendeur);
```

Vérification :

```sql
SHOW COLUMNS FROM dossier LIKE 'code_suivi_defendeur';
```

Retour arrière (perd les codes déjà remis aux défendeurs) :

```sql
ALTER TABLE dossier DROP INDEX UNIQ_DOSSIER_CODE_SUIVI_DEFENDEUR, DROP code_suivi_defendeur;
```

## 2026-12-05 — Annuaire des avocats du barreau (lot 1)

L'administrateur tient l'annuaire (saisie ou import du tableau Excel de l'Ordre). Au dépôt d'un
recours, l'avocat d'une partie peut être choisi dans l'annuaire : ses coordonnées vérifiées sont
recopiées dans `conseiller_partie`, qui garde le lien vers la fiche.

```sql
CREATE TABLE avocat_barreau (
    id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    nom VARCHAR(255) NOT NULL,
    prenoms VARCHAR(255) DEFAULT NULL,
    cabinet VARCHAR(255) DEFAULT NULL,
    numero_inscription VARCHAR(50) DEFAULT NULL,
    email VARCHAR(180) DEFAULT NULL,
    telephone VARCHAR(50) DEFAULT NULL,
    adresse VARCHAR(255) DEFAULT NULL,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
    updated_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
    UNIQUE INDEX UNIQ_AVOCAT_BARREAU_NUMERO (numero_inscription),
    INDEX IDX_AVOCAT_BARREAU_NOM (nom),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

ALTER TABLE conseiller_partie
    ADD avocat_barreau_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    ADD INDEX IDX_CONSEILLER_PARTIE_AVOCAT_BARREAU (avocat_barreau_id),
    ADD CONSTRAINT FK_CONSEILLER_PARTIE_AVOCAT_BARREAU FOREIGN KEY (avocat_barreau_id)
        REFERENCES avocat_barreau (id) ON DELETE SET NULL;
```

Vérification :

```sql
SHOW CREATE TABLE avocat_barreau;
SHOW COLUMNS FROM conseiller_partie LIKE 'avocat_barreau_id';
```

Retour arrière (les coordonnées recopiées dans `conseiller_partie` sont conservées) :

```sql
ALTER TABLE conseiller_partie
    DROP FOREIGN KEY FK_CONSEILLER_PARTIE_AVOCAT_BARREAU,
    DROP INDEX IDX_CONSEILLER_PARTIE_AVOCAT_BARREAU,
    DROP avocat_barreau_id;
DROP TABLE avocat_barreau;
```

## 2026-12-06 — Renvoi à l'instruction décidé en audience

Quand une partie soutient en audience ne pas avoir reçu une pièce et que la formation renvoie le dossier à
l'instruction, le greffier du dossier enregistre la décision ; chaque renvoi est conservé (date, partie qui l'a
demandé, pièces non reçues, retour au rôle).

```sql
CREATE TABLE renvoi_instruction (
    id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    dossier_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    audience_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    date_decision DATE NOT NULL COMMENT '(DC2Type:date_immutable)',
    demande_par VARCHAR(20) NOT NULL,
    pieces_non_recues VARCHAR(255) NOT NULL,
    motif LONGTEXT DEFAULT NULL,
    etat_avant VARCHAR(50) NOT NULL,
    statut_avant VARCHAR(255) DEFAULT NULL,
    enregistre_par_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
    retour_role_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
    retour_role_par_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    INDEX IDX_RENVOI_INSTRUCTION_DOSSIER (dossier_id),
    INDEX IDX_RENVOI_INSTRUCTION_AUDIENCE (audience_id),
    INDEX IDX_RENVOI_INSTRUCTION_ENREGISTRE_PAR (enregistre_par_id),
    INDEX IDX_RENVOI_INSTRUCTION_RETOUR_PAR (retour_role_par_id),
    PRIMARY KEY (id),
    CONSTRAINT FK_RENVOI_INSTRUCTION_DOSSIER FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE,
    CONSTRAINT FK_RENVOI_INSTRUCTION_AUDIENCE FOREIGN KEY (audience_id) REFERENCES audience (id) ON DELETE SET NULL,
    CONSTRAINT FK_RENVOI_INSTRUCTION_ENREGISTRE_PAR FOREIGN KEY (enregistre_par_id) REFERENCES `user` (id) ON DELETE SET NULL,
    CONSTRAINT FK_RENVOI_INSTRUCTION_RETOUR_PAR FOREIGN KEY (retour_role_par_id) REFERENCES `user` (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;
```

Vérification :

```sql
SHOW CREATE TABLE renvoi_instruction;
```

Le statut « Dossier renvoyé à l'instruction » doit exister dans la table `statut` (il y est déjà en local) :

```sql
SELECT libelle FROM statut WHERE libelle = 'Dossier renvoyé à l''instruction';
```

Retour arrière :

```sql
DROP TABLE renvoi_instruction;
```

## 2026-12-06 — Actes du greffe signés par le greffier en chef

Communications de pièces et rôles d'audience : rédaction par le greffier à partir du modèle de sa chambre, signature
(image + cachet + QR code de vérification) par le greffier en chef ou son intérimaire, envoi aux parties.
Quatre tables : modèles d'actes, actes, images de signature et de cachet, intérims de signature.

```sql
CREATE TABLE modele_acte (
    id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    type VARCHAR(30) NOT NULL,
    structure_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    titre VARCHAR(255) NOT NULL,
    contenu LONGTEXT NOT NULL,
    updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
    updated_by_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    UNIQUE INDEX UNIQ_MODELE_ACTE_TYPE_STRUCTURE (type, structure_id),
    INDEX IDX_MODELE_ACTE_STRUCTURE (structure_id),
    INDEX IDX_MODELE_ACTE_UPDATED_BY (updated_by_id),
    PRIMARY KEY (id),
    CONSTRAINT FK_MODELE_ACTE_STRUCTURE FOREIGN KEY (structure_id) REFERENCES structure (id) ON DELETE CASCADE,
    CONSTRAINT FK_MODELE_ACTE_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES `user` (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE acte (
    id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    type VARCHAR(30) NOT NULL,
    dossier_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    audience_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    structure_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    titre VARCHAR(255) NOT NULL,
    contenu LONGTEXT NOT NULL,
    statut VARCHAR(20) NOT NULL,
    redige_par_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
    updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
    soumis_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
    commentaire_retour LONGTEXT DEFAULT NULL,
    signataire_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    mention_signature VARCHAR(255) DEFAULT NULL,
    signe_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
    fichier VARCHAR(255) DEFAULT NULL,
    empreinte VARCHAR(64) DEFAULT NULL,
    code_verification VARCHAR(32) DEFAULT NULL,
    envoye_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
    destinataires LONGTEXT DEFAULT NULL,
    UNIQUE INDEX UNIQ_ACTE_CODE_VERIFICATION (code_verification),
    INDEX IDX_ACTE_DOSSIER (dossier_id),
    INDEX IDX_ACTE_AUDIENCE (audience_id),
    INDEX IDX_ACTE_STRUCTURE (structure_id),
    INDEX IDX_ACTE_REDIGE_PAR (redige_par_id),
    INDEX IDX_ACTE_SIGNATAIRE (signataire_id),
    INDEX IDX_ACTE_STATUT (statut),
    PRIMARY KEY (id),
    CONSTRAINT FK_ACTE_DOSSIER FOREIGN KEY (dossier_id) REFERENCES dossier (id) ON DELETE CASCADE,
    CONSTRAINT FK_ACTE_AUDIENCE FOREIGN KEY (audience_id) REFERENCES audience (id) ON DELETE CASCADE,
    CONSTRAINT FK_ACTE_STRUCTURE FOREIGN KEY (structure_id) REFERENCES structure (id) ON DELETE SET NULL,
    CONSTRAINT FK_ACTE_REDIGE_PAR FOREIGN KEY (redige_par_id) REFERENCES `user` (id) ON DELETE SET NULL,
    CONSTRAINT FK_ACTE_SIGNATAIRE FOREIGN KEY (signataire_id) REFERENCES `user` (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE signature_utilisateur (
    id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    user_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    signature_fichier VARCHAR(255) DEFAULT NULL,
    cachet_fichier VARCHAR(255) DEFAULT NULL,
    updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
    UNIQUE INDEX UNIQ_SIGNATURE_UTILISATEUR_USER (user_id),
    PRIMARY KEY (id),
    CONSTRAINT FK_SIGNATURE_UTILISATEUR_USER FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;

CREATE TABLE delegation_signature (
    id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    delegant_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    delegue_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    debut DATE NOT NULL COMMENT '(DC2Type:date_immutable)',
    fin DATE NOT NULL COMMENT '(DC2Type:date_immutable)',
    created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
    revoquee_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
    INDEX IDX_DELEGATION_SIGNATURE_DELEGANT (delegant_id),
    INDEX IDX_DELEGATION_SIGNATURE_DELEGUE (delegue_id),
    PRIMARY KEY (id),
    CONSTRAINT FK_DELEGATION_SIGNATURE_DELEGANT FOREIGN KEY (delegant_id) REFERENCES `user` (id) ON DELETE CASCADE,
    CONSTRAINT FK_DELEGATION_SIGNATURE_DELEGUE FOREIGN KEY (delegue_id) REFERENCES `user` (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;
```

Vérification :

```sql
SHOW CREATE TABLE modele_acte;
SHOW CREATE TABLE acte;
SHOW CREATE TABLE signature_utilisateur;
SHOW CREATE TABLE delegation_signature;
```

Les PDF signés et les images de signature et de cachet sont rangés hors du site public, dans `var/storage/`
(voir `docs/hebergement.md`).

Retour arrière :

```sql
DROP TABLE acte;
DROP TABLE modele_acte;
DROP TABLE delegation_signature;
DROP TABLE signature_utilisateur;
```

## 2026-12-06 — Années judiciaires (statistiques par rôle)

Les tableaux de bord du président de chambre, du greffier en chef et du conseiller rapporteur présentent leurs chiffres
par année judiciaire. Une année judiciaire commence à la rentrée solennelle et finit la veille de la rentrée suivante.
Les dates de rentrée sont saisies dans Paramètres › Années judiciaires (administrateur ou greffier en chef).
Tant qu'aucune n'est saisie, les tableaux de bord utilisent l'année civile.

```sql
CREATE TABLE annee_judiciaire (
    id INT AUTO_INCREMENT NOT NULL,
    date_rentree DATE NOT NULL COMMENT '(DC2Type:date_immutable)',
    ordonnance VARCHAR(255) DEFAULT NULL,
    UNIQUE INDEX UNIQ_1383B83D373DCF84 (date_rentree),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;
```

Vérification :

```sql
SHOW CREATE TABLE annee_judiciaire;
```

Retour arrière :

```sql
DROP TABLE annee_judiciaire;
```

## 2026-12-07 — Délais des mesures en jours ou en mois du calendrier

Chaque mesure d'instruction a désormais une unité de délai : jours (par défaut, rien ne change pour les mesures
existantes) ou mois du calendrier. Un délai en mois expire le même quantième du mois d'arrivée, ou le dernier jour de
ce mois s'il n'a pas ce quantième. L'unité se choisit dans l'écran « Mesures d'instruction ».

Le mémoire en défense se compte en mois : deux mois en matière civile, commerciale et sociale, un mois en matière
pénale. La plateforme crée ces deux mesures avec ces délais quand elle en a besoin pour la première fois ; les deux
dernières requêtes ne servent que si elles existent déjà (créées avant cette mise à jour, en jours).

Le mémoire ampliatif passe aussi à deux mois (au lieu de 60 jours), à la demande du greffe : c'est la première requête
`UPDATE` ci-dessous.

```sql
ALTER TABLE instructions ADD unite_delai VARCHAR(5) DEFAULT 'jours' NOT NULL;
UPDATE instructions SET delais = 2, unite_delai = 'mois' WHERE libelle = 'Production de mémoire ampliatif';
UPDATE instructions SET delais = 2, unite_delai = 'mois' WHERE libelle = 'Production de mémoire en défense';
UPDATE instructions SET delais = 1, unite_delai = 'mois' WHERE libelle = 'Production de mémoire en défense (matière pénale)';
```

Vérification :

```sql
SELECT libelle, delais, unite_delai FROM instructions ORDER BY libelle;
```

Retour arrière :

```sql
UPDATE instructions SET delais = 60 WHERE libelle IN ('Production de mémoire ampliatif', 'Production de mémoire en défense');
UPDATE instructions SET delais = 30 WHERE libelle = 'Production de mémoire en défense (matière pénale)';
ALTER TABLE instructions DROP unite_delai;
```

## 2026-12-07 — Mise en demeure du défendeur

Quand le défendeur n'a pas produit son mémoire en défense dans le délai, le conseiller rapporteur peut le mettre en
demeure de le produire dans les 30 jours. Il la prescrit comme toute mesure d'instruction, pour le défendeur. Tant
qu'elle court, le défendeur peut encore déposer son mémoire en ligne et l'instruction ne se clôt pas ; à son échéance,
le défendeur est forclos. Cette mesure doit exister pour figurer dans la liste du rapporteur (à appliquer après la
mise à jour « Délais des mesures en jours ou en mois du calendrier »).

```sql
INSERT INTO instructions (id, libelle, delais, unite_delai, active)
SELECT UNHEX('01a2502ad1aa7693b189798ab5750d2e'), 'Mise en demeure pour production de mémoire en défense', 30, 'jours', 1
WHERE NOT EXISTS (SELECT 1 FROM instructions WHERE libelle = 'Mise en demeure pour production de mémoire en défense');
```

Vérification :

```sql
SELECT libelle, delais, unite_delai, active FROM instructions WHERE libelle LIKE 'Mise en demeure%';
```

Retour arrière (seulement si aucune mesure n'a encore été prescrite avec elle) :

```sql
DELETE FROM instructions WHERE libelle = 'Mise en demeure pour production de mémoire en défense';
```

## 2026-12-08 — Notification des arrêts

Le manuel (partie IV) prévoit la notification de l'arrêt aux parties et au procureur général dans les 15 jours de sa
signature, avec bordereau et registre. Au dépôt de l'arrêt, une ligne est créée par destinataire (requérant,
défendeur, leurs avocats, procureur général, avocat général du dossier) ; ceux dont l'adresse est connue reçoivent
l'arrêt par courriel, les autres sont notifiés par le greffe, qui enregistre le moyen et la date.

```sql
CREATE TABLE notification_arret (
    id INT AUTO_INCREMENT NOT NULL,
    arret_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)',
    qualite VARCHAR(40) NOT NULL,
    destinataire VARCHAR(255) NOT NULL,
    email VARCHAR(180) DEFAULT NULL,
    mode VARCHAR(40) DEFAULT NULL,
    notifiee_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
    enregistree_par_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)',
    observation VARCHAR(255) DEFAULT NULL,
    created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
    INDEX IDX_NOTIFICATION_ARRET_ARRET (arret_id, notifiee_at),
    INDEX IDX_NOTIFICATION_ARRET_ENREGISTREE_PAR (enregistree_par_id),
    PRIMARY KEY (id),
    CONSTRAINT FK_NOTIFICATION_ARRET_ARRET FOREIGN KEY (arret_id) REFERENCES arrets (id) ON DELETE CASCADE,
    CONSTRAINT FK_NOTIFICATION_ARRET_ENREGISTREE_PAR FOREIGN KEY (enregistree_par_id) REFERENCES `user` (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;
```

Vérification :

```sql
SHOW CREATE TABLE notification_arret;
```

Les arrêts déjà déposés avant cette mise à jour n'ont aucune ligne de notification : ils n'apparaissent pas dans
« Arrêts à notifier ». La page de notification d'un tel arrêt propose de créer ses destinataires.

Retour arrière :

```sql
DROP TABLE notification_arret;
```

## 2026-12-08 — Prononcé de l'arrêt et dépôt de la minute

Le manuel (4.1.2, 4.3) prévoit : audience → délibéré → arrêt, minute déposée dans les 7 jours du prononcé. La mise en
délibéré enregistre désormais la date de l'audience (colonne `datetime`, déjà présente mais jamais remplie) et la date
annoncée du prononcé ; l'arrêt enregistre la date de dépôt de sa minute (sa date d'arrêt est la date du prononcé).

```sql
ALTER TABLE deliberation_dossiers ADD prononce_prevu_le DATE DEFAULT NULL COMMENT '(DC2Type:date_immutable)';
ALTER TABLE arrets ADD deposee_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)';
```

Vérification :

```sql
SHOW COLUMNS FROM deliberation_dossiers LIKE 'prononce_prevu_le';
SHOW COLUMNS FROM arrets LIKE 'deposee_at';
```

Les délibérés et arrêts antérieurs restent sans ces dates : ils ne comptent pas dans la mesure du délai de la minute.

Retour arrière :

```sql
ALTER TABLE deliberation_dossiers DROP prononce_prevu_le;
ALTER TABLE arrets DROP deposee_at;
```
