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
