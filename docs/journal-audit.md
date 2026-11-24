# Journal d'audit

Chaque école a son journal (table `journal_audit` de sa base). Il répond à « qui a fait quoi, quand, depuis où ».

## Ce qui est journalisé
- **Toute création, modification et suppression** d'une entité de l'école (élèves, inscriptions, notes, évaluations, frais, remises, paiements, utilisateurs, paramètres...), quelle que soit l'origine : API, contrôleurs ou commandes (`acteur` vide, `requete` = `cli`).
- Les changements sont relevés au flush et écrits **dans la même transaction** que l'opération : pas de changement sans trace. Seuls les champs **modifiés** sont listés : `{"libelle": {"avant": "Sixième", "apres": "Sixieme"}}` ; une création liste les valeurs initiales, une suppression les valeurs d'avant. Les liens vers d'autres entités s'écrivent `Classe#12`.
- Les **connexions** (`connexion`) et **échecs de connexion** (`echec_connexion`, avec l'email tenté et le type d'erreur ; jamais le mot de passe) sur `/api/login`.
- **Masquage** : le hash du mot de passe d'un utilisateur est remplacé par `***` ; un mot de passe en clair n'est jamais lu.
- **Non journalisés** : le journal lui-même, les jetons de mot de passe, les compteurs de numérotation et les résultats recalculés (moyennes et rangs figés), qui se déduisent des notes.

## Consultation (directeur uniquement)
`GET /api/journal` (le plus récent d'abord, paginé) et `GET /api/journal/{id}`. Filtres exacts :
`?entite=Paiement&entiteId=12` (historique d'une fiche), `?acteurId=3`, `?acteurEmail=...`, `?evenement=creation|modification|suppression|connexion|echec_connexion`.

Champs : `occurredAt`, `acteurId`, `acteurEmail`, `evenement`, `entite`, `entiteId`, `changements`, `ip`, `requete` (méthode et chemin, par exemple `POST /api/paiements`).

## Limites et exploitation
- Si l'écriture du journal échoue (table absente sur une base non migrée, panne), l'opération **continue** et l'erreur est inscrite en `critical` dans les journaux du serveur : surveillez-les. Migrez toutes les écoles (`Version20261121100100`).
- Le journal n'est ni modifiable ni supprimable par l'API. Un administrateur de la base MySQL reste maître de ses tables : pour un contrôle plus strict, copiez-le vers un stockage externe en lecture seule.
- Il n'est pas purgé : prévoyez une rétention (archivage annuel, par exemple) selon le volume. Les saisies de notes en lot créent une ligne par note.
- Derrière un proxy, déclarez `trusted_proxies` pour que `ip` soit l'adresse réelle (voir `docs/securite-connexion.md`).
