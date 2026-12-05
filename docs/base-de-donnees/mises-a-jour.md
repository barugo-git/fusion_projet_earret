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
