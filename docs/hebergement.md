# Hébergement de la plateforme e-Arrêt

## Versions

| Élément | Version | Remarque |
|---|---|---|
| PHP | **8.4** recommandée (8.2 minimum) | 8.4 : correctifs de sécurité jusqu'à fin 2028 ; exigée pour passer un jour à Symfony 8 |
| Symfony | 7.4 LTS | corrections jusqu'en novembre 2028, sécurité jusqu'en novembre 2029 |
| Base de données | MySQL / MariaDB | schéma géré à la main : voir `docs/base-de-donnees/mises-a-jour.md` (ne jamais lancer `doctrine:schema:update`) |

Extensions PHP nécessaires : ctype, iconv, intl, mbstring, xml, gd, zip, pdo_mysql, opcache.

## Stockage privé à sauvegarder

`var/storage/` contient les actes signés (PDF dont l'empreinte est publiée sur la page de vérification) et les
images de signature et de cachet du greffe. Ce dossier :

- doit être accessible en écriture par PHP et **jamais** servi par le serveur web (il est hors de `public/`) ;
- doit être sauvegardé avec la base de données : un acte dont le PDF est perdu ne peut pas être régénéré à l'identique ;
- ne doit pas être vidé lors d'un déploiement (contrairement à `var/cache/`).

`var/uploads/` contient les fichiers téléversés : pièces des dossiers, mémoires, conclusions, preuves de
consignation, rôles d'audience, arrêts, modèles et rapports. Mêmes règles que `var/storage/` : hors de `public/`,
accessible en écriture par PHP, sauvegardé avec la base, jamais vidé. Les fichiers sont servis par l'adresse
`/fichiers/<nom>`, qui vérifie le droit d'accès : compte connecté, partie qui a ouvert son dossier avec son code de
suivi, ou lien signé valable 60 jours envoyé par courriel (notification de l'arrêt).

Seuls restent dans `public/uploads/` le logo (`logo.jpg`) et les photos de profil (`profile_photos/`).

### Déploiement de la protection des fichiers (une seule fois)

Les fichiers étaient auparavant dans `public/uploads/`, ouverts à quiconque avait le lien. Après la mise à jour du
code, les déplacer vers `var/uploads/` :

```bash
php bin/console app:fichiers:proteger            # simulation : liste ce qui sera déplacé
php bin/console app:fichiers:proteger --executer # déplacement
```

La commande garde les sous-dossiers, ne remplace jamais un fichier déjà présent et laisse le logo et les photos de
profil en place. Vérifier ensuite qu'une ancienne adresse (`/uploads/piecesJointes/...`) répond 404.

## Après chaque mise à jour du code ou des dépendances

Vider entièrement le cache, pas seulement `cache:clear` :

```bash
rm -rf var/cache/*
php bin/console cache:warmup --env=prod
```

Lors du passage de Symfony 7.1 à 7.4, des fichiers de cache écrits par l'ancienne version (`var/cache/<env>/pools`)
restaient en place après `cache:clear` et faisaient tomber en erreur 500 toutes les pages protégées par une règle d'accès.

## Avant un passage à Symfony 8

Dépréciations restantes, toutes dans des bibliothèques tierces :
- Doctrine ORM 2 et DoctrineBundle 2 (objets « lazy ghost », configuration XML) : passer à Doctrine ORM 3 et DoctrineBundle 3 ;
- `doctrine/annotations` et `doctrine/cache` sont abandonnés : à retirer avec le passage à Doctrine ORM 3.
